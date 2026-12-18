<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockLedger;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * A purchase order or goods receipt is opened as a draft that takes its
 * document number at once, autosaves with a revision check, and only becomes
 * a real order or receipt when it is posted.
 */
class ProcurementDraftTest extends TestCase
{
    use BuildsBlueprintWorld;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:30:00');
        $this->buildWorld();
        $this->grantPermissions(['po.create', 'po.approve', 'grn.create', 'supplier.view', 'stock.view']);
        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_new_purchase_order_draft_takes_the_next_document_number_straight_away(): void
    {
        $first = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();
        $second = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();

        $this->assertTrue($first['is_draft']);
        $this->assertSame('DRAFT', $first['status']);
        $this->assertSame(0, $first['draft_revision']);
        $this->assertSame(
            (int) preg_replace('/\D/', '', $first['doc_number']) + 1,
            (int) preg_replace('/\D/', '', $second['doc_number']),
        );
    }

    public function test_an_autosave_keeps_partly_typed_entries_and_moves_the_revision_on(): void
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();

        $this->saveDraft($po['id'], 0, [
            'supplier_id' => null,
            'lines' => [['product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '10.', 'unit_price' => '']],
        ])->assertOk()->assertJsonPath('draft_revision', 1);

        $this->assertSame('10.', PurchaseOrder::findOrFail($po['id'])->draft_payload['lines'][0]['qty_ordered']);
        $this->assertSame(0, PurchaseOrderLine::count());
    }

    public function test_a_save_against_an_older_revision_is_refused_so_nothing_is_overwritten(): void
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();
        $this->saveDraft($po['id'], 0, ['supplier_id' => $this->supplier->id, 'lines' => []])->assertOk();

        $this->saveDraft($po['id'], 0, ['supplier_id' => null, 'lines' => []])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DRAFT_CONFLICT')
            ->assertJsonPath('error.details.current_revision', 1);

        $this->assertSame($this->supplier->id, PurchaseOrder::findOrFail($po['id'])->supplier_id);
    }

    public function test_posting_writes_the_lines_and_the_order_then_goes_through_approval(): void
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();
        $this->saveDraft($po['id'], 0, ['supplier_id' => $this->supplier->id, 'lines' => []])->assertOk();

        $posted = $this->postJson("/api/purchase-orders/{$po['id']}/post", $this->completeOrder(1))
            ->assertCreated()
            ->assertJsonPath('is_draft', false)
            ->assertJsonPath('doc_number', $po['doc_number'])
            ->json();

