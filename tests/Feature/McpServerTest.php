<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The read-only MCP endpoint at /api/mcp: sign-in, protocol handshake,
 * permissions per tool, and GST / Non-GST kept separate in every answer.
 */
class McpServerTest extends TestCase
{
    use DatabaseTransactions;

    private const ALL = ['manage_reports', 'manage_dashboard', 'manage_sale', 'manage_pos_screen',
        'manage_purchase', 'manage_products', 'manage_customers'];

    private User $admin;

    private string $token;

    private string $day = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ALL as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['display_name' => 'Admin']);
        $role->givePermissionTo(self::ALL);

        $this->admin = $this->makeUser();
        $this->admin->assignRole($role);
        $this->token = $this->admin->createToken('mcp: test', ['mcp:read'])->plainTextToken;

        $this->seedShop();
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Mcp',
            'last_name' => 'Test',
            'email' => 'mcp_'.uniqid().'@example.com',
            'phone' => '9'.random_int(100000000, 999999999),
            'password' => Hash::make('password'),
        ]);
    }

    private function seedShop(): void
    {
        $now = now();
        $wh = DB::table('warehouses')->insertGetId(['name' => 'Main WH', 'phone' => '1', 'country' => 'IN', 'city' => 'C', 'email' => 'w'.uniqid().'@x.com', 'created_at' => $now, 'updated_at' => $now]);
        $cust = DB::table('customers')->insertGetId(['name' => 'Ravi Kumar', 'email' => 'r'.uniqid().'@x.com', 'phone' => '9876500001', 'country' => 'IN', 'city' => 'C', 'address' => 'A', 'created_at' => $now, 'updated_at' => $now]);
        $sup = DB::table('suppliers')->insertGetId(['name' => 'Silk Mills', 'email' => 's'.uniqid().'@x.com', 'phone' => '9876500002', 'country' => 'IN', 'city' => 'C', 'address' => 'A', 'created_at' => $now, 'updated_at' => $now]);
        $cat = DB::table('product_categories')->insertGetId(['name' => 'Sarees '.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
        $brand = DB::table('brands')->insertGetId(['name' => 'B '.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
        $product = DB::table('products')->insertGetId(['name' => 'Kanchi Silk Saree', 'code' => 'KSS-'.uniqid(), 'product_code' => 'KSS', 'product_category_id' => $cat, 'brand_id' => $brand,
            'product_cost' => 3000, 'product_price' => 5000, 'product_unit' => '1', 'stock_alert' => '5', 'order_tax' => 5, 'tax_type' => '1', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('manage_stocks')->insert(['warehouse_id' => $wh, 'product_id' => $product, 'quantity' => 2, 'alert' => 1, 'created_at' => $now, 'updated_at' => $now]);

        $sale = fn ($ref, $gst, $total, $status) => DB::table('sales')->insertGetId([
            'date' => $this->day, 'is_gst' => $gst, 'customer_id' => $cust, 'warehouse_id' => $wh, 'tax_amount' => $gst ? 50 : 0,
            'discount' => 0, 'shipping' => 0, 'grand_total' => $total, 'reference_code' => $ref, 'status' => 1, 'payment_status' => $status,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $gstSale = $sale('MCPT_SA_1', true, 1050, 3);     // partial: 400 paid, 650 due
        $sale('MCPT_SA_2', true, 500, 1);                  // paid
        $ngSale = $sale('MCPT_NG_1', false, 300, 2);       // unpaid: 300 due

        DB::table('sale_items')->insert([
            ['sale_id' => $gstSale, 'product_id' => $product, 'product_price' => 1000, 'net_unit_price' => 1000, 'tax_type' => 1, 'tax_value' => 5, 'tax_amount' => 50,
                'discount_type' => 2, 'discount_value' => 0, 'discount_amount' => 0, 'sale_unit' => 1, 'quantity' => 1, 'sub_total' => 1050, 'created_at' => $now, 'updated_at' => $now],
            ['sale_id' => $ngSale, 'product_id' => $product, 'product_price' => 300, 'net_unit_price' => 300, 'tax_type' => 1, 'tax_value' => 0, 'tax_amount' => 0,
                'discount_type' => 2, 'discount_value' => 0, 'discount_amount' => 0, 'sale_unit' => 1, 'quantity' => 1, 'sub_total' => 300, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('sales_payments')->insert(['sale_id' => $gstSale, 'payment_date' => $this->day, 'payment_type' => 1, 'amount' => 400, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('purchases')->insert([
            ['date' => $this->day, 'is_gst' => true, 'supplier_id' => $sup, 'warehouse_id' => $wh, 'tax_amount' => 100, 'grand_total' => 2100, 'reference_code' => 'MCPT_PR_1', 'status' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['date' => $this->day, 'is_gst' => false, 'supplier_id' => $sup, 'warehouse_id' => $wh, 'tax_amount' => 0, 'grand_total' => 800, 'reference_code' => 'MCPT_NGP_1', 'status' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    private function rpc(string $method, array $params = [], ?string $token = null, array $headers = [])
    {
        return $this->flushHeaders()->withHeaders(array_merge([
            'Authorization' => 'Bearer '.($token ?? $this->token),
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-06-18',
        ], $headers))->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params]);
    }

    private function tool(string $name, array $args = [], ?string $token = null): array
    {
        $res = $this->rpc('tools/call', ['name' => $name, 'arguments' => $args], $token)->assertOk();
        $this->assertFalse($res->json('result.isError'), (string) $res->json('result.content.0.text'));

        return $res->json('result.structuredContent');
    }

    public function test_requires_an_mcp_token(): void
    {
        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(401)->assertHeader('WWW-Authenticate');

        // A normal POS login token is not accepted.
        $loginToken = $this->admin->createToken('token')->plainTextToken;
        $this->rpc('tools/list', [], $loginToken)->assertStatus(401);
    }

    public function test_initialize_and_transport_rules(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'sva-pos')
            ->assertJsonStructure(['result' => ['capabilities' => ['tools']]]);

        // Unknown version asked for: server offers its newest.
        $this->rpc('initialize', ['protocolVersion' => '2099-01-01'])->assertJsonPath('result.protocolVersion', '2025-11-25');

        // Newer stateless clients get a plain 400 so they fall back to initialize.
        $this->rpc('tools/list', [], null, ['MCP-Protocol-Version' => '2026-07-28'])->assertStatus(400);

        // Notifications get 202 with no body.
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->token])
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
            ->assertStatus(202);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->get('/api/mcp')->assertStatus(405);
        $this->rpc('tools/list', [], null, ['Origin' => 'https://evil.example'])->assertStatus(403);
        $this->rpc('no/such/method')->assertJsonPath('error.code', -32601);
    }

    public function test_tools_are_listed_by_permission_and_read_only(): void
    {
        $names = collect($this->rpc('tools/list')->assertOk()->json('result.tools'));
        $this->assertSame(['sales_summary', 'list_sales', 'get_sale', 'purchases_summary', 'list_purchases',
            'search_products', 'low_stock', 'customer_dues', 'top_products'], $names->pluck('name')->all());
        $this->assertTrue($names->every(fn ($t) => $t['annotations']['readOnlyHint'] === true));

        // A cashier with only the POS screen sees only sale tools and can't call others.
        Permission::findOrCreate('manage_pos_screen', 'web');
        $cashier = $this->makeUser();
        $cashier->givePermissionTo('manage_pos_screen');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $token = $cashier->createToken('mcp: c', ['mcp:read'])->plainTextToken;

        $this->assertSame(['list_sales', 'get_sale'],
            collect($this->rpc('tools/list', [], $token)->json('result.tools'))->pluck('name')->all());
        $this->rpc('tools/call', ['name' => 'customer_dues', 'arguments' => []], $token)
            ->assertOk()->assertJsonPath('result.isError', true);
    }

    public function test_sales_summary_keeps_gst_and_non_gst_apart(): void
    {
        $data = $this->tool('sales_summary', ['from' => $this->day, 'to' => $this->day]);

        $this->assertSame(2, $data['gst']['bills']);
        $this->assertEquals(1550, $data['gst']['sales_total']);
        $this->assertEquals(400, $data['gst']['payments_received']);
        $this->assertSame(1, $data['non_gst']['bills']);
        $this->assertEquals(300, $data['non_gst']['sales_total']);
    }

    public function test_sales_lists_bills_and_dues(): void
    {
        $data = $this->tool('list_sales', ['from' => $this->day, 'customer' => 'ravi', 'payment_status' => 'partial']);
        $this->assertCount(1, $data['gst']);
        $this->assertSame('MCPT_SA_1', $data['gst'][0]['bill_no']);
        $this->assertEquals(650, $data['gst'][0]['due']);
        $this->assertSame([], $data['non_gst']);

        $sale = $this->tool('get_sale', ['reference' => 'MCPT_NG_1']);
        $this->assertSame('Non-GST', $sale['billing']);
        $this->assertSame('Kanchi Silk Saree', $sale['items'][0]['product']);

        $dues = $this->tool('customer_dues', ['customer' => 'Ravi']);
        $this->assertEquals(650, $dues['gst']['customers'][0]['due']);
        $this->assertEquals(300, $dues['non_gst']['customers'][0]['due']);
    }

    public function test_purchases_products_and_stock(): void
    {
        $p = $this->tool('purchases_summary', ['from' => $this->day]);
        $this->assertEquals(2100, $p['gst']['purchase_total']);
        $this->assertEquals(800, $p['non_gst']['purchase_total']);

        $list = $this->tool('list_purchases', ['from' => $this->day, 'billing' => 'non_gst', 'supplier' => 'silk']);
        $this->assertSame(['non_gst'], array_values(array_diff(array_keys($list), ['from', 'to'])));
        $this->assertSame('MCPT_NGP_1', $list['non_gst'][0]['bill_no']);

        $found = $this->tool('search_products', ['query' => 'kanchi']);
        $this->assertEquals(2, $found['products'][0]['total_stock']);

        $low = collect($this->tool('low_stock', ['limit' => 50])['products'])->pluck('name');
        $this->assertContains('Kanchi Silk Saree', $low);

        $top = $this->tool('top_products', ['from' => $this->day]);
        $this->assertEquals(1050, $top['gst'][0]['amount']);
    }

    public function test_bad_input_is_a_tool_error_not_a_crash(): void
    {
        $this->rpc('tools/call', ['name' => 'sales_summary', 'arguments' => ['from' => '01/12/2026']])
            ->assertOk()->assertJsonPath('result.isError', true);
        $this->rpc('tools/call', ['name' => 'drop_tables', 'arguments' => []])
            ->assertJsonPath('error.code', -32602);
    }
}
