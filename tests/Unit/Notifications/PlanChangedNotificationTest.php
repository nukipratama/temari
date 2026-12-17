<?php

declare(strict_types=1);

use App\Enums\NotificationKind;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\InboxNotification;
use App\Models\NotificationPreference;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use App\Notifications\Channels\IdempotentWebPushChannel;
use App\Notifications\Channels\InAppChannel;
use App\Notifications\PlanChangedNotification;
use App\Services\Run\Plan\PlanChangeNotice;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const CHANGED_DAY = '2026-11-05';

const CHANGED_WAS = ['session_type' => 'tempo', 'hard_minutes' => 20, 'pace_band' => 'threshold'];

beforeEach(fn () => Carbon::setTestNow('2026-11-03 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $attributes */
function changedSession(User $user, array $attributes): PlannedSession
{
    if (! PlanAdaptation::query()->where('user_id', $user->id)->exists()) {
        PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-11-02']);
    }

    return PlannedSession::factory()->for($user)->create([
        'date' => CHANGED_DAY,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        ...$attributes,
    ]);
}

it('routes to web push alongside the inbox for a subscribed athlete', function (): void {
    $user = User::factory()->create();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'p256dh-key', 'auth-token');

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->via($user))
        ->toBe([InAppChannel::class, IdempotentWebPushChannel::class]);
});

it('sends nothing once the master switch is off, or to the demo athlete', function (): void {
    $muted = User::factory()->create();
    NotificationPreference::factory()->for($muted)->create(['notifications_enabled' => false]);

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->via($muted))->toBe([])
        ->and(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->via(User::factory()->demo()->create()))->toBe([]);
});

