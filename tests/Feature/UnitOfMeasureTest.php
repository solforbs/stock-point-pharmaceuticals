<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ProductUom;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\UnitOfMeasure;
use Database\Seeders\UnitOfMeasureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

class UnitOfMeasureTest extends TestCase
{
    use BuildsBlueprintWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        (new UnitOfMeasureSeeder)->run();
        $this->grantPermissions(['product.view', 'product.create', 'product.edit']);
        Sanctum::actingAs($this->user);
    }

    private function unit(string $code): string
    {
        return (string) UnitOfMeasure::where('code', $code)->value('id');
    }

    private function productCountedIn(string $code): Product
    {
        $id = $this->postJson('/api/products', ['code' => 'NEW-'.$code, 'name' => 'Cough syrup', 'base_uom_id' => $this->unit($code)])
            ->assertCreated()->json('id');

        return Product::findOrFail($id);
    }

    public function test_the_seeder_offers_medical_units_and_is_safe_to_run_again(): void
    {
        $before = UnitOfMeasure::count();
        (new UnitOfMeasureSeeder)->run();

        $this->assertSame($before, UnitOfMeasure::count());
        foreach (['MCG', 'MG', 'GM', 'ML', 'L', 'IU', 'BOT', 'VIAL', 'AMP', 'TUBE', 'SACH', 'STRIP'] as $code) {
            $this->assertNotSame('', $this->unit($code), $code);
        }
    }

    public function test_changing_the_base_unit_moves_the_unit_row_and_its_prices(): void
    {
        $product = $this->productCountedIn('EA');
        $list = PriceList::create(['organisation_id' => $this->org->id, 'code' => 'RTL', 'name' => 'Retail', 'sale_mode' => 'RETAIL', 'effective_from' => today()]);
        $price = ProductPrice::create(['price_list_id' => $list->id, 'product_id' => $product->id, 'uom_id' => $this->unit('EA'), 'factor_type' => 'FIXED', 'unit_price' => '120', 'effective_from' => today()]);

        $this->patchJson("/api/products/{$product->id}", ['base_uom_id' => $this->unit('ML')])
            ->assertOk()->assertJsonPath('base_uom.code', 'ML')->assertJsonPath('uoms.0.uom.code', 'ML');

        $this->assertSame(1, ProductUom::where('product_id', $product->id)->count());
        $this->assertSame($this->unit('ML'), $price->fresh()->uom_id);
    }

    public function test_the_base_unit_is_locked_once_the_product_is_on_a_document(): void
    {
        $this->receive('B1', now()->addYear()->toDateString(), '100', '1.00');

        $this->patchJson("/api/products/{$this->amox->id}", ['base_uom_id' => $this->unit('ML')])
            ->assertStatus(422)->assertJsonPath('error.code', 'BASE_UOM_LOCKED');

        $this->assertSame($this->uoms['TAB']->id, $this->amox->fresh()->base_uom_id);
    }

    public function test_a_pack_unit_cannot_become_the_base_unit(): void
    {
        $this->patchJson("/api/products/{$this->amox->id}", ['base_uom_id' => $this->uoms['BOX']->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'BASE_UOM_LOCKED');
    }

    public function test_a_delivery_in_another_pack_counts_in_the_ordered_unit(): void
    {
        $order = PurchaseOrder::create(['doc_number' => 'PO-1', 'supplier_id' => $this->supplier->id, 'branch_id' => $this->branch->id, 'status' => 'SENT', 'created_by' => $this->user->id]);
        $line = PurchaseOrderLine::create(['purchase_order_id' => $order->id, 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '2', 'unit_price' => '300']);
        $receipt = GoodsReceipt::create(['doc_number' => 'GRN-X', 'purchase_order_id' => $order->id, 'supplier_id' => $this->supplier->id, 'branch_id' => $this->branch->id, 'store_id' => $this->store->id, 'status' => 'POSTED', 'received_by' => $this->user->id]);

        // 10 strips of 10 is half a box of 200, not ten boxes.
        GoodsReceiptLine::create(['goods_receipt_id' => $receipt->id, 'purchase_order_line_id' => $line->id, 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['STR']->id, 'qty_ordered' => '2', 'qty_delivered' => '10', 'qty_accepted' => '10', 'batch_number' => 'B1', 'expiry_date' => now()->addYear()->toDateString(), 'unit_cost' => '15']);

        $this->assertSame('0.5000', $line->qtyAccepted());
        $this->assertSame('1.5000', $line->qtyOutstanding());

        $this->grantPermissions(['po.create'], 'Buyer');
        $this->getJson("/api/purchase-orders/{$order->id}")->assertOk()->assertJsonPath('lines.0.qty_received', '0.5000');
    }
}
