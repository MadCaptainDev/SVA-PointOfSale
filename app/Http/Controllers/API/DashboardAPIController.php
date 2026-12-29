<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Resources\SaleCollection;
use App\Http\Resources\SaleResource;
use App\Models\BaseUnit;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ManageStock;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SalesPayment;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardAPIController extends AppBaseController
{
    public function getPurchaseSalesCounts(): JsonResponse
    {
        $data = [];
        $today = Carbon::today();

        $data['today_sales'] = (float) Sale::gst()->where('date', $today)->sum('grand_total');
        $data['today_purchases'] = (float) Purchase::gst()->where('date', $today)->sum('grand_total');
        $data['today_sale_return'] = (float) $this->gstSaleReturns()->where('date', $today)->sum('grand_total');
        $data['today_purchase_return'] = (float) PurchaseReturn::where('date', $today)->sum('grand_total');
        $data['today_sales_received_count'] = (float) $this->gstSalePayments()->where('payment_date', $today)->sum('amount');
        $data['today_expense_count'] = (float) Expense::where('date', $today)->sum('amount');

        return $this->sendResponse($data, 'Sales Purchase Count Retrieved Successfully');
    }

    public function getAllPurchaseSalesCounts(): JsonResponse
    {
        $data = [];

        $data['all_sales_count'] = (float) Sale::gst()->sum('grand_total');
        $data['all_sale_return_count'] = (float) $this->gstSaleReturns()->sum('grand_total');
        $data['all_purchase_return_count'] = (float) PurchaseReturn::sum('grand_total');
        $data['all_purchases_count'] = (float) Purchase::gst()->sum('grand_total') - $data['all_purchase_return_count'];
        $data['all_sales_received_count'] = (float) $this->gstSalePayments()->sum('amount');
        $data['all_expense_count'] = (float) Expense::sum('amount');

        return $this->sendResponse($data, 'All Sales Purchase and returns Count Retrieved Successfully');
    }

    /**
     * Non-GST sales and purchase totals, shown in their own dashboard rows.
     */
    public function getNonGstSalesCounts(): JsonResponse
    {
        $today = Carbon::today();
        $nonGstPayments = fn () => SalesPayment::whereHas('sale', fn ($q) => $q->nonGst());
        $nonGstReturns = fn () => SaleReturn::whereHas('sale', fn ($q) => $q->nonGst());

        $data = [
            'all_sales' => (float) Sale::nonGst()->sum('grand_total'),
            'today_sales' => (float) Sale::nonGst()->where('date', $today)->sum('grand_total'),
            'all_received' => (float) $nonGstPayments()->sum('amount'),
            'today_received' => (float) $nonGstPayments()->where('payment_date', $today)->sum('amount'),
            'all_returns' => (float) $nonGstReturns()->sum('grand_total'),
            'all_purchases' => (float) Purchase::nonGst()->sum('grand_total'),
            'today_purchases' => (float) Purchase::nonGst()->where('date', $today)->sum('grand_total'),
        ];

        return $this->sendResponse($data, 'Non-GST Sales Count Retrieved Successfully');
    }

    /**
     * Sale returns that belong to GST sales (or to no sale).
     */
    private function gstSaleReturns()
    {
        return SaleReturn::whereDoesntHave('sale', fn ($q) => $q->nonGst());
    }

    /**
     * Payments received against GST sales.
     */
    private function gstSalePayments()
    {
        return SalesPayment::whereDoesntHave('sale', fn ($q) => $q->nonGst());
    }

    public function getRecentSales(): SaleCollection
    {
        $recentSales = Sale::gst()->with(['customer', 'warehouse', 'saleItems'])->withSum('payments', 'amount')
            ->latest()->take(5)->get();
        SaleResource::usingWithCollection();

        return new SaleCollection($recentSales);
    }

    public function getTopSellingProducts(): JsonResponse
    {
        // A date range (not whereMonth/whereYear) lets MySQL use the created_at index.
        $topSellings = Product::leftJoin('sale_items', 'products.id', '=', 'sale_items.product_id')
            ->whereBetween('sale_items.created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->selectRaw('products.*, COALESCE(sum(sale_items.sub_total),0) grand_total')
            ->selectRaw('products.*, COALESCE(sum(sale_items.quantity),0) total_quantity')
            ->groupBy('products.id')
            ->orderBy('total_quantity', 'desc')
            ->latest()
            ->take(5)
            ->get();
        $data = [];
        foreach ($topSellings as $topSelling) {
            $data[] = $topSelling->prepareTopSelling();
        }

        return $this->sendResponse($data, 'Top Selling Products Retrieved Successfully');
    }

    public function getWeekSalePurchases(): JsonResponse
    {
        $count = 7;
        $days = [];
        $date = Carbon::tomorrow();
        for ($i = 0; $i < $count; $i++) {
            $days[] = $date->subDay()->format('Y-m-d');
        }
        $day['days'] = array_reverse($days);
        $sales = Sale::gst()->whereBetween('date', [$day['days'][0], $day['days'][6]])
            ->orderBy('date', 'desc')
            ->groupBy('date')
            ->get([
                DB::raw('DATE_FORMAT(date,"%Y-%m-%d") as week'),
                DB::raw('SUM(grand_total) as grand_total'),
            ])->keyBy('week');
        $period = CarbonPeriod::create($day['days'][0], $day['days'][6]);
        $data['dates'] = array_map(function ($datePeriod) {
            return $datePeriod->format('Y-m-d');
        }, iterator_to_array($period));

        $data['sales'] = array_map(function ($datePeriod) use ($sales) {
            $week = $datePeriod->format('Y-m-d');

            return $sales->has($week) ? $sales->get($week)->grand_total : 0;
        }, iterator_to_array($period));

        $purchases = Purchase::gst()->whereBetween('date', [$day['days'][0], $day['days'][6]])
            ->orderBy('date', 'desc')
            ->groupBy('date')
            ->get([
                DB::raw('DATE_FORMAT(date,"%Y-%m-%d") as week'),
                DB::raw('SUM(grand_total) as grand_total'),
            ])->keyBy('week');
        $data['purchases'] = array_map(function ($datePeriod) use ($purchases) {
            $week = $datePeriod->format('Y-m-d');

            return $purchases->has($week) ? $purchases->get($week)->grand_total : 0;
        }, iterator_to_array($period));

        return $this->sendResponse($data, 'Week of Sales Purchase Retrieved Successfully');
    }

    public function getYearlyTopSelling(): JsonResponse
    {
        $topSellings = Product::leftJoin('sale_items', 'products.id', '=', 'sale_items.product_id')
            ->whereBetween('sale_items.created_at', [Carbon::now()->startOfYear(), Carbon::now()->endOfYear()])
            ->selectRaw('products.*, COALESCE(sum(sale_items.sub_total),0) grand_total')
            ->selectRaw('products.*, COALESCE(sum(sale_items.quantity),0) total_quantity')
            ->groupBy('products.id')
            ->orderBy('total_quantity', 'desc')
            ->take(5)
            ->get();
        $data = [];
        foreach ($topSellings as $topSelling) {
            $data['name'][] = $topSelling->name;
            $data['total_quantity'][] = $topSelling->total_quantity;
        }

        return $this->sendResponse($data, 'Yearly TopSelling Products Retrieved Successfully');
    }

    public function getTopCustomer(): JsonResponse
    {
        $month = Carbon::now()->month;
        $topCustomers = Customer::leftJoin('sales', 'customers.id', '=', 'sales.customer_id')
            ->whereMonth('date', $month)
            ->select('customers.*', DB::raw('sum(sales.grand_total) as grand_total'))
            ->groupBy('customers.id')
            ->orderBy('grand_total', 'desc')
            ->latest()
            ->take(5)
            ->get();
        $data = [];
        foreach ($topCustomers as $topCustomer) {
            $data['name'][] = $topCustomer->name;
            $data['grand_total'][] = (float) $topCustomer->grand_total;
        }

        return $this->sendResponse($data, 'Top Customers Retrieved Successfully');
    }

    public function stockAlerts(): JsonResponse
    {
        $manageStocks = ManageStock::with('warehouse')->where('alert', true)->limit(10)->latest()->get();
        $productResponse = [];
        foreach ($manageStocks as $stock) {
            $product = Product::where('id', $stock->product_id)->first();
            if (!empty($product)) {
                $productUnitName = BaseUnit::whereId($product->product_unit)->value('name');
                $stock['product_unit_name'] = $productUnitName;
                $product->stock = $stock;
                $productResponse[] = $product;
                $product = null;
                $stock = null;
            }
        }

        return $this->sendResponse($productResponse, 'Stocks retrieved successfully');
    }
}
