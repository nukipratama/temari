<?php

declare(strict_types=1);

use App\Enums\NotificationDeliveryStatus;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Notifications\Channels\IdempotentWebPushChannel;
use App\Notifications\Channels\InAppChannel;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Messages\PushBody;
use App\Notifications\MorningBriefingNotification;
use App\Notifications\RaceTomorrowNotification;
use App\Notifications\StreakReminderNotification;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\Notifications\NotificationDeliveryClaim;
use App\Services\Weather\TodayRunForecast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['services.telegram.bot_token' => 'test-bot-token']);
});

function briefingFor(User $user): Analysis
{
    return Analysis::factory()->create([
        'subject_type' => AnalysisType::BRIEFING_SUBJECT_TYPE,
        'subject_id' => $user->id,
        'analysis_type' => AnalysisType::BriefingMascotVoice,
        'discriminator' => '2026-05-24',
        'status' => AnalysisStatus::Done,
        'content' => '  easy 5k, nothing clever.  ',
    ]);
}

function subscribedUser(): User
{
    $user = User::factory()->create();
    $user->updatePushSubscription('https://fcm.googleapis.com/fcm/send/abc', 'p256dh-key', 'auth-token');

    return $user;
}

it('routes to web push alone when Telegram is not connected', function (): void {
    $user = subscribedUser();

    expect(new MorningBriefingNotification(briefingFor($user))->via($user))
        ->toBe([IdempotentWebPushChannel::class]);
});

// Deliberately not the inbox: the briefing is already on the dashboard, so a
// second record of it there would be noise. Telegram is an interruption timed
// to the moment, which is exactly what this notification is for.
it('reaches Telegram as well as push, never the inbox', function (): void {
    $user = subscribedUser();
    TelegramConnection::factory()->for($user)->create();

    expect(new MorningBriefingNotification(briefingFor($user))->via($user->refresh()))
        ->toBe([TelegramChannel::class, IdempotentWebPushChannel::class]);
});

it('reaches a Telegram-only athlete', function (): void {
    $user = User::factory()->create();
    TelegramConnection::factory()->for($user)->create();

    expect(new MorningBriefingNotification(briefingFor($user))->via($user->refresh()))
        ->toBe([TelegramChannel::class]);
});

it('sends nothing to an athlete with no channel wired', function (): void {
    $user = User::factory()->create();

    expect(new MorningBriefingNotification(briefingFor($user))->via($user))->toBe([]);
});

it('sends nothing once the master switch is off', function (): void {
    $user = subscribedUser();
    NotificationPreference::factory()->for($user)->create(['notifications_enabled' => false]);

    expect(new MorningBriefingNotification(briefingFor($user))->via($user))->toBe([]);
});

it('sends nothing once the briefing push alone is off', function (): void {
    $user = subscribedUser();
    NotificationPreference::factory()->for($user)->create(['briefing_push_enabled' => false]);

    expect(new MorningBriefingNotification(briefingFor($user))->via($user))->toBe([]);
});

it('goes stale two hours past the athlete\'s own send time', function (): void {
    $user = subscribedUser();
    NotificationPreference::factory()->for($user)->create(['briefing_push_minute' => 4 * 60 + 40]);

    expect(new MorningBriefingNotification(briefingFor($user))->staleAfter?->toDateTimeString())->toBe('2026-05-24 06:30:00');
});

it('rechecks the master switch before a queued channel sends', function (): void {
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));
    expect($notification->via($user))->toContain(IdempotentWebPushChannel::class);

    NotificationPreference::factory()->for($user)->create(['notifications_enabled' => false]);

    expect($notification->shouldSend($user, IdempotentWebPushChannel::class))->toBeFalse();
});

it('sends nothing to the demo identity', function (): void {
    $user = subscribedUser();
    TelegramConnection::factory()->for($user)->create();
    $user->update(['is_demo' => true]);

    expect(new MorningBriefingNotification(briefingFor($user))->via($user->refresh()))->toBe([]);
});

it('carries the briefing content to Telegram, keyed on the same briefing row', function (): void {
    $user = subscribedUser();
    $briefing = briefingFor($user);

    $message = new MorningBriefingNotification($briefing)->toTelegram($user);

    expect($message->text)->toContain('easy 5k, nothing clever.')
        ->and($message->text)->toContain(route('dashboard'))
        ->and($message->deliveryKey)->toBe($briefing->id);
});

it('carries the briefing content, trimmed, and opens the dashboard', function (): void {
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));

    /** @var array{title: string, body: string, data: array{url: string}} $message */
    $message = $notification->toWebPush($user, $notification)->toArray();

    expect($message['title'])->toBe('Your briefing for today')
        ->and($message['body'])->toBe('easy 5k, nothing clever.')
        ->and($message['data']['url'])->toBe(route('dashboard'));
});