        $this->assertCount(1, $posted['lines']);
        $this->assertNull(PurchaseOrder::findOrFail($po['id'])->draft_payload);
        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk()->assertJsonPath('status', 'APPROVED');
    }

    public function test_a_draft_that_does_not_pass_posting_stays_a_draft_with_its_revision(): void
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();

        $this->postJson("/api/purchase-orders/{$po['id']}/post", ['base_revision' => 0, 'supplier_id' => $this->supplier->id, 'lines' => []])->assertStatus(422);

        $model = PurchaseOrder::findOrFail($po['id']);
        $this->assertTrue($model->is_draft);
        $this->assertSame(0, $model->draft_revision);
        $this->assertSame(0, PurchaseOrderLine::count());
    }

    public function test_a_draft_cannot_be_approved_or_edited_as_an_order(): void
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();

        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertStatus(409);
        $this->patchJson("/api/purchase-orders/{$po['id']}", ['supplier_id' => $this->supplier->id, 'lines' => []])->assertStatus(409);
    }

    public function test_a_discarded_purchase_order_draft_is_removed_and_a_posted_one_cannot_be_discarded(): void
    {
        $draft = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();
        $this->deleteJson("/api/purchase-orders/{$draft['id']}/draft")->assertNoContent();
        $this->assertNull(PurchaseOrder::find($draft['id']));

        $posted = $this->createPostedOrder();
        $this->deleteJson("/api/purchase-orders/{$posted['id']}/draft")->assertStatus(409)->assertJsonPath('error.code', 'NOT_A_DRAFT');
    }

    public function test_a_goods_receipt_draft_is_opened_from_an_order_and_posted_under_its_own_number(): void
    {
        $order = $this->createPostedOrder();

        $grn = $this->postJson('/api/goods-receipts/drafts', ['purchase_order_id' => $order['id']])
            ->assertCreated()
            ->assertJsonPath('status', 'DRAFT')
            ->json();
        $this->assertNotEmpty($grn['doc_number']);

        $this->saveGrnDraft($grn['id'], 0, $this->receiptPayload($order))->assertOk()->assertJsonPath('draft_revision', 1);

        $posted = $this->postJson("/api/goods-receipts/{$grn['id']}/post", $this->receiptPayload($order) + ['base_revision' => 1])
            ->assertCreated()
            ->assertJsonPath('status', 'POSTED')
            ->assertJsonPath('doc_number', $grn['doc_number'])
            ->json();

        $this->assertCount(1, $posted['lines']);
        $this->assertNotNull(GoodsReceipt::findOrFail($grn['id'])->received_at);
        $this->assertSame(1, StockLedger::where('source_doc_id', $grn['id'])->count());
    }

    public function test_a_posted_goods_receipt_cannot_be_saved_as_a_draft_or_discarded(): void
    {
        $order = $this->createPostedOrder();
        $grn = $this->postJson('/api/goods-receipts/drafts', ['purchase_order_id' => $order['id']])->assertCreated()->json();
        $this->postJson("/api/goods-receipts/{$grn['id']}/post", $this->receiptPayload($order) + ['base_revision' => 0])->assertCreated();

        $this->saveGrnDraft($grn['id'], 1, $this->receiptPayload($order))->assertStatus(409)->assertJsonPath('error.code', 'NOT_A_DRAFT');
        $this->deleteJson("/api/goods-receipts/{$grn['id']}/draft")->assertStatus(409);
    }

    public function test_a_goods_receipt_draft_can_be_discarded(): void
    {
        $grn = $this->postJson('/api/goods-receipts/drafts')->assertCreated()->json();

        $this->deleteJson("/api/goods-receipts/{$grn['id']}/draft")->assertNoContent();
        $this->assertNull(GoodsReceipt::find($grn['id']));
    }

    /**
     * A purchase order posted from a complete draft and approved, ready to receive against.
     *
     * @return array<string, mixed>
     */
    private function createPostedOrder(): array
    {
        $po = $this->postJson('/api/purchase-orders/drafts')->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$po['id']}/post", $this->completeOrder(0))->assertCreated();
        $this->postJson("/api/purchase-orders/{$po['id']}/approve")->assertOk();

        return PurchaseOrder::with('lines')->findOrFail($po['id'])->toArray();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function saveDraft(string $id, int $revision, array $body): TestResponse
    {
        return $this->putJson("/api/purchase-orders/{$id}/draft", ['base_revision' => $revision] + $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function saveGrnDraft(string $id, int $revision, array $body): TestResponse
    {
        return $this->putJson("/api/goods-receipts/{$id}/draft", ['base_revision' => $revision] + $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function completeOrder(int $revision): array
    {
        return [
            'base_revision' => $revision,
            'supplier_id' => $this->supplier->id,
            'lines' => [[
                'product_id' => $this->amox->id,
                'uom_id' => $this->uoms['BOX']->id,
                'qty_ordered' => '10',
                'unit_price' => '420',
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function receiptPayload(array $order): array
    {
        return [
            'purchase_order_id' => $order['id'],
            'supplier_id' => $this->supplier->id,
            'store_id' => $this->store->id,
            'received_on' => '2026-12-15',
            'lines' => [[
                'purchase_order_line_id' => $order['lines'][0]['id'],
                'product_id' => $this->amox->id,
                'uom_id' => $this->uoms['BOX']->id,
                'qty_delivered' => '10',
                'qty_accepted' => '10',
                'qty_rejected' => '0',
                'batch_number' => 'AMX-DRAFT',
                'expiry_date' => now()->addYears(2)->toDateString(),
                'unit_cost' => '420',
            ]],
        ];
    }
}
