<?php

declare(strict_types=1);

use App\Services\Run\Plan\TimeTrial;
use App\Enums\RaceOutcome;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\Season;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\Gamification\SeasonGamificationContext;
use App\Services\Run\Metrics\TrainingLoad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-10 08:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function ctxFor(User $user, Season $season, ?TrainingLoad $trainingLoad = null): SeasonGamificationContext
{
    return SeasonGamificationContext::forSeason($user, $season, Carbon::today(), $trainingLoad ?? app(TrainingLoad::class));
}

function seasonFor(User $user, int $daysAgoStart = 5): Season
{
    return Season::factory()->for($user)->create([
        'starts_at' => Carbon::today()->subDays($daysAgoStart)->toDateString(),
        'ends_at' => Carbon::today()->addWeeks(11)->toDateString(),
    ]);
}

it('counts a completed non-rest session as sessions completed', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $date = Carbon::today()->subDays(2);
    PlannedSession::factory()->for($user)->create(['date' => $date->toDateString(), 'session_type' => SessionType::Easy]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $date]);

    expect(ctxFor($user, $season)->sessionsCompleted)->toBe(1);
});

it('does not count a non-rest session with no logged activity', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    PlannedSession::factory()->for($user)->create(['date' => Carbon::today()->subDays(2)->toDateString(), 'session_type' => SessionType::Easy]);

    expect(ctxFor($user, $season)->sessionsCompleted)->toBe(0);
});

it('counts only tempo/interval sessions as quality completed', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $tempoDate = Carbon::today()->subDays(2);
    $easyDate = Carbon::today()->subDays(3);
    PlannedSession::factory()->for($user)->create(['date' => $tempoDate->toDateString(), 'session_type' => SessionType::Tempo]);
    PlannedSession::factory()->for($user)->create(['date' => $easyDate->toDateString(), 'session_type' => SessionType::Easy]);
    foreach ([$tempoDate, $easyDate] as $date) {
        ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $date]);
    }

    expect(ctxFor($user, $season)->qualityCompleted)->toBe(1)
        ->and(ctxFor($user, $season)->sessionsCompleted)->toBe(2);
});

it('does not count a run time trial as a quality session completed', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $trialDate = Carbon::today()->subDays(2);
    PlannedSession::factory()->for($user)->create([
        'date' => $trialDate->toDateString(),
        'session_type' => SessionType::Interval,
        'prescription_race_context' => new TimeTrial(5_000, null)->context(),
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $trialDate]);

    expect(ctxFor($user, $season)->qualityCompleted)->toBe(0)
        ->and(ctxFor($user, $season)->sessionsCompleted)->toBe(1);
});

it('reports the longest completed long-band run', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $shortLong = Carbon::today()->subDays(4);
    $bigLong = Carbon::today()->subDays(2);
    PlannedSession::factory()->for($user)->create(['date' => $shortLong->toDateString(), 'session_type' => SessionType::Long]);
    PlannedSession::factory()->for($user)->create(['date' => $bigLong->toDateString(), 'session_type' => SessionType::Long]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $shortLong, 'distance' => 10_000]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $bigLong, 'distance' => 18_000]);

    expect(ctxFor($user, $season)->longestLongRunKm)->toBe(18.0);
});

it('counts a rest day as honored only when no activity was logged', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $honoredDate = Carbon::today()->subDays(2);
    $brokenDate = Carbon::today()->subDays(3);
    PlannedSession::factory()->for($user)->rest()->create(['date' => $honoredDate->toDateString()]);
    PlannedSession::factory()->for($user)->rest()->create(['date' => $brokenDate->toDateString()]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $brokenDate]);

    expect(ctxFor($user, $season)->restHonored)->toBe(1);
});

it('does not count a rest day a make-up emptied as honored', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    PlannedSession::factory()->for($user)->rest()->create([
        'date' => Carbon::today()->subDays(2)->toDateString(),
        'made_up_on' => Carbon::today()->subDay()->toDateString(),
    ]);

    expect(ctxFor($user, $season)->restHonored)->toBe(0);
});

it('does not count a day with no planned session at all as honored', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    // No PlannedSession rows exist for any day in range at all.

    expect(ctxFor($user, $season)->restHonored)->toBe(0);
});

it('only scores past days, never today or the future', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    PlannedSession::factory()->for($user)->rest()->create(['date' => Carbon::today()->toDateString()]);
    PlannedSession::factory()->for($user)->rest()->create(['date' => Carbon::today()->addDay()->toDateString()]);

    expect(ctxFor($user, $season)->restHonored)->toBe(0);
});

