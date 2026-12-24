<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Run\Plan\ResolveActiveRaceAction;
use App\Enums\PrCategory;
use App\Models\ActivityDetail;
use App\Models\PersonalRecordStep;
use App\Models\RaceGoal;
use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class RecordsController extends Controller
{
    private const int FORM_WEEKS = 26;

    private const float RACE_DISTANCE_TOLERANCE = 0.05;

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $best = PersonalRecordStep::query()
            ->fromSub(
                PersonalRecordStep::query()
                    ->where('user_id', $user->id)
                    ->selectRaw('*, ROW_NUMBER() OVER (PARTITION BY category ORDER BY set_at DESC, id DESC) AS newest'),
                'personal_record_steps',
            )
            ->where('newest', 1)
            ->get()
            ->keyBy(fn (PersonalRecordStep $step): string => $step->category->value);

        $row = fn (PrCategory $category): array => [
            'category' => $category->value,
            'value_sec' => $best->get($category->value)?->value_sec,
            'set_at' => $best->get($category->value)?->set_at->toDateString(),
            'activity_id' => $best->get($category->value)?->activity_id,
        ];

        return Inertia::render('Records/Index', [
            'groups' => [
                ['key' => 'distances', 'records' => array_map($row, PrCategory::distances())],
                ['key' => 'pace', 'records' => array_map($row, PrCategory::efforts())],
            ],
        ]);
    }

    public function show(Request $request, PrCategory $category, ResolveActiveRaceAction $activeRace): Response
    {
        /** @var User $user */
        $user = $request->user();

        $steps = [];
        $previous = null;
        foreach (PersonalRecordStep::query()->where('user_id', $user->id)->where('category', $category)->orderBy('set_at')->orderBy('id')->get() as $step) {
            $steps[] = [
                'value_sec' => $step->value_sec,
                'set_at' => $step->set_at->toDateString(),
                'activity_id' => $step->activity_id,
                'gain_sec' => $previous === null ? null : $previous - $step->value_sec,
            ];
            $previous = $step->value_sec;
        }

        return Inertia::render('Records/Show', [
            'category' => $category->value,
            'steps' => $steps,
            'goal_sec' => $this->raceGoalSec($activeRace($user->id), $category),
            'form' => $steps === [] ? [] : Inertia::defer(fn (): array => $this->weeklyBests($user, $category)),
        ]);
    }

    /**
     * The best the athlete ran each week of the recent window, measured the way
     * the record itself is, so a week's dot never sits below the record it trails.
     *
     * @return list<array{week: string, date: string, value_sec: float, activity_id: int}>
     */
    private function weeklyBests(User $user, PrCategory $category): array
    {
        $since = Carbon::now()->subWeeks(self::FORM_WEEKS)->startOfWeek(Carbon::MONDAY);
        $best = [];

        $details = ActivityDetail::query()
            ->whereHas('activity', fn ($q) => $q->where('user_id', $user->id))
            ->where('start_date_local', '>=', $since)
            ->orderBy('start_date_local')
            ->lazy();

        foreach ($details as $detail) {
            $value = PersonalRecords::categoryValues($detail)[$category->value] ?? null;
            if ($value === null || $detail->start_date_local === null) {
                continue;
            }
            $week = $detail->start_date_local->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            if (! isset($best[$week]) || $value < $best[$week]['value_sec']) {
                $best[$week] = ['week' => $week, 'date' => $detail->start_date_local->toDateString(), 'value_sec' => $value, 'activity_id' => $detail->activity_id];
            }
        }

        return array_values($best);
    }

    /**
     * The active race's goal time, on the one distance that race is run at.
     */
    private function raceGoalSec(?RaceGoal $race, PrCategory $category): ?int
    {
        $target = $category->distanceMeters();
        if (! $race instanceof RaceGoal || $target === null) {
            return null;
        }

        return abs($race->distance_m - $target) <= $target * self::RACE_DISTANCE_TOLERANCE
            ? $race->goal_time_sec
            : null;
    }
}
