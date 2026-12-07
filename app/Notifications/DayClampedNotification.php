<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\User;
use App\Notifications\Messages\InboxMessage;
use App\Services\Run\Plan\ClampVoiceReader;
use App\Services\Notifications\ChannelRouter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * A readiness step-down, kept as a record rather than only rendered.
 * {@see \App\Services\Run\Plan\RestClampRecorder} already writes the outcome so
 * compliance can grade the day it asked for; this makes the same moment legible
 * to the athlete.
 *
 * Inbox-only: the clamp is advisory
 * ({@see \App\Services\Run\Plan\ReadinessClamp}), so a lock screen is the wrong
 * place for it.
 */
class DayClampedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $date,
        public readonly string $note,
    ) {
    }

    /**
     * @return array<int, class-string>
     */
    public function via(User $notifiable): array
    {
        return app(ChannelRouter::class)->inAppOnly();
    }

    public function toInbox(User $notifiable): InboxMessage
    {
        return new InboxMessage(
            kind: NotificationKind::PlanClamp,
            title: 'Today eases off',
            body: $this->body($notifiable),
            payload: ['url' => route('dashboard')],
            dedupeKey: 'plan_clamp:'.$this->date,
        );
    }

    /** The rule-based clamp line, or the templated note once the day no longer clamps. */
    private function body(User $notifiable): string
    {
        return app(ClampVoiceReader::class)->clampVoiceFor($notifiable, Carbon::parse($this->date)) ?? $this->note;
    }
}
