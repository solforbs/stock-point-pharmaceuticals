<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsBlueprintWorld;
use Tests\TestCase;

/**
 * The system administrator sees sales value and volume across institutions,
 * by day, week, month and year.
 */
class InstitutionDashboardTest extends TestCase
{
    use BuildsBlueprintWorld;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00'); // a Wednesday
        $this->buildWorld();
        (new PermissionSeeder)->run();
        (new RoleSeeder)->run();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_totals_value_and_volume_for_today_this_week_month_and_year(): void
    {
        $this->sale('2026-12-09 09:00:00', '1000');   // today
        $this->sale('2026-12-07 09:00:00', '500');    // Monday, this week
        $this->sale('2026-12-02 09:00:00', '250');    // earlier this month
        $this->sale('2026-03-10 09:00:00', '100');    // earlier this year
        $this->sale('2025-12-30 09:00:00', '999');    // last year
        $this->sale('2026-12-09 09:30:00', '700', 'VOIDED'); // never counts

        Sanctum::actingAs($this->platformAdmin());

        $summary = $this->getJson('/api/platform/institution-dashboard')->assertOk()->json('summary');

        $this->assertSame(['value' => '1000.00', 'volume' => 1], ['value' => $summary['daily']['value'], 'volume' => $summary['daily']['volume']]);
        $this->assertSame(['1500.00', 2], [$summary['weekly']['value'], $summary['weekly']['volume']]);
        $this->assertSame(['1750.00', 3], [$summary['monthly']['value'], $summary['monthly']['volume']]);
        $this->assertSame(['1850.00', 4], [$summary['annual']['value'], $summary['annual']['volume']]);
    }

    public function test_the_trend_buckets_by_the_chosen_period_and_lists_each_institution(): void
    {
        $this->sale('2026-12-09 09:00:00', '1000');
        $this->sale('2026-12-08 09:00:00', '400');
        $this->sale('2026-11-20 09:00:00', '300');

        Sanctum::actingAs($this->platformAdmin());

        $daily = $this->getJson('/api/platform/institution-dashboard?period=daily')->assertOk()->json();
        $this->assertCount(14, $daily['series']);
        $this->assertSame('1000.00', collect($daily['series'])->firstWhere('key', '2026-12-09')['value']);
        $this->assertSame('400.00', collect($daily['series'])->firstWhere('key', '2026-12-08')['value']);

        $monthly = $this->getJson('/api/platform/institution-dashboard?period=monthly')->json();
        $this->assertCount(12, $monthly['series']);
        $this->assertSame('1400.00', collect($monthly['series'])->firstWhere('key', '2026-12-01')['value']);
        $this->assertSame('300.00', collect($monthly['series'])->firstWhere('key', '2026-11-01')['value']);
        $this->assertSame($this->org->id, $monthly['institutions'][0]['id']);
        $this->assertSame('1400.00', $monthly['institutions'][0]['value']);
        $this->assertSame('100.0', $monthly['institutions'][0]['share']);
    }

    public function test_it_can_be_narrowed_to_one_institution(): void
    {
        $this->sale('2026-12-09 09:00:00', '1000');
        Sanctum::actingAs($this->platformAdmin());

        $this->getJson('/api/platform/institution-dashboard?organisation_id='.fake()->uuid())->assertStatus(422);
        $this->getJson('/api/platform/institution-dashboard?organisation_id='.$this->org->id)
            ->assertOk()->assertJsonPath('summary.daily.value', '1000.00');
    }

    public function test_institution_staff_cannot_open_it(): void
    {
        $this->grantPermissions(['sale.view']);
        Sanctum::actingAs($this->user);

        $this->getJson('/api/platform/institution-dashboard')->assertForbidden();
    }

    private function platformAdmin(): User
    {
        $this->artisan('user:create-admin', ['email' => 'sysadmin@stockpoint.test', '--password' => 'a-long-enough-password'])->assertSuccessful();

        return User::where('email', 'sysadmin@stockpoint.test')->firstOrFail();
    }

    private function sale(string $at, string $total, string $status = 'POSTED'): Sale
    {
        static $n = 0;

        return Sale::create([
            'organisation_id' => $this->org->id, 'branch_id' => $this->branch->id, 'store_id' => $this->store->id,
            'sale_mode' => 'RETAIL', 'user_id' => $this->user->id, 'doc_number' => 'T-'.++$n, 'status' => $status,
            'subtotal' => $total, 'discount_total' => '0', 'tax_total' => '0', 'grand_total' => $total, 'cost_total' => '0',
            'idempotency_key' => 'dash-'.$n, 'posted_at' => $at,
        ]);
    }
}
