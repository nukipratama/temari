<?php

declare(strict_types=1);

use App\Enums\NotificationKind;
use App\Enums\PlanPhase;
use App\Models\InboxNotification;
use App\Models\NotificationPreference;
use App\Models\PlannedSession;
use App\Models\User;
use App\Notifications\Channels\IdempotentWebPushChannel;
use App\Notifications\Channels\InAppChannel;
use App\Notifications\PlanWeekNotification;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

const NEWS_WEEK = '2026-11-02';

beforeEach(fn () => Carbon::setTestNow('2026-11-02 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

function weekWithTrial(): User
{
    $user = User::factory()->create();
    $trial = new TimeTrial(5_000, 1_450);
    PlannedSession::factory()->for($user)->create(['date' => '2026-11-05', 'phase' => PlanPhase::Build, 'session_type' => $trial->sessionType(), ...$trial->prescription()->toArray()]);

    return $user;
}

it('routes to web push alongside the inbox for a subscribed athlete', function (): void {
    $user = User::factory()->create();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'p256dh-key', 'auth-token');

    expect(new PlanWeekNotification(NEWS_WEEK)->via($user))->toBe([InAppChannel::class, IdempotentWebPushChannel::class]);
});

it('sends nothing once the master switch is off, or to the demo athlete', function (): void {
    $muted = User::factory()->create();
    NotificationPreference::factory()->for($muted)->create(['notifications_enabled' => false]);

    expect(new PlanWeekNotification(NEWS_WEEK)->via($muted))->toBe([])
        ->and(new PlanWeekNotification(NEWS_WEEK)->via(User::factory()->demo()->create()))->toBe([]);
});

it('carries the same words to every channel, linked to the plan', function (): void {
    $user = weekWithTrial();
    $notification = new PlanWeekNotification(NEWS_WEEK);
    $title = 'Thursday is a 5K time trial';
    $body = "aim around 24:10. checks your fitness so your paces stay honest. it takes the place of this week's quality session.";

    $inbox = $notification->toInbox($user);
    $push = $notification->toWebPush($user, $notification)->toArray();

    expect($inbox->kind)->toBe(NotificationKind::PlanChange)
        ->and($inbox->title)->toBe($title)
        ->and($inbox->body)->toBe($body)
        ->and($inbox->dedupeKey)->toBe('plan_week:'.NEWS_WEEK)
        ->and($push['title'])->toBe($title)
        ->and($push['body'])->toBe($body)
        ->and(data_get($push, 'data.url'))->toBe(route('plan'))
        ->and($notification->toTelegram($user)->text)->toBe("{$title}\n\n{$body}\n\nOpen Temari: ".route('plan'));
});

it('sends while the week still has the news, and not once it passed or the trial is gone', function (string $now, bool $trialStands, bool $sends): void {
    $user = weekWithTrial();
    if (! $trialStands) {
        PlannedSession::query()->update(['skipped' => true]);
    }
    Carbon::setTestNow($now);

    expect(new PlanWeekNotification(NEWS_WEEK)->shouldSend($user, InAppChannel::class))->toBe($sends);
})->with([
    'released from quiet hours' => ['2026-11-02 04:00:00', true, true],
    'trial skipped since' => ['2026-11-02 08:00:00', false, false],
    'the week is over' => ['2026-11-09 04:00:00', true, false],
]);

it('says nothing about a later week\'s news in an old week\'s name', function (): void {
    $user = weekWithTrial();

    expect(new PlanWeekNotification('2026-10-26')->shouldSend($user, InAppChannel::class))->toBeFalse();
});

it('writes one inbox row however many times it is delivered', function (): void {
    $user = weekWithTrial();

    $user->notifyNow(new PlanWeekNotification(NEWS_WEEK));
    $user->notifyNow(new PlanWeekNotification(NEWS_WEEK));

    expect(InboxNotification::query()->where('user_id', $user->id)->where('dedupe_key', 'plan_week:'.NEWS_WEEK)->count())->toBe(1);
});
