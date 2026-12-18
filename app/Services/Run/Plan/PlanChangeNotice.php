<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\PlannedSessionStatus;
use App\Models\InboxNotification;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\User;
use App\Notifications\PlanChangedNotification;
use App\Notifications\PlanWeekNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the athlete when a background rebuild changes a session they can still run this week: its
 * type, hard minutes or pace band, at most once for each session date. And, at most once a week,
 * when the week's volume steps up or down or holds a time trial ({@see WeekNews}).
 */
final readonly class PlanChangeNotice
{
    public const int SETTLE_MINUTES = 10;

    public function __construct(private WeekNews $weekNews)
    {
    }

    /**
     * The open week's decisions before a rebuild, null before the week's first build, which writes the
     * week rather than changing it.
     *
     * @return array<string, array{session_type: string, hard_minutes: int, pace_band: string|null}>|null
     */
    public function baseline(User $user, Carbon $today): ?array
    {
        $weekStarted = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->where('week_start', $today->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->exists();

        return $weekStarted ? self::decisions($user->id, $today) : null;
    }

    /** @param array<string, array{session_type: string, hard_minutes: int, pace_band: string|null}>|null $baseline */
    public function announce(User $user, ?array $baseline, Carbon $today): void
    {
        if ($user->is_demo || $baseline === null) {
            return;
        }

        foreach (self::decisions($user->id, $today) as $date => $decision) {
            $was = $baseline[$date] ?? null;
            if ($was === null || $was === $decision || ! self::claim($user, PlanChangedNotification::dedupeKeyFor($date), Carbon::parse($date)->addWeek())) {
                continue;
            }

            $user->notify(new PlanChangedNotification($date, $was)->delay(now()->addMinutes(self::SETTLE_MINUTES))->afterCommit());
        }
    }

    /**
     * The week's claim is never given back, so a second step in the same week sends nothing. A rebuild
     * of a week already written leaves the week's trial to {@see self::announce()}.
     */
    public function announceWeek(User $user, Carbon $today, bool $weekJustWritten = true): void
    {
        if ($user->is_demo || $this->weekNews->for($user, $today, $weekJustWritten) === null) {
            return;
        }

        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        if (self::claim($user, PlanWeekNotification::dedupeKeyFor($weekStart->toDateString()), $weekStart->copy()->addWeeks(2))) {
            $user->notify(new PlanWeekNotification($weekStart->toDateString(), $weekJustWritten)->delay(now()->addMinutes(self::SETTLE_MINUTES))->afterCommit());
        }
    }

    /**
     * A time trial's minutes are its aim, which follows fitness, so they are left out.
     *
     * @return array{session_type: string, hard_minutes: int, pace_band: string|null}
     */
    public static function decisionOf(PlannedSession $session): array
    {
        return [
            'session_type' => $session->session_type->value,
            'hard_minutes' => TimeTrial::of($session) instanceof TimeTrial ? 0 : $session->prescribed_hard_minutes ?? 0,
            'pace_band' => $session->prescribed_pace_band?->value,
        ];
    }

    public static function release(User $user, string $dedupeKey): void
    {
        if (! self::told($user, $dedupeKey)) {
            Cache::forget(self::claimKey($user, $dedupeKey));
        }
    }

    /** @return array<string, array{session_type: string, hard_minutes: int, pace_band: string|null}> */
    private static function decisions(int $userId, Carbon $today): array
    {
        return PlannedSession::query()
            ->where('user_id', $userId)
            ->whereBetween('date', [$today->toDateString(), $today->copy()->endOfWeek(Carbon::SUNDAY)->toDateString()])
            ->where('status', PlannedSessionStatus::Planned)
            ->where('pinned', false)
            ->get(['date', 'session_type', 'prescribed_hard_minutes', 'prescribed_pace_band', 'prescribed_pace_sec_per_km', 'prescription_reason', 'prescription_race_context'])
            ->mapWithKeys(fn (PlannedSession $session): array => [$session->date->toDateString() => self::decisionOf($session)])
            ->all();
    }

    private static function claim(User $user, string $dedupeKey, Carbon $until): bool
    {
        return ! self::told($user, $dedupeKey)
            && Cache::add(self::claimKey($user, $dedupeKey), true, $until);
    }

    private static function told(User $user, string $dedupeKey): bool
    {
        return InboxNotification::query()
            ->where('user_id', $user->id)
            ->where('dedupe_key', $dedupeKey)
            ->exists();
    }

    private static function claimKey(User $user, string $dedupeKey): string
    {
        return "{$dedupeKey}:{$user->id}";
    }
}