it('says what changed, and why in the app\'s own line', function (array $now, string $title, string $body): void {
    $user = User::factory()->create();
    changedSession($user, $now);

    $message = new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->toInbox($user);

    expect($message->kind)->toBe(NotificationKind::PlanChange)
        ->and($message->title)->toBe($title)
        ->and($message->body)->toBe($body)
        ->and($message->payload['url'])->toBe(route('plan'))
        ->and($message->dedupeKey)->toBe('plan_change:'.CHANGED_DAY);
})->with([
    'budget trim with a bring-back cost' => [
        ['prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'prescription_reason' => PrescriptionReason::BudgetSpent, 'prescription_budget' => ['cap_minutes' => 60, 'left_minutes' => 4, 'needed_minutes' => 25]],
        "Thursday's tempo is now an easy run",
        "56 of this week's 60 hard min are spent or booked, so this one stays easy. bring it back from the plan for 21 hard min over this week's cap.",
    ],
    'fewer hard minutes' => [
        ['prescribed_hard_minutes' => 12, 'prescription_reason' => PrescriptionReason::DayDistance],
        "Thursday's tempo is now 12 hard minutes",
        'a shorter set. your recent runs are too short for the full one.',
    ],
    'a new session type' => [
        ['session_type' => SessionType::Interval, 'prescribed_pace_band' => PaceBand::Interval],
        "Thursday's tempo is now an interval session",
        'open the plan to see the week as it stands.',
    ],
    'a time trial in its place' => [
        ['session_type' => SessionType::Interval, ...new TimeTrial(5_000, 1_450)->prescription(SessionType::Easy)->toArray()],
        "Thursday's tempo is now a 5K time trial",
        'aim around 24:10. checks your fitness so your paces stay honest. it takes the place of an easy run.',
    ],
    'a time trial of the same type' => [
        new TimeTrial(10_000, 3_000)->prescription()->toArray(),
        'Thursday is a 10K time trial',
        "aim around 50:00. checks your fitness so your paces stay honest. it takes the place of this week's quality session.",
    ],
    'a new pace band' => [
        ['prescribed_pace_band' => PaceBand::Marathon],
        "Thursday's tempo is now at marathon pace",
        'open the plan to see the week as it stands.',
    ],
]);

it('says a long run lost its fast finish', function (): void {
    $user = User::factory()->create();
    changedSession($user, ['session_type' => SessionType::Long, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'prescription_reason' => PrescriptionReason::NoFastFinishBudget]);

    $message = new PlanChangedNotification(CHANGED_DAY, ['session_type' => 'long', 'hard_minutes' => 15, 'pace_band' => 'marathon'])->toInbox($user);

    expect($message->title)->toBe("Thursday's long run no longer has a fast finish")
        ->and($message->body)->toBe("no fast finish. this week's hard minutes are already spent.");
});

it('keeps calling a long run a long run when it loses its hard minutes for another reason', function (): void {
    $user = User::factory()->create();
    changedSession($user, ['session_type' => SessionType::Long, 'prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'prescription_reason' => PrescriptionReason::HardDaysFull]);

    $message = new PlanChangedNotification(CHANGED_DAY, ['session_type' => 'long', 'hard_minutes' => 30, 'pace_band' => 'marathon'])->toInbox($user);

    expect($message->title)->toBe("Thursday's long run is now at easy pace")
        ->and($message->body)->toBe('this week already has two hard days, so this one is easy.');
});

it('skips a change that reverted before sending, and frees the session for a later change', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-11-02']);
    $session = changedSession($user, []);
    $notice = app(PlanChangeNotice::class);

    $baseline = $notice->baseline($user, Carbon::today());
    $session->update(['prescribed_hard_minutes' => 0]);
    $notice->announce($user, $baseline, Carbon::today());
    $session->update(['prescribed_hard_minutes' => 20]);

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->shouldSend($user, InAppChannel::class))->toBeFalse();

    $baseline = $notice->baseline($user, Carbon::today());
    $session->update(['prescribed_hard_minutes' => 10]);
    $notice->announce($user, $baseline, Carbon::today());

    Notification::assertSentToTimes($user, PlanChangedNotification::class, 2);
});

it('names the rule that keeps a dropped session from coming back, and says nothing for a skipped day', function (array $week, array $day, ?string $raceDate, string $line): void {
    $user = User::factory()->create();
    if ($raceDate !== null) {
        RaceGoal::factory()->for($user)->create(['race_date' => $raceDate, 'distance_m' => 21097]);
    }
    PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-11-02', ...$week]);
    changedSession($user, ['prescribed_hard_minutes' => 0, 'prescribed_pace_band' => null, 'prescription_reason' => PrescriptionReason::BudgetSpent, 'prescription_budget' => ['cap_minutes' => 60, 'left_minutes' => 4, 'needed_minutes' => 25], ...$day]);

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->toInbox($user)->body)->toBe(trim("56 of this week's 60 hard min are spent or booked, so this one stays easy. {$line}"));
})->with([
    'override already taken this week' => [['override_kind' => 'weekly_drop', 'override_date' => '2026-11-04'], [], null, "you can't bring it back: you get one bring-back a week. this week's is used."],
    'day skipped' => [[], ['skipped' => true], null, ''],
    'race inside the pre-race window' => [[], [], '2026-11-15', "you can't bring it back: it's 1 week before race week, and the weeks closest to a race stay as the plan set them."],
]);

it('says nothing about a day that has passed by the time it is released', function (): void {
    $user = User::factory()->create();
    changedSession($user, ['prescribed_hard_minutes' => 0]);
    Carbon::setTestNow(Carbon::parse(CHANGED_DAY)->addDay()->setTime(4, 0));

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->shouldSend($user, InAppChannel::class))->toBeFalse();
});

it('skips a session the athlete has since run or pinned', function (array $attributes): void {
    $user = User::factory()->create();
    changedSession($user, ['prescribed_hard_minutes' => 0, ...$attributes]);

    expect(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS)->shouldSend($user, InAppChannel::class))->toBeFalse();
})->with([
    'pinned' => [['pinned' => true]],
    'run' => [['status' => 'done']],
]);

it('writes one inbox row however many times it is delivered', function (): void {
    $user = User::factory()->create();
    changedSession($user, ['prescribed_hard_minutes' => 0]);

    $user->notifyNow(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS));
    $user->notifyNow(new PlanChangedNotification(CHANGED_DAY, CHANGED_WAS));

    expect(InboxNotification::query()->where('user_id', $user->id)->where('dedupe_key', 'plan_change:'.CHANGED_DAY)->count())->toBe(1);
});
