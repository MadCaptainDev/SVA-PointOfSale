<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\ManageStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Non-GST purchases: saved without tax, numbered NGP_xxxx, kept out of GST lists, reports and dashboard totals.
 */
class NonGstPurchasesTest extends TestCase
{
    use DatabaseTransactions;

    protected Supplier $supplier;

    protected Warehouse $warehouse;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['manage_purchase', 'manage_dashboard'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['display_name' => 'Admin']);
        $role->givePermissionTo(Permission::all());

        $admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'NonGstPurchase',
            'email' => 'admin_ngp_'.uniqid().'@example.com',
            'phone' => '9'.random_int(100000000, 999999999),
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole($role);

        $this->supplier = Supplier::create([
            'name' => 'Supplier '.uniqid(),
            'email' => 'sup_'.uniqid().'@example.com',
            'phone' => '4'.random_int(100000000, 999999999),
            'country' => 'IN',
            'city' => 'City',
            'address' => 'Addr',
        ]);

        $this->warehouse = Warehouse::create([
            'name' => 'WH '.uniqid(),
            'phone' => '3'.random_int(100000000, 999999999),
            'country' => 'IN',
            'city' => 'City',
            'email' => 'wh_'.uniqid().'@example.com',
        ]);

        $this->product = Product::create([
            'name' => 'Rice 1kg',
            'code' => 'NGP-'.uniqid(),
            'product_code' => 'NGP-'.uniqid(),
            'product_category_id' => ProductCategory::create(['name' => 'Cat '.uniqid()])->id,
            'brand_id' => Brand::create(['name' => 'Brand '.uniqid()])->id,
            'product_cost' => 50,
            'product_price' => 100,
            'product_unit' => '1',
            'order_tax' => 18,
            'tax_type' => '1',
        ]);

        Sanctum::actingAs($admin);
    }

    protected function purchasePayload(?bool $isGst, int $taxType = Purchase::EXCLUSIVE): array
    {
        $payload = [
            'date' => now()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'tax_rate' => 5,
            'discount' => 0,
            'shipping' => 0,
            'grand_total' => 0,
            'payment_type' => 0,
            'status' => Purchase::RECEIVED,
            'purchase_items' => [[
                'product_id' => $this->product->id,
                'product_cost' => 50,
                'net_unit_cost' => 50,
                'tax_type' => $taxType,
                'tax_value' => 18,
                'tax_amount' => 0,
                'discount_type' => Purchase::FIXED,
                'discount_value' => 0,
                'discount_amount' => 0,
                'purchase_unit' => 1,
                'quantity' => 4,
                'sub_total' => 0,
            ]],
        ];
        if ($isGst !== null) {
            $payload['is_gst'] = $isGst;
        }

        return $payload;
    }

    protected function stock(): float
    {
        return (float) ManageStock::whereWarehouseId($this->warehouse->id)->whereProductId($this->product->id)->value('quantity');
    }

    public function test_non_gst_purchase_has_no_tax_and_its_own_number_series(): void
    {
        $first = $this->postJson('/api/purchases', $this->purchasePayload(false))->assertCreated();
        $second = $this->postJson('/api/purchases', $this->purchasePayload(false))->assertCreated();

        $purchase = Purchase::findOrFail($first->json('data.id'));
        $this->assertFalse($purchase->is_gst);
        $this->assertEquals(0, $purchase->tax_rate);
        $this->assertEquals(0, $purchase->tax_amount);
        $this->assertEquals(200, $purchase->grand_total);
        $this->assertEquals(0, $purchase->purchaseItems()->sum('tax_amount'));
        $this->assertMatchesRegularExpression('/^NGP_\d{4}$/', $purchase->reference_code);

        $next = Purchase::findOrFail($second->json('data.id'))->reference_code;
        $this->assertEquals(
            (int) substr($purchase->reference_code, 4) + 1,
            (int) substr($next, 4)
        );

        // Stock still goes up for Non-GST purchases.
        $this->assertEquals(8, $this->stock());
    }

    public function test_inclusive_cost_stays_the_same_on_non_gst_purchase(): void
    {
        $response = $this->postJson('/api/purchases', $this->purchasePayload(false, Purchase::INCLUSIVE))->assertCreated();

        $this->assertEquals(200, Purchase::findOrFail($response->json('data.id'))->grand_total);
    }

    public function test_gst_purchase_is_unchanged(): void
    {
        $response = $this->postJson('/api/purchases', $this->purchasePayload(null))->assertCreated();

        $purchase = Purchase::findOrFail($response->json('data.id'));
        $this->assertTrue($purchase->is_gst);
        // 4 x 50 + 18% item GST = 236, + 5% order tax = 247.8
        $this->assertEquals(247.8, round($purchase->grand_total, 2));
        $this->assertStringStartsNotWith('NGP_', $purchase->reference_code);
    }

    public function test_purchases_list_and_non_gst_list_are_separate(): void
    {
        $gstId = $this->postJson('/api/purchases', $this->purchasePayload(true))->json('data.id');
        $nonGstId = $this->postJson('/api/purchases', $this->purchasePayload(false))->json('data.id');

        $gstList = collect($this->getJson('/api/purchases?page[size]=500')->assertOk()->json('data'))->pluck('id');
        $nonGstList = collect($this->getJson('/api/purchases?non_gst=1&page[size]=500')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($gstList->contains($gstId));
        $this->assertFalse($gstList->contains($nonGstId));
        $this->assertTrue($nonGstList->contains($nonGstId));
        $this->assertFalse($nonGstList->contains($gstId));
    }

    public function test_dashboard_keeps_non_gst_purchase_totals_separate(): void
    {
        $gstBefore = $this->getJson('/api/all-sales-purchases-count')->assertOk()->json('data.all_purchases_count');
        $todayGstBefore = $this->getJson('/api/today-sales-purchases-count')->assertOk()->json('data.today_purchases');
        $nonGstBefore = $this->getJson('/api/non-gst-sales-count')->assertOk()->json('data');

        $this->postJson('/api/purchases', $this->purchasePayload(false))->assertCreated();

        $this->assertEquals($gstBefore, $this->getJson('/api/all-sales-purchases-count')->json('data.all_purchases_count'));
        $this->assertEquals($todayGstBefore, $this->getJson('/api/today-sales-purchases-count')->json('data.today_purchases'));
        $nonGstAfter = $this->getJson('/api/non-gst-sales-count')->json('data');
        $this->assertEquals($nonGstBefore['all_purchases'] + 200, $nonGstAfter['all_purchases']);
        $this->assertEquals($nonGstBefore['today_purchases'] + 200, $nonGstAfter['today_purchases']);
    }

    public function test_editing_a_non_gst_purchase_keeps_it_tax_free(): void
    {
        $id = $this->postJson('/api/purchases', $this->purchasePayload(false))->json('data.id');
        $purchase = Purchase::with('purchaseItems')->findOrFail($id);
        $item = $purchase->purchaseItems->first();

        $payload = $this->purchasePayload(true);
        $payload['tax_rate'] = 10;
        $payload['purchase_items'][0]['purchase_item_id'] = $item->id;
        $payload['purchase_items'][0]['quantity'] = 6;

        $this->putJson('/api/purchases/'.$id, $payload)->assertOk();

        $purchase->refresh();
        $this->assertFalse($purchase->is_gst);
        $this->assertEquals(0, $purchase->tax_amount);
        $this->assertEquals(300, $purchase->grand_total);
        $this->assertEquals(6, $this->stock());
    }
}
