<?php

namespace App\Services\Admin;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The system administrator's view of sales across every institution: value
 * (grand total of posted sales) and volume (number of sales), by day, week,
 * month and year. Voided sales never count. Weeks run Monday to Sunday.
 */
class InstitutionSalesService
{
    public const Periods = ['daily', 'weekly', 'monthly', 'annual'];

    /** How many buckets the trend shows for each period. */
    private const Buckets = ['daily' => 14, 'weekly' => 12, 'monthly' => 12, 'annual' => 5];

    /**
     * @return array{
     *     period: string,
     *     summary: array<string, array{label: string, value: string, volume: int}>,
     *     series: list<array{key: string, label: string, value: string, volume: int}>,
     *     institutions: list<array{id: string, name: string, value: string, volume: int, share: string}>,
     * }
     */
    public function build(string $period, ?string $organisationId = null, ?Carbon $now = null): array
    {
        $now ??= now();

        return [
            'period' => $period,
            'summary' => [
                'daily' => $this->total('Today', $now->copy()->startOfDay(), $now->copy()->endOfDay(), $organisationId),
                'weekly' => $this->total('This week', $now->copy()->startOfWeek(), $now->copy()->endOfWeek(), $organisationId),
                'monthly' => $this->total('This month', $now->copy()->startOfMonth(), $now->copy()->endOfMonth(), $organisationId),
                'annual' => $this->total('This year', $now->copy()->startOfYear(), $now->copy()->endOfYear(), $organisationId),
            ],
            'series' => $this->series($period, $now, $organisationId),
            'institutions' => $this->institutions($period, $now),
        ];
    }

    /**
     * @return array{label: string, value: string, volume: int}
     */
    private function total(string $label, Carbon $from, Carbon $to, ?string $organisationId): array
    {
        $row = $this->posted($from, $to, $organisationId)
            ->selectRaw('COALESCE(SUM(grand_total), 0) as value, COUNT(*) as volume')->first();

        return ['label' => $label, 'value' => bcadd((string) $row->value, '0', 2), 'volume' => (int) $row->volume];
    }

    /**
     * @return list<array{key: string, label: string, value: string, volume: int}>
     */
    private function series(string $period, Carbon $now, ?string $organisationId): array
    {
        $buckets = [];
        $count = self::Buckets[$period];
        for ($i = $count - 1; $i >= 0; $i--) {
            $start = $this->bucketStart($period, $now)->sub($this->unit($period), $i);
            $buckets[$this->bucketKey($period, $start)] = ['key' => $this->bucketKey($period, $start), 'label' => $this->bucketLabel($period, $start), 'value' => '0', 'volume' => 0];
        }

        $from = $this->bucketStart($period, $now)->sub($this->unit($period), $count - 1);

        foreach ($this->posted($from, $now->copy()->endOfDay(), $organisationId)->select('posted_at', 'grand_total')->cursor() as $sale) {
            $key = $this->bucketKey($period, Carbon::parse($sale->posted_at));
            if (isset($buckets[$key])) {
                $buckets[$key]['value'] = bcadd($buckets[$key]['value'], (string) $sale->grand_total, 2);
                $buckets[$key]['volume']++;
            }
        }

        return array_values($buckets);
    }

    /**
     * @return list<array{id: string, name: string, value: string, volume: int, share: string}>
     */
    private function institutions(string $period, Carbon $now): array
    {
        $from = $this->bucketStart($period, $now);
        $sales = $this->posted($from, $now->copy()->endOfDay(), null)
            ->groupBy('organisation_id')
            ->selectRaw('organisation_id, SUM(grand_total) as value, COUNT(*) as volume')
            ->get()->keyBy('organisation_id');

        $grand = $sales->reduce(fn (string $c, $r) => bcadd($c, (string) $r->value, 2), '0');

        $rows = DB::table('organisations')->orderBy('name')->get(['id', 'name'])->map(function ($o) use ($sales, $grand) {
            $value = bcadd((string) ($sales[$o->id]->value ?? 0), '0', 2);

            return [
                'id' => $o->id,
                'name' => $o->name,
                'value' => $value,
                'volume' => (int) ($sales[$o->id]->volume ?? 0),
                'share' => bccomp($grand, '0', 2) > 0 ? bcmul(bcdiv($value, $grand, 4), '100', 1) : '0.0',
            ];
        })->all();

        usort($rows, fn ($a, $b) => bccomp($b['value'], $a['value'], 2));

        return $rows;
    }

    private function posted(Carbon $from, Carbon $to, ?string $organisationId): Builder
    {
        return DB::table('sales')
            ->where('status', 'POSTED')
            ->whereBetween('posted_at', [$from, $to])
            ->when($organisationId, fn ($q) => $q->where('organisation_id', $organisationId));
    }

    private function bucketStart(string $period, Carbon $now): Carbon
    {
        return match ($period) {
            'daily' => $now->copy()->startOfDay(),
            'weekly' => $now->copy()->startOfWeek(),
            'monthly' => $now->copy()->startOfMonth(),
            default => $now->copy()->startOfYear(),
        };
    }

    private function unit(string $period): string
    {
        return match ($period) {
            'daily' => 'day',
            'weekly' => 'week',
            'monthly' => 'month',
            default => 'year',
        };
    }

    private function bucketKey(string $period, Carbon $at): string
    {
        return $this->bucketStart($period, $at)->toDateString();
    }

    private function bucketLabel(string $period, Carbon $start): string
    {
        return match ($period) {
            'daily' => $start->format('D j M'),
            'weekly' => 'Wk of '.$start->format('j M'),
            'monthly' => $start->format('M Y'),
            default => $start->format('Y'),
        };
    }
}
