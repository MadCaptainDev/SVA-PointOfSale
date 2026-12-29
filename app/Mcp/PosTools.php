<?php

namespace App\Mcp;

use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only tools that the MCP endpoint offers to AI apps.
 *
 * Every tool only reads data. Each one needs the same permission that the POS
 * screen for that data needs, so a staff login sees only what it could see in
 * the app. GST and Non-GST bills are always reported separately.
 */
class PosTools
{
    /** The shop's local time zone, used for "today" when no date is given. */
    public const TIMEZONE = 'Asia/Kolkata';

    private const MAX_LIMIT = 50;

    public function __construct(private User $user)
    {
    }

    /**
     * Tool definitions this user may call, in a fixed order.
     */
    public function definitions(): array
    {
        $tools = [];
        foreach ($this->catalog() as $name => $tool) {
            if ($this->allowed($tool['permissions'])) {
                $tools[] = [
                    'name' => $name,
                    'title' => $tool['title'],
                    'description' => $tool['description'],
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => (object) $tool['properties'],
                        'required' => $tool['required'] ?? [],
                        'additionalProperties' => false,
                    ],
                    'annotations' => [
                        'title' => $tool['title'],
                        'readOnlyHint' => true,
                        'destructiveHint' => false,
                        'idempotentHint' => true,
                        'openWorldHint' => false,
                    ],
                ];
            }
        }

