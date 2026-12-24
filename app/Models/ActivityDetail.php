<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Run\Story\ResolveLastRunStartAction;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Story\PastYouTrendBuilder;
use App\Services\Run\Metrics\PaceCalculator;
use App\Services\Weather\HeatIndex;
use Database\Factories\ActivityDetailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $activity_id
 * @property string|null $name
 * @property Carbon|null $start_date_local
 * @property Carbon|null $start_date_utc
 * @property float|null $distance
 * @property int|null $moving_time
 * @property int|null $elapsed_time
 * @property float|null $average_speed
 * @property float|null $total_elevation_gain
 * @property bool $has_heartrate
 * @property float|null $average_heartrate
 * @property int|null $max_heartrate
 * @property float|null $average_cadence
 * @property float|null $calories
 * @property array<int, array<string, mixed>>|null $splits_metric
 * @property array<int, array<string, mixed>>|null $laps
 * @property string|null $summary_polyline
 * @property float|null $trimp_edwards
 * @property int|null $perceived_effort
 * @property Carbon|null $perceived_effort_at
 * @property int|null $suffer_score
 * @property int|null $workout_type
 * @property float|null $elev_high
 * @property float|null $elev_low
 * @property string|null $device_name
 * @property float|null $average_watts
 * @property float|null $max_speed
 * @property array<string, mixed>|null $stream_summary
 * @property float|null $whole_run_record_sec
 * @property array<string, float>|null $record_times
 * @property int|null $weather_temp_c
 * @property int|null $weather_temp_max_c
 * @property int|null $weather_humidity_pct
 * @property int|null $weather_dew_point_c
 * @property int|null $weather_apparent_temp_c
 * @property bool|null $weather_rain_detected
 * @property int|null $weather_wind_speed_kmh
 * @property int|null $weather_wind_gust_kmh
 * @property int|null $weather_wind_direction_deg
 * @property bool|null $weather_rain_is_forecast
 * @property int $weather_attempts
 * @property Carbon|null $weather_attempted_at
 * @property int $location_attempts
 * @property Carbon|null $location_attempted_at
 * @property float|null $start_lat
 * @property float|null $start_lng
 * @property string|null $location_name
 * @property string|null $location_country
 * @property Carbon|null $location_resolved_at
 * @property-read Activity $activity
 */
#[Fillable([
    'activity_id',
    'name',
    'start_date_local',
    'start_date_utc',
    'distance',
    'moving_time',
    'elapsed_time',
    'average_speed',
    'total_elevation_gain',
    'has_heartrate',
    'average_heartrate',
    'max_heartrate',
    'average_cadence',
    'calories',
    'splits_metric',
    'laps',
    'summary_polyline',
    'trimp_edwards',
    'perceived_effort',
    'perceived_effort_at',
    'suffer_score',
    'workout_type',
    'elev_high',
    'elev_low',
    'device_name',
    'average_watts',
    'max_speed',
    'stream_summary',
    'weather_temp_c',
    'weather_temp_max_c',
    'weather_humidity_pct',
    'weather_dew_point_c',
    'weather_apparent_temp_c',
    'weather_rain_detected',
    'weather_wind_speed_kmh',
    'weather_wind_gust_kmh',
    'weather_wind_direction_deg',
    'weather_rain_is_forecast',
    'weather_attempts',
    'weather_attempted_at',
    'location_attempts',
    'location_attempted_at',
    'start_lat',
    'start_lng',
    'location_name',
    'location_country',
    'location_resolved_at',
])]
class ActivityDetail extends Model
{
    /** @use HasFactory<ActivityDetailFactory> */
    use HasFactory;

    public const int MAX_BACKFILL_ATTEMPTS = 5;

    public const float SHORT_RUN_MAX_METERS = 1000.0;

    public const int SHORT_RUN_MAX_SECONDS = 300;

    public const int LOCATION_ATTEMPT_COOLDOWN_HOURS = 24;

    /** A run still missing its location or weather this long after ingest is a persistent gap. */
    public const int PERSISTENT_GAP_HOURS = 48;

    /** A gap older than this ages out of the count, so its incident can close. */
    public const int PERSISTENT_GAP_MAX_DAYS = 7;

    #[Override]
    protected static function booted(): void
    {
        static::saving(static function (ActivityDetail $detail): void {
            if ($detail->isDirty(['distance', 'stream_summary'])) {
                $detail->record_times = PersonalRecords::categoryValues($detail);
            }
        });

        $bust = static function (): void {
            app(ResolveLastRunStartAction::class)->flush();
        };

        static::saved($bust);
        static::deleted($bust);

        static::updated(static function (ActivityDetail $detail): void {
            if (! $detail->wasChanged('weather_temp_c')) {
                return;
            }

            $userId = Activity::withStubs()->whereKey($detail->activity_id)->value('user_id');
            assert($userId === null || is_numeric($userId));
            if ($userId !== null) {
                PastYouTrendBuilder::clearCacheForUserId((int) $userId);
            }
        });
    }

