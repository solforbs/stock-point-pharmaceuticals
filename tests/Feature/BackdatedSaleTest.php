<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\StockLedger;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * A sale that was not recorded on the day can be entered later and dated
 * as of the day it happened, by a user holding sale.backdate.
 */
class BackdatedSaleTest extends TestCase
{
    use BuildsBlueprintWorld;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:30:00');
        $this->buildWorld();
        $this->receive('B1', now()->addYears(2)->toDateString(), '2000', '2.0000');
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view']);
        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_sale_can_be_dated_yesterday_and_every_record_carries_that_date(): void
    {
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view', 'sale.backdate']);

        $sale = $this->checkout(['sale_date' => '2026-12-14', 'backdate_reason' => 'Till was down, paper slip kept'])
            ->assertCreated()
            ->json();

        $model = Sale::findOrFail($sale['id']);
        $this->assertSame('2026-12-14', $model->posted_at->toDateString());
        $this->assertSame('POSTED', $model->status);
        $this->assertSame('2026-12-14', StockLedger::where('source_doc_id', $model->id)->firstOrFail()->txn_datetime->toDateString());
        $this->assertSame('2026-12-14', Payment::where('customer_id', $model->customer_id)->orWhere('received_by', $this->user->id)->firstOrFail()->received_at->toDateString());
        $this->assertSame('2026-12-14', JournalEntry::where('source_doc_id', $model->id)->firstOrFail()->entry_date->toDateString());

        $this->getJson('/api/inventory/stock?product_id='.$this->amox->id)->assertJsonPath('data.0.on_hand', '1600.0000');
    }

    public function test_the_audit_log_records_who_the_effective_date_and_the_actual_entry_time(): void
    {
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view', 'sale.backdate']);

        $sale = $this->checkout(['sale_date' => '2026-12-14', 'backdate_reason' => 'Forgot to ring it up'])->assertCreated()->json();

        $log = AuditLog::where('action', 'SALE_BACKDATED')->where('entity_id', $sale['id'])->firstOrFail();
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame('Forgot to ring it up', $log->reason);
        $this->assertSame('2026-12-14', $log->after_json['effective_date']);
        $this->assertSame('2026-12-15', Carbon::parse($log->after_json['entered_at'])->toDateString());
        $this->assertSame('2026-12-15', $log->occurred_at->toDateString());
    }

    public function test_a_future_date_is_refused_even_with_the_permission(): void
    {
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view', 'sale.backdate']);

        $this->checkout(['sale_date' => '2026-12-16', 'backdate_reason' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SALE_DATE_IN_FUTURE');
        $this->assertSame(0, Sale::count());
    }

    public function test_a_past_date_needs_the_backdate_permission(): void
    {
        $this->checkout(['sale_date' => '2026-12-14', 'backdate_reason' => 'Forgot'])->assertForbidden();
        $this->assertSame(0, Sale::count());
    }

    public function test_a_reason_is_required_for_a_past_date(): void
    {
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view', 'sale.backdate']);

        $this->checkout(['sale_date' => '2026-12-14'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BACKDATE_REASON_REQUIRED');
    }

    public function test_today_as_the_sale_date_is_an_ordinary_sale_needing_no_permission(): void
    {
        $sale = $this->checkout(['sale_date' => '2026-12-15'])->assertCreated()->json();

        $this->assertSame('2026-12-15', Sale::findOrFail($sale['id'])->posted_at->toDateString());
        $this->assertSame(0, AuditLog::where('action', 'SALE_BACKDATED')->count());
    }

    public function test_a_closed_financial_period_refuses_the_sale_and_posts_nothing(): void
    {
        $this->grantPermissions(['sale.create', 'sale.view', 'stock.view', 'sale.backdate']);
        FinancialPeriod::create([
            'organisation_id' => $this->org->id, 'fiscal_year' => 2026, 'period_no' => 11,
            'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'status' => 'CLOSED',
        ]);

        $this->checkout(['sale_date' => '2026-11-20', 'backdate_reason' => 'Late paperwork'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PERIOD_CLOSED');

        $this->assertSame(0, Sale::count());
        $this->assertSame(0, StockLedger::where('txn_type', 'SALE')->count());
        $this->getJson('/api/inventory/stock?product_id='.$this->amox->id)->assertJsonPath('data.0.on_hand', '2000.0000');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function checkout(array $extra): TestResponse
    {
        $quote = $this->postJson('/api/pricing/quote', [
            'sale_mode' => 'RETAIL',
            'store_id' => $this->store->id,
            'lines' => [['product_id' => $this->amox->id, 'uom_id' => $this->uoms['BOX']->id, 'quantity' => '2']],
        ])->assertOk()->json();

        return $this->postJson('/api/sales/checkout', [
            'quote_id' => $quote['quote_id'],
            'store_id' => $this->store->id,
            'payments' => [['method' => 'CASH', 'amount' => $quote['totals']['grand_total']]],
        ] + $extra, ['Idempotency-Key' => 'bd-'.md5(json_encode($extra))]);
    }
}
