<?php

declare(strict_types=1);

namespace App\Services\Run\Metrics;

use App\Services\Run\Ingest\KmSplitBuilder;
use App\Support\Numeric;

/**
 * Read model over the `stream_summary` JSON blob that
 * {@see \App\Services\Run\Ingest\StreamAnalysis::compute()} writes onto
 * {@see \App\Models\ActivityDetail}.
 *
 * Every derivation in the producer omits its key when the stream it needs is missing or too short,
 * so each accessor reports a key that is absent, present-but-null, or of an unusable type as "no
 * reading".
 */
final readonly class StreamSummary
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(private array $data)
    {
    }

    /**
     * @param  array<string, mixed>|null  $summary
     */
    public static function fromArray(?array $summary): self
    {
        return new self($summary ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function isEmpty(): bool
    {
        return $this->data === [];
    }

    /**
     * Percent of moving time per HR zone, keyed `Z1..Z5`. Empty when the run
     * carries no usable heart-rate stream.
     *
     * @return array<string, float|int>
     */
    public function zonePct(): array
    {
        /** @var array<string, float|int>|null $zonePct */
        $zonePct = $this->array('time_in_zone_pct');

        return $zonePct ?? [];
    }

    /**
     * Minutes per HR zone, or null when the run carries no zone breakdown.
     *
     * @return array<string, float|int>|null
     */
    public function zoneMinutes(): ?array
    {
        /** @var array<string, float|int>|null $zoneMinutes */
        $zoneMinutes = $this->array('time_in_zone_min');

        return $zoneMinutes;
    }

    /**
     * Combined share of moving time spent in Z3, Z4 and Z5.
     */
    public function hardZoneShare(): float
    {
        $zonePct = $this->zonePct();

        return (float) ($zonePct['Z3'] ?? 0)
            + (float) ($zonePct['Z4'] ?? 0)
            + (float) ($zonePct['Z5'] ?? 0);
    }

    /**
     * Minutes with heart rate in Z3 or above at a grade-adjusted pace faster than
     * the easy ceiling. Heart rate alone decides when the run has no pace stream or
     * no ceiling is known; null when the run carries no zone breakdown.
     */
    public function hardMinutes(?int $easyCeilingSecPerKm): ?float
    {
        $zoneMinutes = $this->zoneMinutes();
        if ($zoneMinutes === null) {
            return null;
        }

        $byPace = $this->array('high_hr_sec_by_gap_pace');
        if ($byPace === null || $easyCeilingSecPerKm === null) {
            return round((float) ($zoneMinutes['Z3'] ?? 0) + (float) ($zoneMinutes['Z4'] ?? 0) + (float) ($zoneMinutes['Z5'] ?? 0), 1);
        }

        $seconds = 0.0;
        foreach ($byPace as $pace => $sec) {
            if ((int) $pace < $easyCeilingSecPerKm && is_numeric($sec)) {
                $seconds += (float) $sec;
            }
        }

        return round($seconds / 60, 1);
    }

    /**
     * Each km's seconds split three ways: easy, heart rate in Z3 or above at a
     * grade-adjusted pace no faster than the easy ceiling, and hard, counted the
     * way {@see self::hardMinutes()} counts them. Null until every km row carries
     * its high-heart-rate histogram.
     *
     * @return list<array{km: int, easy_sec: int, high_hr_easy_pace_sec: int, hard_sec: int}>|null
     */
    public function hardSecondsByKm(?int $easyCeilingSecPerKm): ?array
    {
        $rows = $this->perKm();
        if ($rows === null || $rows === []) {
            return null;
        }

        $byKm = [];
        foreach ($rows as $row) {
            $byPace = $row['high_hr_sec_by_gap_pace'] ?? null;
            if (! is_array($byPace) || ! is_numeric($row['km'] ?? null) || ! is_numeric($row['elapsed_sec'] ?? null)) {
                return null;
            }

            $hard = 0;
            $highHeartRate = 0;
            foreach ($byPace as $pace => $sec) {
                $seconds = is_numeric($sec) ? (int) $sec : 0;
                $highHeartRate += $seconds;
                if ($easyCeilingSecPerKm === null || (int) $pace < $easyCeilingSecPerKm) {
                    $hard += $seconds;
                }
            }

            $byKm[] = [
                'km' => (int) $row['km'],
                'easy_sec' => max(0, (int) $row['elapsed_sec'] - $highHeartRate),
                'high_hr_easy_pace_sec' => $highHeartRate - $hard,
                'hard_sec' => $hard,
            ];
        }

        return $byKm;
    }

    /**
     * Combined share of moving time spent in Z4 and Z5.
     *
     * Distinct from {@see self::hardZoneShare()}: Z3 starts around 80% of max HR, so a Z3-inclusive
     * share does not separate a quality session from a steady one; Z4 is only reached deliberately.
     */
    public function thresholdZoneShare(): float
    {
        $zonePct = $this->zonePct();

        return (float) ($zonePct['Z4'] ?? 0) + (float) ($zonePct['Z5'] ?? 0);
    }

    /** The easy-effort heart-rate cap {@see self::overEasyCapSec()} was measured against. */
    public function easyCapBpm(): ?int
    {
        return $this->int('easy_cap_bpm');
    }

    /**
     * Moving seconds past the warm-up whose rolling heart rate sat above the
     * easy cap's margin, or null when the run carries no usable heart rate.
     */
    public function overEasyCapSec(): ?int
    {
        return $this->easyCapBpm() === null ? null : $this->int('over_easy_cap_sec');
    }

    /**
     * Fastest pace sustained over one of the producer's best-effort windows,
     * as an "M:SS" string. $window is the label suffix ("30s", "5min", "60min").
     */
    public function bestPace(string $window): ?string
    {
        return $this->string("best_{$window}_pace");
    }

    /**
     * Per-km split rows, or null when Strava shipped no usable splits.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function perKm(): ?array
    {
        /** @var array<int, array<string, mixed>>|null $perKm */
        $perKm = $this->array('per_km');

        return $perKm;
    }

    /**
     * Lap rows as the watch recorded them — one row per lap at whatever length
     * it was, not bucketed into kilometres, without the tiny stub laps a watch
     * saves on stop. Null when the activity carries no laps.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function laps(): ?array
    {
        /** @var array<int, array<string, mixed>>|null $laps */
        $laps = $this->array('laps');

        return $laps === null ? null : array_values(array_filter(
            $laps,
            static fn (array $lap): bool => ! KmSplitBuilder::isTinyLap(Numeric::float($lap['distance_m'] ?? 0), Numeric::float($lap['elapsed_sec'] ?? 0)),
        ));
    }

    /**
     * The trailing sub-km "sisa" row, or null when the run finished on a whole
     * kilometre (or the leftover was too short to report).
     *
     * @return array<string, mixed>|null
     */
    public function partialSplit(): ?array
    {
        return $this->array('partial_split');
    }

    public function negativeSplit(): ?bool
    {
        $value = $this->data['negative_split'] ?? null;

        return is_bool($value) ? $value : null;
    }

    public function paceVariabilitySec(): ?float
    {
        return $this->float('pace_variability_sec');
    }

    public function hrDriftBpm(): ?float
    {
        return $this->float('hr_drift_bpm');
    }

    public function cadenceDropSpm(): ?float
    {
        return $this->float('cadence_drop_spm');
    }

    public function decouplingPct(): ?float
    {
        return $this->float('decoupling_pct');
    }

    /**
     * Whether the run cleared the sustained-effort floor and carries a
     * decoupling reading at all, as distinct from carrying one that is zero.
     */
    public function hasDecouplingPct(): bool
    {
        return isset($this->data['decoupling_pct']);
    }

    public function driftMetricVersion(): ?int
    {
        return $this->int('drift_metric_version');
    }

    public function steadyEffortDecouplingPct(): ?float
    {
        return $this->driftMetricVersion() === 2 ? $this->float('steady_effort_decoupling_pct') : null;
    }

    public function hasSteadyEffortDecouplingPct(): bool
    {
        return $this->steadyEffortDecouplingPct() !== null;
    }

    public function steadyEffortHrDriftBpm(): ?float
    {
        return $this->driftMetricVersion() === 2 ? $this->float('steady_effort_hr_drift_bpm') : null;
    }

    /**
     * Share of time below / within / above the step-rate band, keyed by band.
     *
     * @return array<string, float|int>
     */
    public function cadenceDistributionPct(): array
    {
        /** @var array<string, float|int>|null $cadenceDistributionPct */
        $cadenceDistributionPct = $this->array('cadence_distribution_pct');

        return $cadenceDistributionPct ?? [];
    }

    public function maxGradePct(): ?float
    {
        return $this->float('max_grade_pct');
    }

    public function climbTimePct(): ?float
    {
        return $this->float('climb_time_pct');
    }

    public function gapPace(): ?string
    {
        return $this->string('gap_pace');
    }

    private function float(string $key): ?float
    {
        $value = $this->data[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    private function int(string $key): ?int
    {
        $value = $this->data[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    private function string(string $key): ?string
    {
        $value = $this->data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function array(string $key): ?array
    {
        $value = $this->data[$key] ?? null;

        return is_array($value) ? $value : null;
    }
}
