<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Models\User;
use App\Notifications\Concerns\AppendsUnreadBadge;
use App\Notifications\Concerns\RechecksRouteAtDelivery;
use App\Notifications\Concerns\SetsWebPushExpiry;
use App\Notifications\Messages\InboxMessage;
use App\Notifications\Messages\TelegramMessage;
use App\Services\Notifications\ChannelRouter;
use App\Services\Run\Plan\WeekNews;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use LogicException;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The one word a week about the week itself, sent by {@see \App\Services\Run\Plan\PlanChangeNotice::announceWeek()}
 * and worded at delivery from the plan as it stands then.
 */
class PlanWeekNotification extends Notification implements ShouldQueue
{
    use AppendsUnreadBadge;
    use Queueable;
    use RechecksRouteAtDelivery {
        shouldSend as routeStillAllows;
    }
    use SetsWebPushExpiry;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $weekStart,
        public readonly bool $withTrial = true,
    ) {
    }

    public static function dedupeKeyFor(string $weekStart): string
    {
        return "plan_week:{$weekStart}";
    }

    /**
     * @return array<int, class-string>
     */
    public function via(User $notifiable): array
    {
        $preference = $notifiable->notificationPreference;
        if ($notifiable->is_demo || ($preference !== null && ! $preference->notifications_enabled)) {
            return [];
        }

        return app(ChannelRouter::class)->channelsFor($notifiable);
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return now()->lessThanOrEqualTo($this->weekEnd())
            && app(WeekNews::class)->for($notifiable, Carbon::today(), $this->withTrial) !== null
            && $this->routeStillAllows($notifiable, $channel);
    }

    public function toTelegram(User $notifiable): TelegramMessage
    {
        $news = $this->newsFor($notifiable);

        return new TelegramMessage(text: "{$news['title']}\n\n{$news['body']}\n\nOpen Temari: ".route('plan'));
    }

    public function toWebPush(User $notifiable, Notification $notification): WebPushMessage
    {
        $news = $this->newsFor($notifiable);

        return new WebPushMessage()
            ->title($news['title'])
            ->body($news['body'])
            ->icon('/icon-192.png')
            ->data($this->withUnreadBadge(['url' => route('plan')], $notifiable))
            ->options(['TTL' => $this->secondsUntil($this->weekEnd())]);
    }

    public function toInbox(User $notifiable): InboxMessage
    {
        $news = $this->newsFor($notifiable);

        return new InboxMessage(
            kind: NotificationKind::PlanChange,
            title: $news['title'],
            body: $news['body'],
            payload: ['url' => route('plan')],
            dedupeKey: self::dedupeKeyFor($this->weekStart),
        );
    }

    /** @return array{title: string, body: string} */
    private function newsFor(User $notifiable): array
    {
        return app(WeekNews::class)->for($notifiable, Carbon::today(), $this->withTrial) ?? throw new LogicException('shouldSend gates every send on the week having news.');
    }

    private function weekEnd(): Carbon
    {
        return Carbon::parse($this->weekStart)->endOfWeek(Carbon::SUNDAY);
    }
}
