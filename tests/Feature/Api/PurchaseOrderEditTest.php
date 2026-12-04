<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductUom;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

class PurchaseOrderEditTest extends TestCase
{
    use BuildsBlueprintWorld;

    private Product $para;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->grantPermissions(['po.create', 'po.approve', 'grn.create', 'invoice.match', 'supplier.view', 'stock.view']);
        Sanctum::actingAs($this->user);
    }

    /** @return array<string, mixed> */
    private function payload(string $qty = '10'): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'lines' => [['product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => $qty, 'unit_price' => '420']],
        ];
    }

    public function test_an_approved_order_can_be_amended_with_a_reason_and_goes_back_to_draft(): void
    {
        $po = $this->postJson('/api/purchase-orders', $this->payload())->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk();
        $this->postJson("/api/purchase-orders/{$po['id']}/send")->assertOk()->assertJsonPath('status', 'SENT');

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->payload('12'))->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->payload('12') + ['reason' => 'Supplier agreed a larger quantity'])
            ->assertOk()->assertJsonPath('status', 'DRAFT')->assertJsonPath('sent_at', null)->assertJsonPath('lines.0.qty_ordered', '12.0000');

        $entry = AuditLog::where('action', 'PO_UPDATED')->where('entity_id', $po['id'])->sole();
        $this->assertSame('Supplier agreed a larger quantity', $entry->reason);
        $this->assertSame('SENT', $entry->before_json['status']);
        $this->assertSame('DRAFT', $entry->after_json['status']);

        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk()->assertJsonPath('status', 'APPROVED');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the order and its payload, with 4 of 10 boxes received. */
    private function partlyReceivedOrder(): array
    {
        $para = Product::create([
            'organisation_id' => $this->org->id, 'code' => 'PARA-E', 'name' => 'Paracetamol 500mg',
            'base_uom_id' => $this->uoms['TAB']->id, 'is_active' => true,
        ]);
        ProductUom::create(['product_id' => $para->id, 'uom_id' => $this->uoms['TAB']->id, 'factor_to_base' => 1, 'is_base' => true, 'is_purchase' => true, 'is_sales' => true]);
        $this->para = $para;

        $payload = $this->payload();
        $payload['lines'][] = ['product_id' => $para->id, 'uom_id' => $this->uoms['TAB']->id, 'qty_ordered' => '500', 'unit_price' => '2'];
        $po = $this->postJson('/api/purchase-orders', $payload)->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk();
        $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po['id'], 'supplier_id' => $this->supplier->id, 'store_id' => $this->store->id,
            'lines' => [['purchase_order_line_id' => $po['lines'][0]['id'], 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_delivered' => '4', 'qty_accepted' => '4', 'batch_number' => 'E-1', 'expiry_date' => now()->addYears(2)->toDateString(), 'unit_cost' => '420']],
        ])->assertCreated();

        return [$po, $po['lines']];
    }

    /** @return array<string, mixed> */
    private function editPayload(array $po, array $lines, string $reason = 'Supplier changed the order'): array
    {
        return ['supplier_id' => $this->supplier->id, 'reason' => $reason, 'lines' => $lines];
    }

    public function test_an_order_with_goods_received_can_gain_a_product_and_lose_an_unreceived_one(): void
    {
        [$po, $lines] = $this->partlyReceivedOrder();
        $received = $lines[0];
        $this->assertNotNull($this->para);
        $ibuprofen = Product::create([
            'organisation_id' => $this->org->id, 'code' => 'IBU-E', 'name' => 'Ibuprofen 400mg',
            'base_uom_id' => $this->uoms['TAB']->id, 'is_active' => true,
        ]);
        ProductUom::create(['product_id' => $ibuprofen->id, 'uom_id' => $this->uoms['TAB']->id, 'factor_to_base' => 1, 'is_base' => true, 'is_purchase' => true, 'is_sales' => true]);

        $edited = $this->patchJson("/api/purchase-orders/{$po['id']}", $this->editPayload($po, [
            ['id' => $received['id'], 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '8', 'unit_price' => '420'],
            ['product_id' => $ibuprofen->id, 'uom_id' => $this->uoms['TAB']->id, 'qty_ordered' => '300', 'unit_price' => '3'],
        ]))->assertOk()->assertJsonPath('status', 'PARTIALLY_RECEIVED')->assertJsonCount(2, 'lines')->json();

        $this->assertSame($received['id'], $edited['lines'][0]['id'] ?? $received['id'], 'the received line is updated in place');
        $entry = AuditLog::where('action', 'PO_UPDATED')->where('entity_id', $po['id'])->sole();
        $this->assertSame('Supplier changed the order', $entry->reason);
        $this->assertCount(2, $entry->before_json['lines']);
        $this->assertCount(2, $entry->after_json['lines']);
    }

    public function test_a_received_line_cannot_be_removed_or_cut_below_what_arrived(): void
    {
        [$po, $lines] = $this->partlyReceivedOrder();
        $received = $lines[0];
        $other = $lines[1];
        $keep = ['id' => $received['id'], 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '10', 'unit_price' => '420'];

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->editPayload($po, [
            ['id' => $other['id'], 'product_id' => $this->para->id, 'uom_id' => $this->uoms['TAB']->id, 'qty_ordered' => '500', 'unit_price' => '2'],
        ]))->assertStatus(422)->assertJsonPath('error.code', 'PO_LINE_LOCKED');

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->editPayload($po, [['qty_ordered' => '3'] + $keep]))
            ->assertStatus(422)->assertJsonPath('error.code', 'PO_LINE_LOCKED');

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->editPayload($po, [$keep]))->assertOk()->assertJsonCount(1, 'lines');
    }

    public function test_editing_an_order_with_goods_received_needs_a_reason_and_approval_rights(): void
    {
        [$po, $lines] = $this->partlyReceivedOrder();
        $keep = [['id' => $lines[0]['id'], 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '10', 'unit_price' => '420']];

        $this->patchJson("/api/purchase-orders/{$po['id']}", ['supplier_id' => $this->supplier->id, 'lines' => $keep])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->grantPermissions(['po.create', 'grn.create', 'invoice.match', 'supplier.view', 'stock.view']);
        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->editPayload($po, $keep))->assertStatus(403);
    }

    public function test_a_draft_is_still_edited_without_a_reason(): void
    {
        $po = $this->postJson('/api/purchase-orders', $this->payload())->assertCreated()->json();
        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->payload('11'))->assertOk()->assertJsonPath('status', 'DRAFT');
    }
}
