<?php

declare(strict_types=1);

use App\Enums\ExperienceLevel;
use App\Enums\PerformanceEvidenceKind;
use App\Enums\SessionType;
use App\Enums\TimeTrialOutcome;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PerformanceEvidence;
use App\Models\PlannedSession;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanInputsGatherer;
use App\Services\Run\Plan\TimeTrial;
use App\Services\Run\Plan\TimeTrialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-21 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function twoRunAthleteWithNoEvidence(): User
{
    $user = User::factory()->create();
    foreach (range(0, 7) as $i) {
        WeeklySnapshot::factory()->for($user)->create([
            'week_ending' => Carbon::parse('2026-09-20')->subWeeks($i)->toDateString(),
            'distance_km' => 7.0,
            'runs' => 2,
            'form_status' => 'optimal',
        ]);
    }
    TrainingPreference::query()->create([
        'user_id' => $user->id,
        'experience_level' => ExperienceLevel::Returning,
        'sessions_per_week' => 2,
        'run_days' => [1, 5],
        'long_run_day' => 5,
    ]);

    return $user;
}

it('regenerates a two-run athlete with no evidence with a 5K trial with no aim on the easy run of the season\'s second or third week', function (): void {
    $user = twoRunAthleteWithNoEvidence();

    app(Periodizer::class)->regenerate($user, Carbon::today());

    $sessions = PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get();
    $trial = nonNull($sessions->first(fn (PlannedSession $session): bool => TimeTrial::of($session) instanceof TimeTrial));
    $trialWeek = $sessions->filter(fn (PlannedSession $session): bool => $session->date->isSameWeek($trial->date));

    expect(PerformanceEvidence::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and($trial->date->toDateString())->toBeIn(['2026-09-29', '2026-10-06'])
        ->and(TimeTrial::of($trial)?->aimTimeSec)->toBeNull()
        ->and(TimeTrial::of($trial)?->distanceM)->toBe(5_000)
        ->and($trial->prescribed_pace_sec_per_km)->toBeNull()
        ->and($trialWeek->pluck('session_type')->reject(SessionType::Rest)->values()->all())->toBe([SessionType::Interval, SessionType::Long]);
});

it('gives the athlete a supported time to aim at once the baseline trial is confirmed', function (): void {
    $user = twoRunAthleteWithNoEvidence();
    app(Periodizer::class)->regenerate($user, Carbon::today());
    $trial = nonNull(PlannedSession::query()->where('user_id', $user->id)->orderBy('date')->get()
        ->first(fn (PlannedSession $session): bool => TimeTrial::of($session) instanceof TimeTrial));
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'start_date_local' => $trial->date->copy()->setTime(6, 30),
        'distance' => 5_020,
        'elapsed_time' => 1_740,
        'moving_time' => 1_740,
        'average_heartrate' => 172.0,
        'has_heartrate' => true,
    ]);
    Carbon::setTestNow($trial->date->copy()->addDay()->setTime(9, 5));

    expect(app(PlanInputsGatherer::class)->forUser($user, Carbon::today())->timeTrialAimSec)->toBeNull()
        ->and(app(TimeTrialService::class)->settle($trial->refresh()))->toBe(TimeTrialOutcome::Confirmed)
        ->and(PerformanceEvidence::query()->where('user_id', $user->id)->sole()->kind)->toBe(PerformanceEvidenceKind::Test)
        ->and(app(PlanInputsGatherer::class)->forUser($user, Carbon::today())->timeTrialAimSec)->toBeInt()
        ->and(app(PlanInputsGatherer::class)->forUser($user, Carbon::today())->timeTrials[0]['baseline'] ?? null)->toBeTrue();
});
