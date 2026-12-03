<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\ProductBatch;
use App\Models\StockLedger;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * PPB traceability: batch and expiry on the physical product must equal the
 * supplier's delivery note and invoice; mismatches are blocked or, with a
 * reason and the override permission, posted into quarantine — always audited.
 */
class GoodsReceiptVerificationTest extends TestCase
{
    use BuildsBlueprintWorld;

    private const BASE_PERMISSIONS = ['po.create', 'po.approve', 'grn.create', 'grn.correct', 'invoice.match', 'supplier.view', 'quality.release', 'stock.view', 'product.cost.view', 'audit.view'];

    private string $expiry;

    /** @var array<string, mixed> */
    private array $po;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->grantPermissions(self::BASE_PERMISSIONS);
        Sanctum::actingAs($this->user);
        $this->expiry = now()->addYears(2)->toDateString();
        $this->po = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'lines' => [['product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '10', 'unit_price' => '420']],
        ])->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$this->po['id']}/approve")->assertOk();
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $header
     * @return array<string, mixed>
     */
    private function receipt(array $line = [], array $header = []): array
    {
        return $header + [
            'purchase_order_id' => $this->po['id'],
            'supplier_id' => $this->supplier->id,
            'store_id' => $this->store->id,
            'delivery_note_number' => 'DN-4410',
            'lines' => [$line + [
                'purchase_order_line_id' => $this->po['lines'][0]['id'],
                'product_id' => $this->amox->id,
                'uom_id' => $this->uoms['BOX']->id,
                'qty_delivered' => '10', 'qty_accepted' => '10',
                'batch_number' => 'AMX-2026-01', 'expiry_date' => $this->expiry,
                'dn_batch_number' => 'AMX-2026-01', 'dn_expiry_date' => $this->expiry,
                'unit_cost' => '420',
            ]],
        ];
    }

    public function test_matching_documents_verify_the_receipt_ignoring_only_case_and_whitespace(): void
    {
        $payload = $this->receipt([
            'batch_number' => 'amx-2026-01',
            'dn_batch_number' => '  AMX-2026-01 ',
            'inv_batch_number' => 'Amx-2026-01', 'inv_expiry_date' => $this->expiry,
        ]);

        $grn = $this->postJson('/api/goods-receipts', $payload)->assertCreated()
            ->assertJsonPath('delivery_note_number', 'DN-4410')
            ->assertJsonPath('verification_status', 'VERIFIED')
            ->assertJsonPath('lines.0.verification_status', 'VERIFIED')
            ->assertJsonPath('lines.0.batch.verification_status', 'VERIFIED')
            ->assertJsonPath('lines.0.batch.status', 'PENDING_QC')
            ->json();

        $entry = AuditLog::where('action', 'GRN_VERIFIED')->where('entity_id', $grn['id'])->sole();
        $this->assertSame('DN-4410', $entry->after_json['delivery_note_number']);
        $this->assertSame('VERIFIED', $entry->after_json['lines'][0]['status']);
    }

    public function test_a_batch_that_differs_by_one_character_is_blocked_and_recorded(): void
    {
        $before = StockLedger::count();
        $this->postJson('/api/goods-receipts', $this->receipt(['dn_batch_number' => 'AMX-2026-0I']))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'GRN_VERIFICATION_MISMATCH')
            ->assertJsonPath('error.findings.0.line', 1)
            ->assertJsonPath('error.findings.0.findings.0.document', 'delivery_note')
            ->assertJsonPath('error.findings.0.findings.0.field', 'batch_number');

        $this->assertSame($before, StockLedger::count(), 'nothing is received');
        $this->assertSame(0, ProductBatch::where('batch_number', 'AMX-2026-01')->count());
        $this->assertSame(1, AuditLog::where('action', 'GRN_VERIFICATION_BLOCKED')->where('reference', 'DN-4410')->count());
    }

    public function test_an_expiry_that_differs_from_the_delivery_note_or_invoice_is_a_mismatch(): void
    {
        $other = now()->addYears(2)->addDay()->toDateString();

        $this->postJson('/api/goods-receipts', $this->receipt(['dn_expiry_date' => $other]))
            ->assertStatus(422)->assertJsonPath('error.findings.0.findings.0.field', 'expiry_date');

        $this->postJson('/api/goods-receipts', $this->receipt(['inv_batch_number' => 'AMX-2026-01', 'inv_expiry_date' => $other]))
            ->assertStatus(422)->assertJsonPath('error.findings.0.findings.0.document', 'invoice');
    }

    public function test_the_delivery_note_values_are_mandatory(): void
    {
        $payload = $this->receipt();
        // Explicitly blank, so the shared test helper does not fill them in.
        $payload['delivery_note_number'] = '';
        $payload['lines'][0]['dn_batch_number'] = '';

        $this->postJson('/api/goods-receipts', $payload)->assertStatus(422)->assertJsonValidationErrors(['delivery_note_number', 'lines.0.dn_batch_number']);
    }

    public function test_an_override_needs_the_permission_and_is_audited_when_refused(): void
    {
        $payload = $this->receipt(['dn_batch_number' => 'AMX-OTHER'], ['verification_override_reason' => 'Label reprinted by supplier']);

        $this->postJson('/api/goods-receipts', $payload)->assertStatus(403);
        $this->assertSame(0, ProductBatch::where('batch_number', 'AMX-2026-01')->count());
        $this->assertSame(1, AuditLog::where('action', 'GRN_VERIFICATION_OVERRIDE_DENIED')->count());
    }

    public function test_an_authorised_override_posts_the_stock_into_quarantine_and_audits_the_reason(): void
    {
        $this->grantPermissions([...self::BASE_PERMISSIONS, 'grn.verify.override']);

        $grn = $this->postJson('/api/goods-receipts', $this->receipt(['dn_batch_number' => 'AMX-OTHER'], ['verification_override_reason' => 'Label reprinted by supplier']))
            ->assertCreated()
            ->assertJsonPath('verification_status', 'OVERRIDDEN')
            ->assertJsonPath('lines.0.verification_status', 'OVERRIDDEN')
            ->assertJsonPath('lines.0.verification_override_reason', 'Label reprinted by supplier')
            ->assertJsonPath('lines.0.verification_findings.0.field', 'batch_number')
            ->assertJsonPath('lines.0.batch.status', 'QUARANTINED')
            ->assertJsonPath('lines.0.batch.verification_status', 'OVERRIDDEN')
            ->json();

        $entry = AuditLog::where('action', 'GRN_VERIFICATION_OVERRIDDEN')->where('entity_id', $grn['id'])->sole();
        $this->assertSame('Label reprinted by supplier', $entry->reason);
        $this->assertSame($this->user->id, $entry->user_id);
        $this->assertSame('AMX-OTHER', $entry->after_json['lines'][0]['dn_batch_number']);
        $this->assertSame(1, AuditLog::where('action', 'BATCH_QUARANTINED')->where('entity_id', $grn['lines'][0]['batch']['id'])->count());

        $this->getJson('/api/inventory/stock?product_id='.$this->amox->id)->assertJsonPath('data.0.free_to_sell', '0.0000');
    }

    public function test_a_batch_whose_record_still_mismatches_cannot_be_released(): void
    {
        $this->grantPermissions([...self::BASE_PERMISSIONS, 'grn.verify.override']);
        $grn = $this->postJson('/api/goods-receipts', $this->receipt())->assertCreated()->json();
        $batch = ProductBatch::findOrFail($grn['lines'][0]['batch']['id']);
        $batch->update(['verification_status' => 'MISMATCH']);

        $this->postJson("/api/batches/{$batch->id}/release")->assertStatus(409);
        $this->assertSame('PENDING_QC', $batch->fresh()->status);
    }

    public function test_correcting_the_batch_must_still_agree_with_the_delivery_note(): void
    {
        $grn = $this->postJson('/api/goods-receipts', $this->receipt())->assertCreated()->json();
        $line = $grn['lines'][0];
        $correction = fn (array $extra) => ['reason' => 'Mis-keyed batch', 'lines' => [[
            'id' => $line['id'], 'qty_accepted' => '10', 'uom_id' => $line['uom_id'], 'unit_cost' => '420',
            'batch_number' => 'AMX-2026-99', 'expiry_date' => $this->expiry,
        ] + $extra]];

        $this->postJson("/api/goods-receipts/{$grn['id']}/correct", $correction([]))->assertStatus(409)->assertJsonPath('error.code', 'GRN_CORRECTION_BLOCKED');
        $this->assertSame('AMX-2026-01', ProductBatch::findOrFail($line['batch']['id'])->batch_number);

        $this->postJson("/api/goods-receipts/{$grn['id']}/correct", $correction(['dn_batch_number' => 'AMX-2026-99', 'dn_expiry_date' => $this->expiry]))->assertOk();
        $this->assertSame('AMX-2026-99', ProductBatch::findOrFail($line['batch']['id'])->batch_number);
        $this->assertSame(1, AuditLog::where('action', 'GRN_VERIFIED')->where('entity_id', $grn['id'])->where('after_json->via', 'correction')->count());
    }

    public function test_an_invoice_line_with_a_different_batch_is_flagged_and_cannot_be_matched(): void
    {
        $this->postJson('/api/goods-receipts', $this->receipt())->assertCreated();
        $invoiceLine = fn (array $extra) => ['purchase_order_line_id' => $this->po['lines'][0]['id'], 'product_id' => $this->amox->id, 'qty' => '10', 'unit_price' => '420'] + $extra;
        $post = fn (array $extra) => $this->postJson('/api/supplier-invoices', [
            'supplier_id' => $this->supplier->id, 'invoice_number' => 'INV-'.uniqid(), 'invoice_date' => now()->toDateString(),
            'lines' => [$invoiceLine($extra)],
        ])->assertCreated()->json();

        $bad = $post(['batch_number' => 'AMX-2026-02', 'expiry_date' => $this->expiry]);
        $this->assertSame('MISMATCH', $bad['lines'][0]['verification_status']);
        $this->assertSame(1, AuditLog::where('action', 'SUPPLIER_INVOICE_BATCH_MISMATCH')->where('entity_id', $bad['id'])->count());
        $this->postJson("/api/supplier-invoices/{$bad['id']}/match")->assertOk()->assertJsonPath('matched', false);
        $this->getJson("/api/supplier-invoices/{$bad['id']}/comparison")->assertOk()->assertJsonPath('lines.0.checks.batch_expiry', false)->assertJsonPath('would_match', false);

        $good = $post(['batch_number' => ' amx-2026-01', 'expiry_date' => $this->expiry]);
        $this->assertSame('VERIFIED', $good['lines'][0]['verification_status']);
        $this->assertSame(1, AuditLog::where('action', 'SUPPLIER_INVOICE_BATCH_VERIFIED')->where('entity_id', $good['id'])->count());
        $this->postJson("/api/supplier-invoices/{$good['id']}/match")->assertOk()->assertJsonPath('matched', true);
    }
}
