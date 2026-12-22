<?php

declare(strict_types=1);

namespace App\Services\Weather;

use App\Console\Commands\Notifications\MorningBriefingPushCommand;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Today's forecast for an athlete who has a run ahead. `weather:refresh-forecasts`
 * fetches it ahead of time through {@see self::refresh()}; Home and the morning
 * briefing only ever read the cached copy through {@see self::lineFor()}.
 *
 * @phpstan-import-type ForecastHour from OpenMeteoClient
 */
class TodayRunForecast
{
    private const array DEMO_LINE = ['kind' => 'rain', 'line' => 'rain likely at 6 am, dry by 8 am'];

    private const int LOCATION_SAMPLE_SIZE = 5;

    public function __construct(private readonly OpenMeteoClient $openMeteo)
    {
    }

    /** @return Builder<PlannedSession> */
    public static function sessionsToday(): Builder
    {
        return PlannedSession::query()
            ->where('date', Carbon::today()->toDateString())
            ->where('skipped', false)
            ->whereNotIn('session_type', [SessionType::Rest, SessionType::Race]);
    }

    public function refresh(User $user): void
    {
        if ($user->is_demo || Carbon::now()->hour > $this->runHour($user) || ! $this->hasRunAhead($user)) {
            return;
        }

        $area = $this->startArea($user);
        if ($area === null) {
            return;
        }

        $hours = $this->openMeteo->fetchDayAhead($area['lat'], $area['lng'], CarbonImmutable::today());
        if ($hours !== null) {
            Cache::put(self::cacheKey($user), $hours, Carbon::tomorrow());
        }
    }

    /** @return array{kind: 'rain'|'heat', line: string}|null */
    public function lineFor(User $user): ?array
    {
        if ($user->is_demo) {
            return $this->hasSessionToday($user) ? self::DEMO_LINE : null;
        }

        $hours = Cache::get(self::cacheKey($user));
        if (! is_array($hours)) {
            return null;
        }

        /** @var array<int, ForecastHour> $hours */
        $picked = PreRunWeatherLine::pick($hours, $this->runHour($user));

        return $picked !== null && Carbon::now()->hour < $picked['until_hour'] && $this->hasRunAhead($user)
            ? ['kind' => $picked['kind'], 'line' => $picked['line']]
            : null;
    }

    private static function cacheKey(User $user): string
    {
        return "run-forecast:v1:{$user->id}:".Carbon::today()->toDateString();
    }

    private function hasSessionToday(User $user): bool
    {
        return self::sessionsToday()->where('user_id', $user->id)->exists();
    }

    private function hasRunAhead(User $user): bool
    {
        return $this->hasSessionToday($user)
            && ! ActivityDetail::query()->forUser($user->id)->startedOn(Carbon::today())->exists();
    }

    /** The briefing goes out a fixed lead before the run, whether its time was chosen or read from past starts. */
    private function runHour(User $user): int
    {
        $minute = MorningBriefingPushCommand::slotFor($user->id, $user->notificationPreference)
            + MorningBriefingPushCommand::LEAD_MINUTES;

        return (int) round($minute / 60);
    }

    /** @return array{lat: float, lng: float}|null */
    private function startArea(User $user): ?array
    {
        $starts = ActivityDetail::query()
            ->forUser($user->id)
            ->whereNotNull('start_lat')
            ->whereNotNull('start_lng')
            ->orderByDesc('start_date_local')
            ->limit(self::LOCATION_SAMPLE_SIZE)
            ->get(['start_lat', 'start_lng']);

        $lat = $this->median($starts->pluck('start_lat'));
        $lng = $this->median($starts->pluck('start_lng'));

        return $lat === null || $lng === null ? null : ['lat' => $lat, 'lng' => $lng];
    }

    /** @param  Collection<int, mixed>  $values */
    private function median(Collection $values): ?float
    {
        $median = $values->median();

        return $median === null ? null : (float) $median;
    }
}
