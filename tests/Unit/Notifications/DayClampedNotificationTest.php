<?php

declare(strict_types=1);

use App\Enums\NotificationKind;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Notifications\Channels\InAppChannel;
use App\Notifications\DayClampedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['services.telegram.bot_token' => 'test-bot-token']);
});

function clampDate(): string
{
    return '2026-09-08';
}

function clampNote(): string
{
    return 'you completed a demanding session within the last day, so quality can wait.';
}

function clampNotification(): DayClampedNotification
{
    return new DayClampedNotification(clampDate(), clampNote());
}

// A clamp is advisory and the briefing path records it at 00:01, so a lock
// screen is the wrong place for it; the master switch does not name it either.
it('stays in the inbox even for an athlete every outbound channel could reach', function (): void {
    $user = User::factory()->create();
    TelegramConnection::factory()->for($user)->create(['revoked_at' => null]);
    $user->updatePushSubscription('https://push.example/endpoint', 'key', 'auth');

    expect(clampNotification()->via($user->refresh()))->toBe([InAppChannel::class]);
});

it('records a row that opens the home page', function (): void {
    $message = clampNotification()->toInbox(User::factory()->create());

    expect($message->kind)->toBe(NotificationKind::PlanClamp)
        ->and($message->title)->toBe('Today eases off')
        ->and($message->body)->toBe(clampNote())
        ->and($message->payload)->toBe(['url' => route('dashboard')]);
});

// A repeated morning briefing must not stack a second clamp row for the day.
it('dedupes on the clamped date', function (): void {
    expect(clampNotification()->toInbox(User::factory()->create())->dedupeKey)
        ->toBe('plan_clamp:'.clampDate());
});

it('carries the rule-based clamp line when the day is clamped', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => clampDate(),
        'session_type' => SessionType::Interval,
        'clamped_km' => 6.0,
        'readiness_assessment' => [
            'ceiling' => 'moderate_ok',
            'reasons' => ['demanding_session_within_24h'],
            'inputs' => ['form_status' => null],
        ],
    ]);

    expect(clampNotification()->toInbox($user)->body)
        ->toBe('easy today, replacing interval because you had a demanding session within 24h.');
});

it('keeps the templated note when the day no longer has a clamp', function (): void {
    expect(clampNotification()->toInbox(User::factory()->create())->body)->toBe(clampNote());
});