it('carries a JSON briefing as plain headline and body to Telegram and push', function (): void {
    $user = subscribedUser();
    $briefing = briefingFor($user);
    $briefing->update(['content' => json_encode(['title' => 'a hook for today', 'body' => 'easy 5k, nothing clever.'], JSON_THROW_ON_ERROR)]);
    $notification = new MorningBriefingNotification($briefing);

    $push = $notification->toWebPush($user, $notification)->toArray()['body'];

    $telegram = $notification->toTelegram($user)->text;

    expect($telegram)->toContain("a hook for today\n\neasy 5k, nothing clever.")
        ->and($telegram)->not->toContain('{"title"')
        ->and($push)->toBe("a hook for today\n\neasy 5k, nothing clever.");
});

it('carries the session citation and bold as their words alone to Telegram and push', function (): void {
    $user = subscribedUser();
    $briefing = briefingFor($user);
    $briefing->update(['content' => json_encode(['title' => 'a hook for today', 'body' => 'So I am **keeping** this to [an easy run](session:today).'], JSON_THROW_ON_ERROR)]);
    $notification = new MorningBriefingNotification($briefing);

    expect($notification->toTelegram($user)->text)->toContain("a hook for today\n\nSo I am keeping this to an easy run.")
        ->and($notification->toWebPush($user, $notification)->toArray()['body'])->toBe("a hook for today\n\nSo I am keeping this to an easy run.");
});

it('carries no inbox row id, since the briefing writes no inbox row', function (): void {
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));

    $webPush = $notification->toWebPush($user, $notification)->toArray();

    expect($webPush['data'])->not->toHaveKey('inbox_id');
});

it('cuts a long briefing to whole sentences for the push, and keeps it whole on Telegram', function (): void {
    $user = subscribedUser();
    $briefing = briefingFor($user);
    $briefing->update(['content' => 'honestly the legs were heavier than the pace says 🔥🔥. you held 5:40 through the middle third ✨ and only let it slip on the climb back, which is fine. tomorrow stays easy 🛌 though, no heroics. the week still has room for one more quality day if the legs come round 🔥.']);
    $notification = new MorningBriefingNotification($briefing);

    /** @var array{body: string} $payload */
    $payload = $notification->toWebPush($user, $notification)->toArray();
    $body = $payload['body'];

    expect(mb_strlen($body))->toBeLessThanOrEqual(PushBody::MAX_CHARS)
        ->and($body)->toEndWith('which is fine.')
        ->and($notification->toTelegram($user)->text)->toContain('if the legs come round 🔥.');
});

// The briefing row is already one per athlete per day, so keying the shared
// delivery claim on it makes the push one per athlete per day too.
it('keys idempotency on the briefing row, so a second attempt is a no-op', function (): void {
    $user = subscribedUser();
    $briefing = briefingFor($user);
    $claim = new NotificationDeliveryClaim();

    expect(new MorningBriefingNotification($briefing)->deliveryKey())->toBe($briefing->id)
        ->and($claim->claim($briefing->id, 'webpush'))->toBe(1)
        ->and($claim->claim($briefing->id, 'webpush'))->toBeNull();
});

afterEach(fn () => Carbon::setTestNow());

// With no history the usual start is 06:00, so the slot is 05:00.
it('sends a briefing delivered inside two hours of its bucket', function (string $at): void {
    Carbon::setTestNow($at);
    $user = subscribedUser();

    expect(new MorningBriefingNotification(briefingFor($user))->shouldSend($user, IdempotentWebPushChannel::class))->toBeTrue();
})->with([
    'on time' => '2026-05-24 05:05:00',
    'exactly two hours late' => '2026-05-24 07:00:00',
]);

it('skips a briefing delivered more than two hours past its bucket', function (): void {
    Carbon::setTestNow('2026-05-24 07:00:01');
    $user = subscribedUser();

    expect(new MorningBriefingNotification(briefingFor($user))->shouldSend($user, IdempotentWebPushChannel::class))->toBeFalse();
});

it('skips a briefing delivered on the next local day', function (): void {
    Carbon::setTestNow('2026-05-25 00:10:00');
    $user = subscribedUser();

    expect(new MorningBriefingNotification(briefingFor($user))->shouldSend($user, IdempotentWebPushChannel::class))->toBeFalse();
});

it('keeps the inbox channel regardless of staleness', function (): void {
    Carbon::setTestNow('2026-05-26 06:00:00');
    $user = subscribedUser();

    expect(new MorningBriefingNotification(briefingFor($user))->shouldSend($user, InAppChannel::class))->toBeTrue();
});