        return $tools;
    }

    public function exists(string $name): bool
    {
        return array_key_exists($name, $this->catalog());
    }

    public function canCall(string $name): bool
    {
        return $this->exists($name) && $this->allowed($this->catalog()[$name]['permissions']);
    }

    /**
     * Run a tool. Throws InvalidArgumentException for bad input.
     */
    public function call(string $name, array $args): array
    {
        $method = $this->catalog()[$name]['handler'];

        return $this->{$method}($args);
    }

    private function allowed(array $permissions): bool
    {
        return $this->user->hasAnyPermission($permissions);
    }

    private function catalog(): array
    {
        $dates = [
            'from' => ['type' => 'string', 'format' => 'date', 'description' => 'First day, YYYY-MM-DD. Defaults to today (shop time).'],
            'to' => ['type' => 'string', 'format' => 'date', 'description' => 'Last day, YYYY-MM-DD. Defaults to the "from" day.'],
        ];
        $billing = ['billing' => [
            'type' => 'string',
            'enum' => ['gst', 'non_gst', 'both'],
            'description' => 'GST bills, Non-GST bills, or both (reported separately, never added together). Default both.',
        ]];
        $limit = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Most rows to return. Default 20.']];

        return [
            'sales_summary' => [
                'title' => 'Sales summary',
                'description' => 'Totals for a date range: number of bills, sales amount, tax, payments received and returns. GST and Non-GST are separate.',
                'permissions' => ['manage_reports', 'manage_dashboard'],
                'properties' => $dates,
                'handler' => 'salesSummary',
            ],
            'list_sales' => [
                'title' => 'List sales',
                'description' => 'Sale bills in a date range, newest first, with customer, total, paid and due. Filter by customer name/phone and payment status.',
                'permissions' => ['manage_sale', 'manage_pos_screen'],
                'properties' => $dates + $billing + [
                    'customer' => ['type' => 'string', 'description' => 'Part of the customer name or phone.'],
                    'payment_status' => ['type' => 'string', 'enum' => ['paid', 'unpaid', 'partial'], 'description' => 'Only bills with this payment status.'],
                ] + $limit,
                'handler' => 'listSales',
            ],
            'get_sale' => [
                'title' => 'Get one sale',
                'description' => 'One sale bill by its bill number (reference code, e.g. SA_1234 or NG_0012): items, quantities, prices and payments.',
                'permissions' => ['manage_sale', 'manage_pos_screen'],
                'properties' => ['reference' => ['type' => 'string', 'description' => 'Bill number (reference code).']],
                'required' => ['reference'],
                'handler' => 'getSale',
            ],
            'purchases_summary' => [
                'title' => 'Purchases summary',
                'description' => 'Purchase totals for a date range: number of bills, amount and tax, GST and Non-GST separate. Purchase returns are shown once, not split by GST.',
                'permissions' => ['manage_purchase'],
                'properties' => $dates,
                'handler' => 'purchasesSummary',
            ],
            'list_purchases' => [
                'title' => 'List purchases',
                'description' => 'Purchase bills in a date range, newest first, with supplier and total. Filter by supplier name/phone.',
                'permissions' => ['manage_purchase'],
                'properties' => $dates + $billing + [
                    'supplier' => ['type' => 'string', 'description' => 'Part of the supplier name or phone.'],
                ] + $limit,
                'handler' => 'listPurchases',
            ],
            'search_products' => [
                'title' => 'Search products',
                'description' => 'Find products by name or code, with selling price, cost and stock in each warehouse.',
                'permissions' => ['manage_products'],
                'properties' => ['query' => ['type' => 'string', 'description' => 'Part of the product name or code.']] + $limit,
                'required' => ['query'],
                'handler' => 'searchProducts',
            ],
            'low_stock' => [
                'title' => 'Low stock',
                'description' => 'Products whose stock is at or below their stock alert level, lowest first.',
                'permissions' => ['manage_products'],
                'properties' => $limit,
                'handler' => 'lowStock',
            ],
            'customer_dues' => [
                'title' => 'Customer dues',
                'description' => 'Customers who still owe money on sale bills, biggest due first. GST and Non-GST dues are separate.',
                'permissions' => ['manage_customers', 'manage_reports'],
                'properties' => $billing + [
                    'customer' => ['type' => 'string', 'description' => 'Part of the customer name or phone.'],
                ] + $limit,
                'handler' => 'customerDues',
            ],
            'top_products' => [
                'title' => 'Top selling products',
                'description' => 'Best-selling products in a date range by amount, with quantity sold. GST and Non-GST are separate.',
                'permissions' => ['manage_reports'],
                'properties' => $dates + $billing + $limit,
                'handler' => 'topProducts',
            ],
        ];
    }

    // ---- handlers -------------------------------------------------------

    private function salesSummary(array $args): array
    {
        [$from, $to] = $this->dateRange($args);
        $out = ['from' => $from, 'to' => $to];

        foreach (['gst' => true, 'non_gst' => false] as $key => $isGst) {
            $sales = DB::table('sales')->where('is_gst', $isGst)->whereBetween('date', [$from, $to])
                ->selectRaw('COUNT(*) bills, COALESCE(SUM(grand_total),0) total, COALESCE(SUM(tax_amount),0) tax')
                ->first();

            $received = DB::table('sales_payments')
                ->join('sales', 'sales.id', '=', 'sales_payments.sale_id')
                ->where('sales.is_gst', $isGst)
                ->whereBetween('sales_payments.payment_date', [$from, $to])
                ->sum('sales_payments.amount');

            $returns = DB::table('sales_return')
                ->leftJoin('sales', 'sales.id', '=', 'sales_return.sale_id')
                ->whereBetween('sales_return.date', [$from, $to])
                ->where(function (Builder $q) use ($isGst) {
                    // Returns with no linked bill count as GST, like the dashboard.
                    $isGst ? $q->where('sales.is_gst', true)->orWhereNull('sales.id') : $q->where('sales.is_gst', false);
                })
                ->sum('sales_return.grand_total');

            $out[$key] = [
                'bills' => (int) $sales->bills,
                'sales_total' => $this->money($sales->total),
                'tax' => $this->money($sales->tax),
                'payments_received' => $this->money($received),
                'returns' => $this->money($returns),
                'net_sales' => $this->money($sales->total - $returns),
            ];
        }

        return $out;
    }

    private function listSales(array $args): array
    {
        [$from, $to] = $this->dateRange($args);
        $limit = $this->limit($args);
        $status = $this->enum($args, 'payment_status', ['paid', 'unpaid', 'partial'], null);
        $statusCode = ['paid' => Sale::PAID, 'unpaid' => Sale::UNPAID, 'partial' => Sale::PARTIAL_PAID];

        $out = ['from' => $from, 'to' => $to];
        foreach ($this->billingTypes($args) as $key => $isGst) {
            $q = $this->salesWithDue()
                ->where('s.is_gst', $isGst)
                ->whereBetween('s.date', [$from, $to])
                ->orderByDesc('s.date')->orderByDesc('s.id')
                ->limit($limit);
            if ($status) {
                $q->where('s.payment_status', $statusCode[$status]);
            }
            $this->whereLike($q, ['c.name', 'c.phone'], $args['customer'] ?? null);

            $out[$key] = $q->get()->map(fn ($r) => [
                'bill_no' => $r->reference_code,
                'date' => $r->date,
                'customer' => $r->customer_name,
                'phone' => $r->customer_phone,
                'warehouse' => $r->warehouse_name,
                'total' => $this->money($r->grand_total),
                'paid' => $this->money($r->paid),
                'due' => $this->money($r->due),
                'payment_status' => $this->paymentStatusName($r->payment_status),
            ])->all();
        }

        return $out;
    }

    private function getSale(array $args): array
    {
        $ref = trim((string) ($args['reference'] ?? ''));
        if ($ref === '') {
            throw new InvalidArgumentException('reference is required.');
        }

        $sale = $this->salesWithDue()->where('s.reference_code', $ref)->first();
        if (! $sale) {
            return ['found' => false, 'reference' => $ref];
        }

        $items = DB::table('sale_items')
            ->leftJoin('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sale_items.sale_id', $sale->id)
            ->orderBy('sale_items.id')
            ->get(['products.name', 'products.code', 'sale_items.quantity', 'sale_items.net_unit_price',
                'sale_items.tax_amount', 'sale_items.discount_amount', 'sale_items.sub_total']);

        $payments = DB::table('sales_payments')->where('sale_id', $sale->id)->orderBy('payment_date')
            ->get(['payment_date', 'amount', 'payment_type']);

        return [
            'found' => true,
            'bill_no' => $sale->reference_code,
            'billing' => $sale->is_gst ? 'GST' : 'Non-GST',
            'date' => $sale->date,
            'customer' => $sale->customer_name,
            'phone' => $sale->customer_phone,
            'warehouse' => $sale->warehouse_name,
            'tax' => $this->money($sale->tax_amount),
            'discount' => $this->money($sale->discount),
            'shipping' => $this->money($sale->shipping),
            'total' => $this->money($sale->grand_total),
            'paid' => $this->money($sale->paid),
            'due' => $this->money($sale->due),
            'payment_status' => $this->paymentStatusName($sale->payment_status),
            'items' => $items->map(fn ($i) => [
                'product' => $i->name,
                'code' => $i->code,
                'quantity' => (float) $i->quantity,
                'unit_price' => $this->money($i->net_unit_price),
                'tax' => $this->money($i->tax_amount),
                'discount' => $this->money($i->discount_amount),
                'line_total' => $this->money($i->sub_total),
            ])->all(),
            'payments' => $payments->map(fn ($p) => [
                'date' => $p->payment_date,
                'amount' => $this->money($p->amount),
                'method' => $this->paymentTypeName($p->payment_type),
            ])->all(),
        ];
    }

    private function purchasesSummary(array $args): array
    {
        [$from, $to] = $this->dateRange($args);
        $out = ['from' => $from, 'to' => $to];

        foreach (['gst' => true, 'non_gst' => false] as $key => $isGst) {
            $row = DB::table('purchases')->where('is_gst', $isGst)->whereBetween('date', [$from, $to])
                ->selectRaw('COUNT(*) bills, COALESCE(SUM(grand_total),0) total, COALESCE(SUM(tax_amount),0) tax')
                ->first();
            $out[$key] = [
                'bills' => (int) $row->bills,
                'purchase_total' => $this->money($row->total),
                'tax' => $this->money($row->tax),
            ];
        }

        $out['purchase_returns_all_billing'] = $this->money(
            DB::table('purchases_return')->whereBetween('date', [$from, $to])->sum('grand_total')
        );

        return $out;
    }

    private function listPurchases(array $args): array
    {
        [$from, $to] = $this->dateRange($args);
        $limit = $this->limit($args);

        $out = ['from' => $from, 'to' => $to];
        foreach ($this->billingTypes($args) as $key => $isGst) {
            $q = DB::table('purchases as p')
                ->leftJoin('suppliers as su', 'su.id', '=', 'p.supplier_id')
                ->leftJoin('warehouses as w', 'w.id', '=', 'p.warehouse_id')
                ->where('p.is_gst', $isGst)
                ->whereBetween('p.date', [$from, $to])
                ->orderByDesc('p.date')->orderByDesc('p.id')
                ->limit($limit)
                ->select(['p.reference_code', 'p.date', 'p.grand_total', 'p.tax_amount', 'su.name as supplier', 'su.phone', 'w.name as warehouse']);
            $this->whereLike($q, ['su.name', 'su.phone'], $args['supplier'] ?? null);

            $out[$key] = $q->get()->map(fn ($r) => [
                'bill_no' => $r->reference_code,
                'date' => $r->date,
                'supplier' => $r->supplier,
                'phone' => $r->phone,
                'warehouse' => $r->warehouse,
                'tax' => $this->money($r->tax_amount),
                'total' => $this->money($r->grand_total),
            ])->all();
        }

        return $out;
    }

    private function searchProducts(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('query is required.');
        }

        $q = DB::table('products as p')
            ->orderBy('p.name')
            ->limit($this->limit($args))
            ->select(['p.id', 'p.name', 'p.code', 'p.product_price', 'p.product_cost', 'p.stock_alert']);
        $this->whereLike($q, ['p.name', 'p.code'], $query);
        $products = $q->get();

        $stocks = DB::table('manage_stocks as ms')
            ->join('warehouses as w', 'w.id', '=', 'ms.warehouse_id')
            ->whereIn('ms.product_id', $products->pluck('id'))
            ->get(['ms.product_id', 'w.name', 'ms.quantity'])
            ->groupBy('product_id');

        return ['products' => $products->map(function ($p) use ($stocks) {
            $byWarehouse = collect($stocks->get($p->id, []))->map(fn ($s) => [
                'warehouse' => $s->name,
                'quantity' => (float) $s->quantity,
            ]);

            return [
                'name' => $p->name,
                'code' => $p->code,
                'selling_price' => $this->money($p->product_price),
                'cost' => $this->money($p->product_cost),
                'stock_alert_level' => is_numeric($p->stock_alert) ? (float) $p->stock_alert : null,
                'total_stock' => (float) $byWarehouse->sum('quantity'),
                'stock' => $byWarehouse->values()->all(),
            ];
        })->all()];
    }

    private function lowStock(array $args): array
    {
        $rows = DB::table('manage_stocks as ms')
            ->join('products as p', 'p.id', '=', 'ms.product_id')
            ->join('warehouses as w', 'w.id', '=', 'ms.warehouse_id')
            ->whereNotNull('p.stock_alert')
            ->where('p.stock_alert', '!=', '')
            ->whereRaw('ms.quantity <= CAST(p.stock_alert AS DECIMAL(15,3))')
            ->orderBy('ms.quantity')->orderBy('p.name')
            ->limit($this->limit($args))
            ->get(['p.name', 'p.code', 'w.name as warehouse', 'ms.quantity', 'p.stock_alert']);

        return ['products' => $rows->map(fn ($r) => [
            'name' => $r->name,
            'code' => $r->code,
            'warehouse' => $r->warehouse,
            'quantity' => (float) $r->quantity,
            'stock_alert_level' => (float) $r->stock_alert,
        ])->all()];
    }

    private function customerDues(array $args): array
    {
        $limit = $this->limit($args);
        $out = [];

        foreach ($this->billingTypes($args) as $key => $isGst) {
            $q = DB::query()->fromSub($this->salesWithDue()->where('s.is_gst', $isGst), 'd')
                ->groupBy('d.customer_id', 'd.customer_name', 'd.customer_phone')
                ->havingRaw('SUM(d.due) > 0.009')
                ->orderByRaw('SUM(d.due) DESC')
                ->limit($limit)
                ->selectRaw('d.customer_name, d.customer_phone, SUM(CASE WHEN d.due > 0.009 THEN 1 ELSE 0 END) bills_with_due,
                    SUM(d.grand_total) billed, SUM(d.due) due, MIN(CASE WHEN d.due > 0.009 THEN d.date END) oldest_due_bill');
            $this->whereLike($q, ['d.customer_name', 'd.customer_phone'], $args['customer'] ?? null);

            $rows = $q->get();
            $out[$key] = [
                'total_due_shown' => $this->money($rows->sum('due')),
                'customers' => $rows->map(fn ($r) => [
                    'customer' => $r->customer_name,
                    'phone' => $r->customer_phone,
                    'bills_with_due' => (int) $r->bills_with_due,
                    'billed' => $this->money($r->billed),
                    'due' => $this->money($r->due),
                    'oldest_due_bill_date' => $r->oldest_due_bill,
                ])->all(),
            ];
        }

        return $out;
    }

    private function topProducts(array $args): array
    {
        [$from, $to] = $this->dateRange($args);
        $out = ['from' => $from, 'to' => $to];

        foreach ($this->billingTypes($args) as $key => $isGst) {
            $out[$key] = DB::table('sale_items as si')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->join('products as p', 'p.id', '=', 'si.product_id')
                ->where('s.is_gst', $isGst)
                ->whereBetween('s.date', [$from, $to])
                ->groupBy('p.id', 'p.name', 'p.code')
                ->orderByRaw('SUM(si.sub_total) DESC')
                ->limit($this->limit($args))
                ->selectRaw('p.name, p.code, SUM(si.quantity) quantity, SUM(si.sub_total) amount')
                ->get()
                ->map(fn ($r) => [
                    'product' => $r->name,
                    'code' => $r->code,
                    'quantity_sold' => (float) $r->quantity,
                    'amount' => $this->money($r->amount),
                ])->all();
        }

        return $out;
    }

    // ---- helpers --------------------------------------------------------

    /**
     * Sales with customer, warehouse, paid and due. Due follows the app's rule:
     * a bill marked Paid owes nothing, otherwise total minus payments (never below 0).
     */
    private function salesWithDue(): Builder
    {
        $paid = DB::table('sales_payments')->selectRaw('sale_id, SUM(amount) paid')->groupBy('sale_id');

        return DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoinSub($paid, 'pay', 'pay.sale_id', '=', 's.id')
            ->select(['s.id', 's.reference_code', 's.date', 's.is_gst', 's.customer_id', 's.grand_total', 's.tax_amount',
                's.discount', 's.shipping', 's.payment_status',
                'c.name as customer_name', 'c.phone as customer_phone', 'w.name as warehouse_name'])
            ->selectRaw('COALESCE(pay.paid, 0) paid')
            ->selectRaw('CASE WHEN s.payment_status = ? THEN 0 ELSE GREATEST(s.grand_total - COALESCE(pay.paid, 0), 0) END due', [Sale::PAID]);
    }

    private function dateRange(array $args): array
    {
        $from = $this->date($args['from'] ?? null, 'from') ?? Carbon::now(self::TIMEZONE)->toDateString();
        $to = $this->date($args['to'] ?? null, 'to') ?? $from;
        if ($to < $from) {
            throw new InvalidArgumentException('"to" must be on or after "from".');
        }

        return [$from, $to];
    }

    private function date($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ! strtotime($value)) {
            throw new InvalidArgumentException("\"$field\" must be a date like 2026-12-29.");
        }

        return $value;
    }

    private function billingTypes(array $args): array
    {
        $billing = $this->enum($args, 'billing', ['gst', 'non_gst', 'both'], 'both');

        return [
            'gst' => ['gst' => true],
            'non_gst' => ['non_gst' => false],
            'both' => ['gst' => true, 'non_gst' => false],
        ][$billing];
    }

    private function enum(array $args, string $field, array $allowed, ?string $default): ?string
    {
        $value = $args[$field] ?? $default;
        if ($value !== null && ! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("\"$field\" must be one of: ".implode(', ', $allowed).'.');
        }

        return $value;
    }

    private function limit(array $args): int
    {
        $limit = $args['limit'] ?? 20;
        if (! is_int($limit) && ! (is_string($limit) && ctype_digit($limit))) {
            throw new InvalidArgumentException('"limit" must be a whole number.');
        }

        return max(1, min(self::MAX_LIMIT, (int) $limit));
    }

    private function whereLike($query, array $columns, $term): void
    {
        $term = is_string($term) ? trim($term) : '';
        if ($term === '') {
            return;
        }
        $like = '%'.addcslashes($term, '%_\\').'%';
        $query->where(function ($q) use ($columns, $like) {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', $like);
            }
        });
    }

    private function money($value): float
    {
        return round((float) $value, 2);
    }

    private function paymentStatusName($status): string
    {
        return [Sale::PAID => 'paid', Sale::UNPAID => 'unpaid', Sale::PARTIAL_PAID => 'partial'][(int) $status] ?? 'unknown';
    }

    private function paymentTypeName($type): string
    {
        return [Sale::CASH => 'cash', Sale::CHEQUE => 'cheque', Sale::BANK_TRANSFER => 'bank transfer', Sale::OTHER => 'other'][(int) $type] ?? 'other';
    }
}
