<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Services\Reports\ReportCatalogue;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * Part 20 — every report reads posted transactions, is permission-gated
 * individually, and exports with an audit trail.
 */
class ReportsHttpTest extends TestCase
{
    use BuildsBlueprintWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        // P2 is inside the 90-day minimum shelf life, so FEFO sells from P1 at 2.00.
        $this->receive('P1', now()->addYears(2)->toDateString(), '2000', '2.0000');
        $this->receive('P2', now()->addDays(60)->toDateString(), '1000', '2.5000');
        // 2 boxes retail cash at 500 (cost 2.00 × 400 = 800) and 1 box wholesale on credit.
        $this->checkout([$this->saleLine('BOX', '2', '500.0000')], [['method' => 'CASH', 'amount' => '1000.0000']]);
        $this->checkout([$this->saleLine('BOX', '1', '500.0000')], [], ['sale_mode' => 'WHOLESALE', 'customer_id' => $this->customer->id]);
        $this->grantPermissions(['report.view', 'report.financial.view', 'product.cost.view', 'audit.view']);
        Sanctum::actingAs($this->user);
    }

    public function test_the_catalogue_lists_only_what_the_user_may_run(): void
    {
        $all = $this->getJson('/api/reports')->assertOk()->json('data');
        $this->assertCount(count(ReportCatalogue::all()), $all);

        $this->grantPermissions(['report.view']);
        $keys = collect($this->getJson('/api/reports')->assertOk()->json('data'))->pluck('key');
        $this->assertTrue($keys->contains('sales.daily_summary'));
        $this->assertFalse($keys->contains('margin.by_product'), 'margin needs the cost permission');
        $this->assertFalse($keys->contains('finance.profit_and_loss'));
        $this->assertFalse($keys->contains('exceptions.voids'));
        $this->getJson('/api/reports/finance.profit_and_loss')->assertStatus(403);
        $this->getJson('/api/reports/no.such.report')->assertStatus(404);
    }

    public function test_every_report_in_the_catalogue_runs(): void
    {
        foreach (array_keys(ReportCatalogue::all()) as $key) {
            $params = $key === 'finance.customer_statement' ? '?customer_id='.$this->customer->id : '';
            $this->getJson("/api/reports/{$key}{$params}")
                ->assertOk()
                ->assertJsonPath('key', $key)
                ->assertJsonStructure(['columns', 'rows', 'totals', 'from', 'to', 'generated_at']);
        }
    }

    public function test_sales_and_margin_reports_agree_with_the_posted_documents(): void
    {
        $daily = $this->getJson('/api/reports/sales.daily_summary')->assertOk()->json();
        $this->assertSame(2, $daily['totals']['transactions']);
        $this->assertSame('1000.0000', $daily['totals']['retail_net']);
        $this->assertSame('500.0000', $daily['totals']['wholesale_net']);
        $this->assertSame('1200.0000', $daily['totals']['cogs'], '600 tablets at 2.00');
        $this->assertSame('300.0000', $daily['totals']['gross_profit']);

        $product = $this->getJson('/api/reports/margin.by_product')->assertOk()->json('rows.0');
        $this->assertSame('AMOX500', $product['code']);
        $this->assertSame('1500.0000', $product['net_sales']);
        $this->assertSame('20.00', $product['margin_pct']);
        $this->assertSame('25.00', $product['markup_pct']);

        $abc = $this->getJson('/api/reports/management.abc_analysis')->assertOk()->json();
        $this->assertSame('A', $abc['rows'][0]['class']);

        $kpi = $this->getJson('/api/reports/management.kpi_scorecard')->assertOk()->json('rows.0');
        $this->assertSame('500.0000', $kpi['ar_outstanding'], 'the credit sale is outstanding');
        $this->assertSame('100.00', $kpi['fefo_compliance_pct']);
    }

    public function test_top_products_gives_each_products_share_change_and_stock_cover(): void
    {
        $from = now()->subDays(9)->toDateString();
        $to = now()->toDateString();

        $report = $this->getJson("/api/reports/sales.top_products?from={$from}&to={$to}")->assertOk()->json();

        $row = $report['rows'][0];
        $this->assertSame(1, $row['rank']);
        $this->assertSame('AMOX500', $row['code']);
        $this->assertSame('A', $row['abc_class']);
        $this->assertSame('1500.0000', $row['net_sales']);
        $this->assertSame('100.00', $row['share_pct']);
        $this->assertSame('100.00', $row['cumulative_pct']);
        $this->assertSame('100.00', $row['basket_pct']);
        $this->assertSame('1000.0000', $row['retail_net']);
        $this->assertSame('500.0000', $row['wholesale_net']);
        $this->assertSame('300.0000', $row['gross_profit']);
        $this->assertSame('20.00', $row['sell_through_pct'], '600 sold, 2400 still on hand');
        $this->assertSame(40, $row['days_of_stock'], '2400 on hand at 60 a day');
        $this->assertSame('NEW', $row['trend']);
        $this->assertNull($row['change_pct']);
        $this->assertSame(2, $report['totals']['sales_count']);
        $this->assertSame(now()->subDays(19)->toDateString(), $report['previous_from']);
        $this->assertSame(now()->subDays(10)->toDateString(), $report['previous_to']);
    }

    public function test_top_products_compares_with_the_period_before(): void
    {
        DB::table('sales')->update(['posted_at' => now()->subDays(10)]);
        $this->checkout([$this->saleLine('BOX', '1', '500.0000')], [['method' => 'CASH', 'amount' => '500.0000']]);
        $from = now()->subDays(9)->toDateString();
        $to = now()->toDateString();

        $report = $this->getJson("/api/reports/sales.top_products?from={$from}&to={$to}")->assertOk()->json();

        $this->assertSame('500.0000', $report['rows'][0]['net_sales']);
        $this->assertSame('1500.0000', $report['rows'][0]['previous_net_sales']);
        $this->assertSame('-66.67', $report['rows'][0]['change_pct']);
        $this->assertSame('FALLING', $report['rows'][0]['trend']);
        $this->assertSame(0, $report['totals']['stopped_selling']);
    }

    public function test_inventory_and_finance_reports_read_the_ledger_and_journals(): void
    {
        $valuation = $this->getJson('/api/reports/inventory.valuation')->assertOk()->json();
        $this->assertSame('2400.0000', $valuation['totals']['qty_base'], '3000 received minus 600 sold');
        $this->assertSame('5300.0000', $valuation['totals']['value_at_cost'], '1400 × 2.00 + 1000 × 2.50');

        $expiry = $this->getJson('/api/reports/inventory.expiry_risk')->assertOk()->json();
        $this->assertSame('WARNING_90', $expiry['rows'][0]['tier']);
        $this->assertSame('2500.0000', $expiry['totals']['value_warning_90'], '1000 tablets of P2 at 2.50 expire within 90 days');

        $pl = $this->getJson('/api/reports/finance.profit_and_loss')->assertOk()->json('totals');
        $this->assertSame('1500.0000', $pl['revenue']);
        $this->assertSame('1200.0000', $pl['cost_of_sales']);
        $this->assertSame('300.0000', $pl['gross_profit']);

        $bs = $this->getJson('/api/reports/finance.balance_sheet')->assertOk()->json('totals');
        $this->assertTrue($bs['balances'], 'Assets = Liabilities + Equity');
        $this->assertSame('5300.0000', $bs['inventory_per_ledger']);

        $statement = $this->getJson('/api/reports/finance.customer_statement?customer_id='.$this->customer->id)->assertOk()->json();
        $this->assertSame('500.0000', $statement['totals']['closing_balance']);

        $checklist = $this->getJson('/api/reports/finance.period_close_checklist')->assertOk()->json();
        $inventoryCheck = collect($checklist['rows'])->firstWhere('check', 'Inventory ledger value equals GL account 1200');
        $this->assertTrue($inventoryCheck['passes'], $inventoryCheck['detail']);
    }

    public function test_valuation_estimates_the_sale_value_from_purchase_price_handling_and_margin(): void
    {
        $default = $this->getJson('/api/reports/inventory.valuation')->assertOk()->json();
        $this->assertSame('20', (string) (float) $default['assumptions']['margin_pct'], 'a 20% margin unless set');
        $this->assertSame(
            round((float) $default['totals']['value_at_retail'] * 1.2, 2),
            round((float) $default['totals']['estimated_sale_value'], 2),
        );

        $withHandling = $this->getJson('/api/reports/inventory.valuation?handling_pct=10&margin_pct=20')->assertOk()->json();
        $this->assertSame(
            round((float) $withHandling['totals']['value_at_retail'] * 1.1 * 1.2, 2),
            round((float) $withHandling['totals']['estimated_sale_value'], 2),
        );
        $this->assertSame('Value at wholesale', collect($withHandling['columns'])->firstWhere('key', 'value_at_retail')['label']);
    }

    public function test_valuation_exports_as_pdf_and_word(): void
    {
        $pdf = $this->get('/api/reports/inventory.valuation?format=pdf')->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $doc = $this->get('/api/reports/inventory.valuation?format=doc')->assertOk();
        $this->assertStringContainsString('application/msword', (string) $doc->headers->get('Content-Type'));
        $this->assertStringContainsString('Estimated sale value', $doc->getContent());
    }

    public function test_exports_are_csv_and_audited(): void
    {
        $response = $this->get('/api/reports/sales.by_product?format=csv')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('AMOX500', $response->getContent());
        $this->assertSame(1, AuditLog::where('action', 'REPORT_EXPORTED')->where('entity_id', 'sales.by_product')->count());
    }
}
