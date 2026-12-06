<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\StockLedger;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * A delivery that arrived on an earlier day can be receipted later and keeps
 * the day it arrived.
 */
class GoodsReceiptReceivedDateTest extends TestCase
{
    use BuildsBlueprintWorld;

    /** @var array<string, mixed> */
    private array $po;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:30:00');
        $this->buildWorld();
        $this->grantPermissions(['po.create', 'po.approve', 'grn.create', 'supplier.view', 'stock.view']);
        Sanctum::actingAs($this->user);
        $this->po = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'lines' => [['product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'qty_ordered' => '10', 'unit_price' => '420']],
        ])->assertCreated()->json();
        $this->postJson("/api/purchase-orders/{$this->po['id']}/approve")->assertOk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_receipt_dated_on_the_day_of_delivery_carries_that_date(): void
    {
        $grn = $this->receive(['received_on' => '2026-12-11'])->assertCreated()->json();

        $model = GoodsReceipt::findOrFail($grn['id']);
        $this->assertSame('2026-12-11', $model->received_at->toDateString());
        $this->assertSame('2026-12-11', StockLedger::where('source_doc_id', $model->id)->firstOrFail()->txn_datetime->toDateString());
        $this->assertSame('2026-12-11', JournalEntry::where('source_doc_id', $model->id)->firstOrFail()->entry_date->toDateString());
    }

    public function test_without_a_date_the_receipt_is_dated_today(): void
    {
        $grn = $this->receive([])->assertCreated()->json();

        $this->assertSame('2026-12-15', GoodsReceipt::findOrFail($grn['id'])->received_at->toDateString());
    }

    public function test_a_future_delivery_date_is_refused(): void
    {
        $this->receive(['received_on' => '2026-12-16'])->assertStatus(422);
        $this->assertSame(0, GoodsReceipt::count());
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function receive(array $header): TestResponse
    {
        return $this->postJson('/api/goods-receipts', $header + [
            'purchase_order_id' => $this->po['id'],
            'supplier_id' => $this->supplier->id,
            'store_id' => $this->store->id,
            'lines' => [[
                'purchase_order_line_id' => $this->po['lines'][0]['id'],
                'product_id' => $this->amox->id,
                'uom_id' => $this->uoms['BOX']->id,
                'qty_delivered' => '10', 'qty_accepted' => '10',
                'batch_number' => 'AMX-1', 'expiry_date' => now()->addYears(2)->toDateString(),
                'unit_cost' => '420',
            ]],
        ]);
    }
}
