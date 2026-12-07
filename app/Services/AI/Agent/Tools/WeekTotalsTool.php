<?php

declare(strict_types=1);

namespace App\Services\AI\Agent\Tools;

use App\Models\ActivityDetail;
use App\Models\WeeklySnapshot;
use App\Services\Run\Metrics\DecouplingBands;
use App\Services\Run\Metrics\PaceCalculator;
use App\Services\Run\Metrics\PaceFormatter;
use App\Support\Numeric;

/**
 * The week a recap is about, and the calendar week before it to measure
 * against. The comparison week is looked up only if the model asks for it.
 */
final class WeekTotalsTool extends NoArgumentTool
{
    public function __construct(private readonly WeeklySnapshot $snapshot)
    {
    }

    public function name(): string
    {
        return 'get_week_totals';
    }

    public function description(): string
    {
        return "The week you're telling: number of runs, distance, average pace, TRIMP, "
            .'ctl_42d (long-term load)/atl_7d (short-term load)/load_balance (fresh/steady/heavy, '
            .'running load only), monotony, strain, avg_decoupling, plus the previous '
            ."week's numbers to compare against. pace_formatted and prev_pace_formatted (mm:ss/km) "
            .'are the only forms to quote -- matches what the app shows; the _sec_per_km twins are '
            .'raw seconds, for judging size, never for quoting. The pace leaves out a run under a '
            .'kilometre or five minutes, and is null for a week whose every run was that short; the '
            .'runs and distance keep it. avg_decoupling carries its own '
            .'relation (the version 2 steady-segment average, up/down/flat) -- '
            .'there is no sign to read, that call is already made. If prev_* is null, '
            ."the previous week has no runs, so there's no comparison. weekly_trimp, monotony "
            .'and strain are null when no run that week carried heart rate: the load is unknown, '
            .'which is not the same as zero.';
    }

    /** @return array<string, mixed> */
    public function handle(array $arguments): array
    {
        $previous = WeeklySnapshot::query()
            ->where('user_id', $this->snapshot->user_id)
            ->where('week_ending', $this->snapshot->week_ending->copy()->subWeek()->toDateString())
            ->where('runs', '>', 0)
            ->first();

        $pace = $this->paceFor($this->snapshot);
        $prevPace = $previous === null ? null : $this->paceFor($previous);

        return [
            'week_ending' => $this->snapshot->week_ending->toDateString(),
            'runs' => $this->snapshot->runs,
            'distance_km' => $this->snapshot->distance_km,
            'pace_sec_per_km' => $pace,
            'pace_formatted' => $pace === null ? null : PaceFormatter::format($pace),
            'weekly_trimp' => $this->snapshot->weekly_trimp,
            'ctl_42d' => $this->snapshot->ctl_42d,
            'atl_7d' => $this->snapshot->atl_7d,
            'load_balance' => $this->snapshot->form_status?->loadBalance()->value,
            'monotony' => $this->snapshot->monotony,
            'strain' => $this->snapshot->strain,
            'avg_decoupling' => $this->snapshot->avg_decoupling_v2 === null ? null : [
                'pct' => abs($this->snapshot->avg_decoupling_v2),
                'relation' => DecouplingBands::relationFor($this->snapshot->avg_decoupling_v2),
            ],
            'prev_runs' => $previous?->runs,
            'prev_distance_km' => $previous?->distance_km,
            'prev_pace_sec_per_km' => $prevPace,
            'prev_pace_formatted' => $prevPace === null ? null : PaceFormatter::format($prevPace),
        ];
    }

    private function paceFor(WeeklySnapshot $snapshot): ?float
    {
        [$from, $to] = WeekRunsTool::bounds($snapshot);
        $shortRuns = PeriodRunsTool::detailsBetween($this->snapshot->user, $from, $to)
            ->get(['activity_details.distance', 'activity_details.moving_time', 'activity_details.elapsed_time'])
            ->filter(fn (ActivityDetail $detail): bool => $detail->isTooShortToNarrate());

        return PaceCalculator::secPerKm(
            $snapshot->distance_km === null ? null : $snapshot->distance_km * 1000 - Numeric::float($shortRuns->sum('distance')),
            $snapshot->elapsed_time_sec === null ? null : $snapshot->elapsed_time_sec - Numeric::float($shortRuns->sum('elapsed_time')),
        );
    }
}
