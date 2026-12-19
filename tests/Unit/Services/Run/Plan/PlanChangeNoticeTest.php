<?php

declare(strict_types=1);

use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\InboxNotification;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\Season;
use App\Models\User;
use App\Notifications\PlanChangedNotification;
use App\Notifications\PlanWeekNotification;
use App\Services\Run\Plan\PlanChangeNotice;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const NOTICE_TODAY = '2026-11-03';

beforeEach(function (): void {
    Carbon::setTestNow(NOTICE_TODAY.' 08:00:00');
    Notification::fake();
});
afterEach(fn () => Carbon::setTestNow());

function noticeWeek(User $user): void
{
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-11-02']);
}

function noticeTempo(User $user, string $date = '2026-11-05'): PlannedSession
{
    return PlannedSession::factory()->for($user)->create([
        'date' => $date,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
    ]);
}

function noticeRebuild(User $user, Closure $change): void
{
    $notice = app(PlanChangeNotice::class);
    $baseline = $notice->baseline($user, Carbon::today());
    $change();
    $notice->announce($user, $baseline, Carbon::today());
}

it('announces a session whose hard minutes a rebuild changed, after a settling delay', function (): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user);

    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null]));

    Notification::assertSentTo($user, PlanChangedNotification::class, static fn (PlanChangedNotification $n): bool => $n->date === '2026-11-05'
        && $n->was === ['session_type' => 'tempo', 'hard_minutes' => 20, 'pace_band' => 'threshold']
        && $n->delay instanceof DateTimeInterface && Carbon::instance($n->delay)->eq(now()->addMinutes(PlanChangeNotice::SETTLE_MINUTES)));
});

it('announces each session once, however often it changes again', function (): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user);

    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 15]));
    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 0]));

    Notification::assertSentToTimes($user, PlanChangedNotification::class, 1);
});

it('says nothing for a rebuild that leaves every decision as it was', function (): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user);

    noticeRebuild($user, fn () => $tempo->update([
        'prescribed_pace_sec_per_km' => 270,
        'clamped_km' => 6.0,
        'readiness_assessment' => ['ceiling' => 'easy_only', 'reasons' => ['hours_since_hard' => 20]],
    ]));

    Notification::assertNothingSent();
});

it('never announces to the demo athlete', function (): void {
    $user = User::factory()->demo()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user);

    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 0]));

    Notification::assertNothingSent();
});

it('treats the week\'s first build as writing the week, not changing it', function (): void {
    $user = User::factory()->create();
    $tempo = noticeTempo($user);

    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 0]));

    Notification::assertNothingSent();
});

it('leaves days already past and next week\'s projection unannounced', function (string $date): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user, $date);

    noticeRebuild($user, fn () => $tempo->update(['prescribed_hard_minutes' => 0]));

    Notification::assertNothingSent();
})->with(['yesterday' => '2026-11-02', 'next week' => '2026-11-10']);

it('announces a session whose type a rebuild replaced', function (): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user);
    $date = $tempo->date->toDateString();

    noticeRebuild($user, function () use ($tempo, $user, $date): void {
        $tempo->delete();
        PlannedSession::factory()->for($user)->create(['date' => $date, 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy]);
    });

    Notification::assertSentToTimes($user, PlanChangedNotification::class, 1);
});

function steppedSeason(User $user, float $fromKm, float $toKm): Season
{
    return Season::query()->updateOrCreate(['user_id' => $user->id], [
        'starts_at' => '2026-10-05',
        'ends_at' => '2026-12-27',
        'anchor_weekly_volume_km' => $toKm,
        'anchor_moved_from_km' => $fromKm,
        'anchor_moved_on' => '2026-11-02',
    ]);
}

function athleteOnAStepUp(): User
{
    $user = User::factory()->create();
    noticeLongRun($user);
    foreach (range(0, 6) as $i) {
        PlannedSession::factory()->for($user)->create([
            'date' => Carbon::parse('2026-11-02')->addDays($i)->toDateString(),
            'phase' => PlanPhase::Build,
            'volume_multiplier' => 1.0,
            'session_type' => $i === 6 ? SessionType::Long : ($i % 2 === 0 ? SessionType::Easy : SessionType::Rest),
        ]);
    }
    steppedSeason($user, 30.0, 40.0);

    return $user;
}