it('flags the race goal met when a matching activity finishes within margin', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
    ]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => Carbon::today()->subDays(5)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create([
        'start_date_local' => $race->race_date->copy()->addHours(8),
        'distance' => 10_100,
        'elapsed_time' => 3_050, // within the 5% margin of 3000
    ]);

    expect(ctxFor($user, $season)->raceGoalMet)->toBeTrue();
});

it('does not flag the race goal met when the finish time misses the margin', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
    ]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => Carbon::today()->subDays(5)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create([
        'start_date_local' => $race->race_date->copy()->addHours(8),
        'distance' => 10_100,
        'elapsed_time' => 4_000, // well outside the margin
    ]);

    expect(ctxFor($user, $season)->raceGoalMet)->toBeFalse();
});

it('never flags the race goal met for a self-scaled season', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);

    expect(ctxFor($user, $season)->raceGoalMet)->toBeFalse();
});

it('computes CTL growth from the season start to today for a self-scaled season', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user, daysAgoStart: 30);
    // A steady TRIMP stream builds CTL over the 30 days before the season
    // start plus the 5 days inside it, so CTL at "today" exceeds CTL at
    // the season's start.
    foreach (range(0, 34) as $daysAgo) {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'trimp_edwards' => 80,
            'start_date_local' => Carbon::today()->subDays($daysAgo),
        ]);
    }

    expect(ctxFor($user, $season)->ctlGrowth)->toBeGreaterThan(0.0);
});

it('never computes CTL growth for a race-oriented season', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(9)->toDateString()]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => Carbon::today()->subDays(5)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);

    expect(ctxFor($user, $season)->ctlGrowth)->toBe(0.0);
});

it('reports the biggest week logged inside a race season as its peak weekly km', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create(['race_date' => Carbon::today()->addWeeks(11)->toDateString()]);
    $season = seasonFor($user);
    $season->update(['race_goal_id' => $race->id]);
    foreach (['2026-08-02' => 60.0, '2026-08-09' => 32.0, '2026-08-16' => 45.5] as $weekEnding => $km) {
        WeeklySnapshot::factory()->for($user)->create(['week_ending' => $weekEnding, 'distance_km' => $km]);
    }
    WeeklySnapshot::factory()->for(User::factory()->create())->create(['week_ending' => '2026-08-09', 'distance_km' => 90.0]);

    expect(ctxFor($user, $season)->peakWeeklyKm)->toBe(45.5);
});

it('does not count a session against a not-yet-analyzed activity', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $date = Carbon::today()->subDays(2);
    PlannedSession::factory()->for($user)->create(['date' => $date->toDateString(), 'session_type' => SessionType::Easy]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->stub()->create())->create(['start_date_local' => $date]);

    expect(ctxFor($user, $season)->sessionsCompleted)->toBe(0);
});

it('does not count a not-yet-analyzed activity toward the longest long-band run', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user);
    $date = Carbon::today()->subDays(2);
    PlannedSession::factory()->for($user)->create(['date' => $date->toDateString(), 'session_type' => SessionType::Long]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->stub()->create())->create(['start_date_local' => $date, 'distance' => 18_000]);

    expect(ctxFor($user, $season)->longestLongRunKm)->toBe(0.0);
});

it('scores a season mixing honored/broken rest, quality, long and missed days the same as the per-day reads did', function (): void {
    $user = User::factory()->create();
    $season = seasonFor($user, daysAgoStart: 9);

    $restHonoredDate = Carbon::today()->subDays(9);
    $restBrokenDate = Carbon::today()->subDays(8);
    $tempoDate = Carbon::today()->subDays(7);
    $longDate = Carbon::today()->subDays(6);
    $missedEasyDate = Carbon::today()->subDays(5);
    $easyDate = Carbon::today()->subDays(4);
    $intervalDate = Carbon::today()->subDays(3);
    $unanalyzedLongDate = Carbon::today()->subDays(1);

    PlannedSession::factory()->for($user)->rest()->create(['date' => $restHonoredDate->toDateString()]);
    PlannedSession::factory()->for($user)->rest()->create(['date' => $restBrokenDate->toDateString()]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $restBrokenDate]);

    PlannedSession::factory()->for($user)->create(['date' => $tempoDate->toDateString(), 'session_type' => SessionType::Tempo]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $tempoDate]);

    PlannedSession::factory()->for($user)->create(['date' => $longDate->toDateString(), 'session_type' => SessionType::Long]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $longDate->copy()->setTime(6, 0), 'distance' => 12_000]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $longDate->copy()->setTime(18, 0), 'distance' => 20_000]);

    PlannedSession::factory()->for($user)->create(['date' => $missedEasyDate->toDateString(), 'session_type' => SessionType::Easy]);

    PlannedSession::factory()->for($user)->create(['date' => $easyDate->toDateString(), 'session_type' => SessionType::Easy]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $easyDate]);

    PlannedSession::factory()->for($user)->create(['date' => $intervalDate->toDateString(), 'session_type' => SessionType::Interval]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create(['start_date_local' => $intervalDate]);

    PlannedSession::factory()->for($user)->create(['date' => $unanalyzedLongDate->toDateString(), 'session_type' => SessionType::Long]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->stub()->create())->create(['start_date_local' => $unanalyzedLongDate, 'distance' => 30_000]);

    $ctx = ctxFor($user, $season);

    expect($ctx->sessionsCompleted)->toBe(4)
        ->and($ctx->qualityCompleted)->toBe(2)
        ->and($ctx->longestLongRunKm)->toBe(20.0)
        ->and($ctx->restHonored)->toBe(1);
});