    /**
     * Details that started on this local day: a plain range, so the index on
     * `start_date_local` stays usable.
     *
     * @param  Builder<ActivityDetail>  $query
     * @return Builder<ActivityDetail>
     */
    #[Scope]
    protected function startedOn(Builder $query, Carbon|string $day): Builder
    {
        $day = Carbon::parse($day);

        return $query->whereBetween('activity_details.start_date_local', [$day->copy()->startOfDay(), $day->copy()->setTime(23, 59, 59)]);
    }

    /**
     * Detail rows owned by the given user (i.e. whose activity belongs to them).
     *
     * @param  Builder<ActivityDetail>  $query
     * @return Builder<ActivityDetail>
     */
    #[Scope]
    protected function forUser(Builder $query, int $userId): Builder
    {
        $query->getQuery()->beforeQuery(static function (QueryBuilder $base): void {
            if ($base->aggregate === null && in_array($base->columns, [null, ['*']], true)) {
                $base->columns = ['activity_details.*'];
            }
        });

        return Activity::analyzedJoinConstraint(
            $query->join('activities', 'activities.id', '=', 'activity_details.activity_id'),
        )->where('activities.user_id', $userId);
    }

    /**
     * @return BelongsTo<Activity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /**
     * Pace in seconds per kilometre, on ELAPSED time. Null when distance or
     * time is missing/zero.
     *
     * Moving-time pace is the industry convention, but every duration this app
     * shows is elapsed, and a pace on a different clock from the duration
     * beside it describes a run the athlete did not do.
     */
    public function paceSecPerKm(): ?float
    {
        return PaceCalculator::secPerKm($this->distance, $this->elapsed_time);
    }

    /** A run under a kilometre or five minutes moving, with a zero distance judged on time alone (a treadmill without a footpod). */
    public function isTooShortToNarrate(): bool
    {
        $seconds = $this->moving_time ?? $this->elapsed_time;

        return ($this->distance !== null && $this->distance > 0 && $this->distance < self::SHORT_RUN_MAX_METERS)
            || ($seconds !== null && $seconds < self::SHORT_RUN_MAX_SECONDS);
    }

    public function ranHot(): bool
    {
        return $this->weather_temp_c !== null
            && $this->weather_humidity_pct !== null
            && HeatIndex::fahrenheit($this->weather_temp_c, $this->weather_humidity_pct) >= HeatIndex::HOT_RUN_FAHRENHEIT;
    }

    /**
     * Returns the stream_summary array, or an empty array when the column is null.
     * The column is JSON-cast, so null is the only non-array value possible.
     *
     * @return array<string, mixed>
     */
    public function streamSummary(): array
    {
        return $this->stream_summary ?? [];
    }

    /**
     * Returns the laps array, or an empty array when the column is null.
     * The column is JSON-cast, so null is the only non-array value possible.
     *
     * @return array<int, array<string, mixed>>
     */
    public function laps(): array
    {
        return $this->laps ?? [];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'activity_id' => 'integer',
            'start_date_local' => 'datetime:Y-m-d\TH:i:s',
            'start_date_utc' => 'datetime:Y-m-d\TH:i:s',
            'distance' => 'float',
            'moving_time' => 'integer',
            'elapsed_time' => 'integer',
            'average_speed' => 'float',
            'total_elevation_gain' => 'float',
            'has_heartrate' => 'boolean',
            'average_heartrate' => 'float',
            'max_heartrate' => 'integer',
            'average_cadence' => 'float',
            'calories' => 'float',
            'splits_metric' => 'array',
            'laps' => 'array',
            'trimp_edwards' => 'float',
            'perceived_effort' => 'integer',
            'perceived_effort_at' => 'datetime',
            'suffer_score' => 'integer',
            'workout_type' => 'integer',
            'elev_high' => 'float',
            'elev_low' => 'float',
            'average_watts' => 'float',
            'max_speed' => 'float',
            'stream_summary' => 'array',
            'whole_run_record_sec' => 'float',
            'record_times' => 'array',
            'weather_temp_c' => 'integer',
            'weather_temp_max_c' => 'integer',
            'weather_humidity_pct' => 'integer',
            'weather_dew_point_c' => 'integer',
            'weather_apparent_temp_c' => 'integer',
            'weather_rain_detected' => 'boolean',
            'weather_wind_speed_kmh' => 'integer',
            'weather_wind_gust_kmh' => 'integer',
            'weather_wind_direction_deg' => 'integer',
            'weather_rain_is_forecast' => 'boolean',
            'weather_attempts' => 'integer',
            'weather_attempted_at' => 'datetime',
            'location_attempts' => 'integer',
            'location_attempted_at' => 'datetime',
            'start_lat' => 'float',
            'start_lng' => 'float',
            'location_resolved_at' => 'datetime',
        ];
    }
}