function noticeLongRun(User $user): void
{
    ActivityDetail::factory()->for(Activity::factory()->for($user)->analyzed()->create())->create([
        'distance' => 20_000,
        'moving_time' => 8_000,
        'elapsed_time' => 8_000,
        'start_date_local' => Carbon::parse('2026-10-31 07:00:00'),
    ]);
}

function announceWeek(User $user, bool $weekJustWritten = true): void
{
    app()->forgetScopedInstances();
    app(PlanChangeNotice::class)->announceWeek($user, Carbon::today(), $weekJustWritten);
}

it('announces a step in the week\'s volume after the settling delay', function (): void {
    $user = athleteOnAStepUp();

    announceWeek($user);

    Notification::assertSentTo($user, PlanWeekNotification::class, static fn (PlanWeekNotification $n): bool => $n->weekStart === '2026-11-02'
        && $n->delay instanceof DateTimeInterface && Carbon::instance($n->delay)->eq(now()->addMinutes(PlanChangeNotice::SETTLE_MINUTES)));
});

it('sends nothing for a second volume step in the same week', function (): void {
    $user = athleteOnAStepUp();

    announceWeek($user);
    steppedSeason($user, 30.0, 24.0);
    announceWeek($user);

    Notification::assertSentToTimes($user, PlanWeekNotification::class, 1);
});

it('stays at one message a week once the claim is lost but the inbox holds it', function (): void {
    $user = athleteOnAStepUp();
    InboxNotification::factory()->for($user)->create(['dedupe_key' => 'plan_week:2026-11-02']);

    announceWeek($user);

    Notification::assertNothingSent();
});

it('never announces the week to the demo athlete', function (): void {
    $user = athleteOnAStepUp();
    $user->update(['is_demo' => true]);

    announceWeek($user);

    Notification::assertNothingSent();
});

it('leaves a trial a midweek rebuild added to the changed session\'s own message', function (bool $weekJustWritten, int $sent): void {
    $user = User::factory()->create();
    $trial = new TimeTrial(5_000, 1_450);
    PlannedSession::factory()->for($user)->create(['date' => '2026-11-05', 'phase' => PlanPhase::Build, 'session_type' => $trial->sessionType(), ...$trial->prescription()->toArray()]);

    announceWeek($user, $weekJustWritten);

    Notification::assertSentToTimes($user, PlanWeekNotification::class, $sent);
})->with(['the week was just written' => [true, 1], 'the week already stood' => [false, 0]]);

function noticeTrial(User $user, TimeTrial $trial = new TimeTrial(5_000, 1_450), bool $pinned = false): PlannedSession
{
    return PlannedSession::query()->updateOrCreate(
        ['user_id' => $user->id, 'date' => '2026-11-05'],
        ['phase' => PlanPhase::Build, 'session_type' => $trial->sessionType(), 'pinned' => $pinned, ...$trial->prescription()->toArray()],
    );
}

it('does not tell a trial again when only its aim moved with fitness', function (): void {
    $user = User::factory()->create();
    noticeWeek($user);
    noticeTrial($user);

    noticeRebuild($user, fn () => noticeTrial($user, new TimeTrial(5_000, 1_370)));

    Notification::assertNothingSent();
});

it('announces a trial that takes a session\'s place, or loses its own', function (bool $trialFirst): void {
    $user = User::factory()->create();
    noticeWeek($user);
    $tempo = noticeTempo($user)->refresh();
    $workout = $tempo->only(PlannedSession::WORKOUT_TRANSFER_FIELDS);
    if ($trialFirst) {
        noticeTrial($user, new TimeTrial(10_000, 1_200));
    }

    noticeRebuild($user, fn () => $trialFirst ? $tempo->refresh()->update($workout) : noticeTrial($user, new TimeTrial(10_000, 1_200)));

    Notification::assertSentToTimes($user, PlanChangedNotification::class, 1);
})->with(['takes' => [false], 'loses' => [true]]);

it('tells a step in a standing week without the trial the changed session tells', function (): void {
    $user = athleteOnAStepUp();
    noticeTrial($user);

    announceWeek($user, weekJustWritten: false);

    Notification::assertSentTo($user, PlanWeekNotification::class, static fn (PlanWeekNotification $n): bool => $n->toInbox($user)->body === 'your recent weeks hold it. keep the easy runs easy.');
});