it('judges a replayed notification as of the moment it was held', function (): void {
    Carbon::setTestNow('2026-05-24 04:00:00');
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));

    expect($notification->shouldSend($user, IdempotentWebPushChannel::class))->toBeTrue();

    Carbon::setTestNow('2026-05-24 09:00:00');
    expect($notification->shouldSend($user, IdempotentWebPushChannel::class))->toBeFalse();

    $notification->heldAt = Carbon::parse('2026-05-24 06:00:00');
    expect($notification->shouldSend($user, IdempotentWebPushChannel::class))->toBeTrue();
});

it('goes stale two hours past its bucket, or at the end of its day when that comes first', function (): void {
    Carbon::setTestNow('2026-05-24 06:05:00');
    $user = subscribedUser();
    $briefing = briefingFor($user);

    expect(new MorningBriefingNotification($briefing)->staleAfter?->toDateTimeString())->toBe('2026-05-24 07:00:00');

    $lateRunner = subscribedUser();
    foreach (range(1, 5) as $day) {
        $activity = Activity::factory()->for($lateRunner)->create();
        ActivityDetail::factory()->for($activity)->create(['start_date_local' => "2026-05-0{$day} 23:30:00"]);
    }

    expect(new MorningBriefingNotification(briefingFor($lateRunner))->staleAfter?->toDateTimeString())->toBe('2026-05-24 23:59:59');
});

it('logs a stale skip with its type and settles the delivery row as failed', function (): void {
    Carbon::setTestNow('2026-05-24 09:00:00');
    $log = Log::spy();
    $user = subscribedUser();
    $briefing = briefingFor($user);

    expect(new MorningBriefingNotification($briefing)->shouldSend($user, IdempotentWebPushChannel::class))->toBeFalse();

    $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'notifications.stale_skipped'
        && $context['type'] === MorningBriefingNotification::class)->once();
    $row = NotificationDelivery::query()->where('analysis_id', $briefing->id)->where('channel', 'webpush')->firstOrFail();
    expect($row->status)->toBe(NotificationDeliveryStatus::Failed)
        ->and($row->error)->toContain('stale');
});

it('sets no retry deadline, so a job picked up after its cutoff reaches the stale check instead of failing at pickup', function (string $notification): void {
    expect(method_exists($notification, 'retryUntil'))->toBeFalse();
})->with([
    MorningBriefingNotification::class,
    RaceTomorrowNotification::class,
    StreakReminderNotification::class,
]);

function weatherLineIs(string $line): void
{
    $forecast = Mockery::mock(TodayRunForecast::class);
    $forecast->shouldReceive('lineFor')->andReturn(['kind' => 'rain', 'line' => $line]);
    app()->instance(TodayRunForecast::class, $forecast);
}

it('leads with the weather line on both channels when there is one', function (): void {
    weatherLineIs('rain likely at 6 am, dry by 8 am');
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));

    expect($notification->toTelegram($user)->text)->toContain("Your briefing for today\n\nrain likely at 6 am, dry by 8 am\n\neasy 5k, nothing clever.")
        ->and($notification->toWebPush($user, $notification)->toArray()['body'])->toBe("rain likely at 6 am, dry by 8 am\n\neasy 5k, nothing clever.");
});

it('keeps the weather line when a long briefing is cut for the push', function (): void {
    weatherLineIs('rain likely at 6 am, dry by 8 am');
    $user = subscribedUser();
    $briefing = briefingFor($user);
    $briefing->update(['content' => 'easy 5k today. '.str_repeat('hold the pace steady through every kilometre. ', 8)]);
    $notification = new MorningBriefingNotification($briefing);

    /** @var array{body: string} $payload */
    $payload = $notification->toWebPush($user, $notification)->toArray();

    expect($payload['body'])->toStartWith("rain likely at 6 am, dry by 8 am\n\neasy 5k today.")
        ->and(mb_strlen($payload['body']))->toBeLessThanOrEqual(PushBody::MAX_CHARS);
});

it('still sends the briefing on both channels when the weather line cannot be read', function (): void {
    $user = subscribedUser();
    $notification = new MorningBriefingNotification(briefingFor($user));
    $this->mock(TodayRunForecast::class)->shouldReceive('lineFor')->twice()->andThrow(new RuntimeException('cache is down'));

    expect($notification->toTelegram($user)->text)->toContain("Your briefing for today\n\neasy 5k, nothing clever.")
        ->and($notification->toWebPush($user, $notification)->toArray()['body'])->toBe('easy 5k, nothing clever.');
});
