<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function pacedTrialAthlete(): User
{
    $user = User::factory()->create();
    foreach (range(0, 11) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::parse('2026-09-20')->subWeeks($i)->toDateString(),
            'distance_km' => 45.0,
            'runs' => 5,
            'form_status' => 'optimal',
        ]);
    }
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 16_000,
        'moving_time' => 5_120,
        'elapsed_time' => 5_120,
        'start_date_local' => Carbon::parse('2026-09-19 07:00:00'),
    ]);
    TrainingPreference::query()->create([
        'user_id' => $user->id,
        'experience_level' => ExperienceLevel::Experienced,
        'sessions_per_week' => 5,
        'run_days' => [0, 1, 3, 5, 6],
        'long_run_day' => 6,
    ]);
    RaceGoal::factory()->for($user)->create(['race_date' => '2026-12-13', 'distance_m' => 10_000, 'goal_time_sec' => 3_000]);
    seedConfirmedEffort($user, 5_000, 1_200, Carbon::today()->subWeeks(3));
    seedConfirmedEffort($user, 15_000, (int) round(1_200 * 3 ** 1.13), Carbon::today()->subWeeks(2));

    return $user;
}

/** @return Collection<int, PlannedSession> */
function pacedTrials(User $user): Collection
{
    return PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get()
        ->filter(fn (PlannedSession $session): bool => TimeTrial::isTrial($session->prescription_race_context))
        ->values();
}

it('carries each trial\'s pacing onto the trial that replaces it on regeneration', function (): void {
    $user = pacedTrialAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $trials = pacedTrials($user);
    expect($trials)->not->toBeEmpty();
    nonNull($trials->first())->update(['pacing_position' => 4]);

    app(Periodizer::class)->regenerate($user, Carbon::today());

    $regenerated = pacedTrials($user);
    expect(nonNull($regenerated->first())->id)->not->toBe(nonNull($trials->first())->id)
        ->and($regenerated->pluck('pacing_position')->all())->toBe([4, ...array_fill(0, $regenerated->count() - 1, null)])
        ->and(PlannedSession::query()->where('user_id', $user->id)->whereNotNull('pacing_position')->count())->toBe(1);
});

it('keeps a trial\'s pacing on its own date when an earlier trial drops out', function (): void {
    $user = pacedTrialAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $trial = nonNull(pacedTrials($user)->first());
    $trial->update(['pacing_position' => 4]);
    nonNull(PlannedSession::query()->where('user_id', $user->id)->where('date', '<', $trial->date)->where('date', '>=', Carbon::today())->orderBy('date')->first())
        ->update(['prescription_race_context' => $trial->prescription_race_context]);

    app(Periodizer::class)->regenerate($user, Carbon::today());

    $regenerated = pacedTrials($user);
    expect(nonNull($regenerated->first())->date->toDateString())->toBe($trial->date->toDateString())
        ->and($regenerated->pluck('pacing_position')->all())->toBe([4, ...array_fill(0, $regenerated->count() - 1, null)]);
});

it('hands a moved trial\'s pacing to the next trial in date order', function (): void {
    $user = pacedTrialAthlete();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $trial = nonNull(pacedTrials($user)->first());
    nonNull(PlannedSession::query()->where('user_id', $user->id)->where('date', '>', $trial->date)->orderBy('date')->first())
        ->update(['prescription_race_context' => $trial->prescription_race_context, 'pacing_position' => 4]);
    $trial->update(['prescription_race_context' => null]);

    app(Periodizer::class)->regenerate($user, Carbon::today());

    $regenerated = pacedTrials($user);
    expect(nonNull($regenerated->first())->date->toDateString())->toBe($trial->date->toDateString())
        ->and($regenerated->pluck('pacing_position')->all())->toBe([4, ...array_fill(0, $regenerated->count() - 1, null)]);
});
