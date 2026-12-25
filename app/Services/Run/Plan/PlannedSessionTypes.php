<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use Illuminate\Support\Carbon;

final class PlannedSessionTypes
{
    private const array SETTLED_TYPE_FIELDS = ['date', 'session_type', 'skipped', 'race_moved_ran_km', 'clamped_km', 'eased_pace_sec_per_km', 'readiness_assessment', 'prescribed_hard_minutes', 'prescribed_pace_band', 'prescribed_pace_sec_per_km', 'prescription_race_context', 'intent_evidence'];

    /**
     * The type each such day effectively asked for, so an eased session reads as what it was eased to.
     *
     * @return array<string, SessionType> keyed by local run date
     */
    public static function byDate(int $userId, Carbon $from, Carbon $to): array
    {
        return array_map(
            EffectiveSession::settledTypeOf(...),
            self::sessionsByDate($userId, $from, $to),
        );
    }

    /**
     * {@see self::byDate()} for these days alone.
     *
     * @param  list<string>  $dates  Y-m-d
     * @return array<string, SessionType> keyed by local run date
     */
    public static function onDates(int $userId, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $loneRunDates = Activity::analyzedJoinConstraint(ActivityDetail::query()->join('activities', 'activities.id', '=', 'activity_details.activity_id'))
            ->where('activities.user_id', $userId)
            ->whereBetween('activity_details.start_date_local', [min($dates).' 00:00:00', max($dates).' 23:59:59'])
            ->selectRaw('DATE(activity_details.start_date_local) AS run_date')
            ->groupBy('run_date')
            ->havingRaw('COUNT(*) = 1')
            ->toBase()
            ->pluck('run_date')
            ->intersect($dates);

        $types = [];
        foreach (PlannedSession::query()
            ->where('user_id', $userId)
            ->where('session_type', '!=', SessionType::Rest->value)
            ->whereIn('date', $loneRunDates->values())
            ->get(self::SETTLED_TYPE_FIELDS) as $session) {
            if (! $session->isExcused()) {
                $types[$session->day()] = EffectiveSession::settledTypeOf($session);
            }
        }

        return $types;
    }

    public static function forRun(int $userId, ?Carbon $startedAt): ?SessionType
    {
        if (!$startedAt instanceof Carbon) {
            return null;
        }

        return self::byDate($userId, $startedAt->copy()->startOfDay(), $startedAt->copy()->endOfDay())[$startedAt->toDateString()] ?? null;
    }

    /**
     * The non-rest, non-excused planned session for each date on which exactly one run landed,
     * since a day with two runs cannot say which of them was the session.
     *
     * @return array<string, PlannedSession> keyed by local run date
     */
    public static function sessionsByDate(int $userId, Carbon $from, Carbon $to): array
    {
        $runCounts = [];
        $runCountsQuery = ActivityDetail::query()
            ->join('activities', 'activities.id', '=', 'activity_details.activity_id')
            ->where('activities.user_id', $userId)
            ->whereBetween('activity_details.start_date_local', [$from, $to])
            ->selectRaw('DATE(activity_details.start_date_local) AS run_date, COUNT(*) AS run_count')
            ->groupBy('run_date');
        foreach (Activity::analyzedJoinConstraint($runCountsQuery)->toBase()->get() as $row) {
            $runCounts[(string) $row->run_date] = (int) $row->run_count;
        }

        $sessions = [];
        foreach (PlannedSession::query()
            ->where('user_id', $userId)
            ->where('session_type', '!=', SessionType::Rest->value)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get() as $session) {
            if ($session->isExcused()) {
                continue;
            }

            $date = $session->date->toDateString();
            if (($runCounts[$date] ?? 0) === 1) {
                $sessions[$date] = $session;
            }
        }

        return $sessions;
    }
}