it('does not flag the race goal met from a not-yet-analyzed activity', function (): void {
    $user = User::factory()->create();
    $race = RaceGoal::factory()->for($user)->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
    ]);
    $season = Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => Carbon::today()->subDays(5)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);
    ActivityDetail::factory()->for(Activity::factory()->for($user)->stub()->create())->create([
        'start_date_local' => $race->race_date->copy()->addHours(8),
        'distance' => 10_100,
        'elapsed_time' => 3_050,
    ]);

    expect(ctxFor($user, $season)->raceGoalMet)->toBeFalse();
});

function seasonForRaceOutcome(User $user, ?RaceOutcome $outcome, ?int $finishTimeSec = null, bool $withRaceDayRun = true): Season
{
    $race = RaceGoal::factory()->for($user)->completed()->create([
        'race_date' => Carbon::today()->subDay()->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'outcome' => $outcome,
        'finish_time_sec' => $finishTimeSec,
    ]);
    if ($withRaceDayRun) {
        ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
            'start_date_local' => $race->race_date->copy()->addHours(8),
            'distance' => 10_100,
            'elapsed_time' => 3_050,
        ]);
    }

    return Season::factory()->for($user)->create([
        'race_goal_id' => $race->id,
        'starts_at' => Carbon::today()->subDays(5)->toDateString(),
        'ends_at' => $race->race_date->toDateString(),
    ]);
}

it('counts a confirmed finish within the margin as the race goal met', function (): void {
    $user = User::factory()->create();

    expect(ctxFor($user, seasonForRaceOutcome($user, RaceOutcome::Confirmed, 3_100, withRaceDayRun: false))->raceGoalMet)->toBeTrue();
});

it('does not count a confirmed finish outside the margin', function (): void {
    $user = User::factory()->create();

    expect(ctxFor($user, seasonForRaceOutcome($user, RaceOutcome::Confirmed, 3_400, withRaceDayRun: false))->raceGoalMet)->toBeFalse();
});

it('never reads an unconfirmed matching run as success once the race carries an outcome', function (RaceOutcome $outcome): void {
    $user = User::factory()->create();

    expect(ctxFor($user, seasonForRaceOutcome($user, $outcome))->raceGoalMet)->toBeFalse();
})->with([RaceOutcome::Pending, RaceOutcome::DidNotRun, RaceOutcome::Cancelled]);

it('keeps reading a legacy race without an outcome by its run, with no retroactive regrade', function (): void {
    $user = User::factory()->create();

    expect(ctxFor($user, seasonForRaceOutcome($user, null))->raceGoalMet)->toBeTrue();
});

it('counts the completed weeks run at 85% or more of their prescribed volume', function (): void {
    $user = User::factory()->create();
    $season = Season::factory()->for($user)->create(['starts_at' => '2026-07-20', 'ends_at' => '2026-10-11']);
    foreach (['2026-07-21', '2026-07-23', '2026-07-25', '2026-07-28', '2026-07-30', '2026-08-01'] as $date) {
        PlannedSession::factory()->for($user)->create(['date' => $date, 'prescribed_km' => 10.0]);
    }
    PlannedSession::factory()->for($user)->create(['date' => '2026-08-05']);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-07-26', 'distance_km' => 26.0]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-02', 'distance_km' => 24.0]);
    WeeklySnapshot::factory()->for($user)->create(['week_ending' => '2026-08-09', 'distance_km' => 40.0]);

    expect(ctxFor($user, $season)->consistentWeeks)->toBe(1);
});
