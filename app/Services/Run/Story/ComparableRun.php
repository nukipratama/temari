<?php

declare(strict_types=1);

namespace App\Services\Run\Story;

use App\Enums\Effort;
use App\Enums\IngestState;
use App\Enums\SessionType;
use App\Services\Run\Metrics\DistanceFormatter;
use App\Services\Run\Metrics\PaceCalculator;
use App\Support\Numeric;
use Illuminate\Support\Carbon;

/**
 * A run reduced to its summary fields plus optional temperature and planned
 * intent, so a run waiting on lazy hydration remains a comparison candidate.
 * Nothing here reads streams, splits or TRIMP.
 */
final readonly class ComparableRun
{
    public function __construct(
        public int $activityId,
        public Carbon $startedAt,
        public float $distanceM,
        public int $elapsedTimeSec,
        public float $paceSecPerKm,
        public ?float $averageHeartrate,
        public ?float $elevationGainM,
        public IngestState $ingestState,
        public ?SessionType $plannedSessionType = null,
        public ?int $weatherTempC = null,
    ) {
    }

    /**
     * Built from a plain query record so a year of history can be read without
     * hydrating a model per run.
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): ?self
    {
        $distance = Numeric::float($row['distance'] ?? 0);
        $elapsedTime = Numeric::int($row['elapsed_time'] ?? 0);
        $pace = PaceCalculator::secPerKm($distance, $elapsedTime);
        $startedAt = $row['start_date_local'] ?? null;

        if ($pace === null || ! is_string($startedAt) || $distance <= 0.0 || $elapsedTime <= 0) {
            return null;
        }

        assert(is_string($row['ingest_state']));

        return new self(
            activityId: Numeric::int($row['activity_id']),
            startedAt: Carbon::parse($startedAt),
            distanceM: $distance,
            elapsedTimeSec: $elapsedTime,
            paceSecPerKm: $pace,
            averageHeartrate: isset($row['average_heartrate']) ? Numeric::float($row['average_heartrate']) : null,
            elevationGainM: isset($row['total_elevation_gain']) ? Numeric::float($row['total_elevation_gain']) : null,
            ingestState: IngestState::from($row['ingest_state']),
            plannedSessionType: is_string($row['planned_session_type'] ?? null)
                ? SessionType::tryFrom($row['planned_session_type'])
                : null,
            weatherTempC: isset($row['weather_temp_c']) ? Numeric::int($row['weather_temp_c']) : null,
        );
    }

    public function withPlannedSessionType(?SessionType $plannedSessionType): self
    {
        return new self(
            activityId: $this->activityId,
            startedAt: $this->startedAt,
            distanceM: $this->distanceM,
            elapsedTimeSec: $this->elapsedTimeSec,
            paceSecPerKm: $this->paceSecPerKm,
            averageHeartrate: $this->averageHeartrate,
            elevationGainM: $this->elevationGainM,
            ingestState: $this->ingestState,
            plannedSessionType: $plannedSessionType,
            weatherTempC: $this->weatherTempC,
        );
    }

    public function distanceKm(): float
    {
        return $this->distanceM / 1000;
    }

    public function elevationPerKm(): ?float
    {
        return $this->elevationGainM === null ? null : $this->elevationGainM / $this->distanceKm();
    }

    /** Minutes since local midnight, so an early-morning run isn't compared against an evening one for free. */
    public function minuteOfDay(): int
    {
        return $this->startedAt->hour * 60 + $this->startedAt->minute;
    }

    public function month(): int
    {
        return (int) $this->startedAt->month;
    }

    public function daysBefore(self $later): int
    {
        return (int) $this->startedAt->copy()->startOfDay()
            ->diffInDays($later->startedAt->copy()->startOfDay());
    }

    /**
     * @return array{activity_id: int, date: string, km: float, pace_sec_per_km: float, average_heartrate: float|null, elevation_gain_m: float|null, ingest_state: string, effort: string|null}
     */
    public function toArray(?Effort $effort = null): array
    {
        return [
            'activity_id' => $this->activityId,
            'date' => $this->startedAt->toDateString(),
            'km' => DistanceFormatter::km($this->distanceM),
            'pace_sec_per_km' => round($this->paceSecPerKm, 1),
            'average_heartrate' => $this->averageHeartrate === null ? null : round($this->averageHeartrate, 1),
            'elevation_gain_m' => $this->elevationGainM === null ? null : round($this->elevationGainM, 1),
            'ingest_state' => $this->ingestState->value,
            'effort' => $effort?->value,
        ];
    }
}
