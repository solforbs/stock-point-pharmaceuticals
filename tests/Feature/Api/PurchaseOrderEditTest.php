<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

class PurchaseOrderEditTest extends TestCase
{
    use BuildsBlueprintWorld;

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

    public function test_an_order_with_goods_received_can_no_longer_be_edited(): void
    {
        $po = $this->postJson('/api/purchase-orders', $this->payload())->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk();
        $expiry = now()->addYears(2)->toDateString();
        $this->postJson('/api/goods-receipts', [
            'purchase_order_id' => $po['id'], 'supplier_id' => $this->supplier->id, 'store_id' => $this->store->id,
            'lines' => [['purchase_order_line_id' => $po['lines'][0]['id'], 'product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_delivered' => '4', 'qty_accepted' => '4', 'batch_number' => 'E-1', 'expiry_date' => $expiry, 'unit_cost' => '420']],
        ])->assertCreated();

        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->payload('12') + ['reason' => 'Too late to change'])
            ->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STATE');
    }

    public function test_a_draft_is_still_edited_without_a_reason(): void
    {
        $po = $this->postJson('/api/purchase-orders', $this->payload())->assertCreated()->json();
        $this->patchJson("/api/purchase-orders/{$po['id']}", $this->payload('11'))->assertOk()->assertJsonPath('status', 'DRAFT');
    }
}
