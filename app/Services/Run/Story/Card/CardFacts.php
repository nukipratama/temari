<?php

declare(strict_types=1);

namespace App\Services\Run\Story\Card;

use App\Enums\Effort;
use App\Enums\IntentVerdict;
use App\Enums\Rarity;
use App\Enums\SessionType;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RunCard;
use App\Services\Run\Metrics\DistanceFormatter;
use App\Services\Run\Metrics\DurationFormatter;
use App\Services\Run\Metrics\IntervalDetector;
use App\Services\Run\Metrics\PaceCalculator;
use App\Services\Run\Metrics\PaceFormatter;
use App\Services\Run\Metrics\StreamSummary;
use App\Services\Run\Plan\DayRanLabel;
use App\Services\Run\Plan\EffectiveSession;
use App\Services\Run\Story\BadgeEvaluator;
use App\Support\Numeric;

/**
 * Everything a card prints, resolved once server-side and shipped with the run page, so the browser
 * can draw any print without a round trip. Every optional fact is resolved whether or not the
 * athlete has it switched on; the chips are the client's.
 *
 * Distance is the app's own 1-decimal copy reading, and every label is lowercase app copy; the race
 * name keeps the athlete's own casing.
 */
final readonly class CardFacts
{
    private const float SPLITS_MIN_DISTANCE_M = 3_000;

    private const int TIMED_REP_STEP_SEC = 30;

    private const int TIMED_REP_TOLERANCE_SEC = 3;

    private const float ROUND_REP_LENGTH_SHARE = 0.02;

    /**
     * @param  list<string>  $kmPaces  every full km's "M:SS"
     * @param  array{distance_m: int, pace: string}|null  $partialKm
     * @param  array{mode: string, by?: string, segments: list<array{kind: string, metres: int, seconds: int}>}|null  $splits
     * @param  array{type: string, blocks: array{count: int, minutes: int}|null}|null  $workout
     */
    public function __construct(
        public RunForm $form,
        public Effort $effort,
        public Rarity $rarity,
        public bool $newBest,
        public string $kind,
        public string $km,
        public string $time,
        public ?string $pace,
        public ?string $heartRate,
        public ?string $elevation,
        public ?string $place,
        public ?string $weather,
        public string $date,
        public string $clock,
        public string $serial,
        public ?string $polyline,
        public ?string $raceName,
        public array $kmPaces,
        public ?array $partialKm,
        public ?string $flavor = null,
        public ?array $splits = null,
        public ?string $splitsUnavailable = null,
        public ?array $workout = null,
    ) {
    }

    public static function from(RunCard $card, Effort $effort, ?string $flavor = null): self
    {
        $card->loadMissing('activity.detail');
        $detail = $card->activity->detail ?? null;
        $distance = (float) ($detail->distance ?? 0.0);
        $elapsed = (int) ($detail->elapsed_time ?? 0);
        $polyline = $detail?->summary_polyline;
        $polyline = $polyline === '' ? null : $polyline;
        $isRace = $detail?->workout_type === 1;
        $form = self::resolveForm($isRace, $card->pr_set, $distance, $polyline);
        $secPerKm = PaceCalculator::secPerKm($distance, $elapsed);
        $userId = $card->activity->user_id;
        $session = self::daySession($detail, $userId);
        $lapReps = self::lapReps($detail);
        $reps = $lapReps ?? self::streamBlocks($detail, $session);
        $charted = $reps !== null || $isRace;
        $splitsUnavailable = $charted ? self::splitsUnavailable($detail, $distance) : null;

        return new self(
            form: $form,
            effort: $effort,
            rarity: $card->rarity,
            newBest: $card->pr_set,
            kind: self::kindLabel($isRace, $distance, $effort),
            km: DistanceFormatter::kmString($distance) ?? '0.0',
            time: DurationFormatter::hms($elapsed),
            pace: $secPerKm === null ? null : PaceFormatter::format($secPerKm),
            heartRate: $detail?->average_heartrate !== null
                ? (string) (int) round($detail->average_heartrate)
                : null,
            elevation: $detail?->total_elevation_gain !== null
                ? (string) (int) round($detail->total_elevation_gain)
                : null,
            place: $detail?->location_name,
            weather: $detail?->weather_temp_c === null ? null : "{$detail->weather_temp_c}°C",
            date: mb_strtolower($detail?->start_date_local?->format('D j M') ?? ''),
            clock: $detail?->start_date_local?->format('H:i') ?? '',
            serial: sprintf('TMR-%04d', Numeric::int($card->getKey())),
            polyline: $polyline,
            raceName: $isRace ? (trim($detail->name ?? '') ?: 'race') : null,
            kmPaces: array_map(
                static fn (array $row): string => is_string($row['pace'] ?? null) ? $row['pace'] : '',
                self::perKm($detail),
            ),
            partialKm: self::partialKm($detail),
            flavor: self::flavorLine($flavor),
            splits: $charted && $splitsUnavailable === null ? self::splits($detail, $reps) : null,
            splitsUnavailable: $splitsUnavailable,
            workout: self::workout($detail, $userId, $session, $lapReps !== null, $reps !== null),
        );
    }

    /**
     * The payload the run page ships. Keys are the client renderer's own field
     * names, so the port reads the same facts the PHP styles used to.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'form' => $this->form->value,
            'effort' => $this->effort->value,
            'rarity' => $this->rarity->value,
            'new_best' => $this->newBest,
            'kind' => $this->kind,
            'km' => $this->km,
            'time' => $this->time,
            'pace' => $this->pace,
            'heart_rate' => $this->heartRate,
            'elevation' => $this->elevation,
            'place' => $this->place,
            'weather' => $this->weather,
            'date' => $this->date,
            'clock' => $this->clock,
            'serial' => $this->serial,
            'polyline' => $this->polyline,
            'race_name' => $this->raceName,
            'km_paces' => $this->kmPaces,
            'partial_km' => $this->partialKm,
            'flavor' => $this->flavor,
            'splits' => $this->splits,
            'splits_unavailable' => $this->splitsUnavailable,
            'workout' => $this->workout,
        ];
    }

    private static function resolveForm(bool $isRace, bool $prSet, float $distance, ?string $polyline): RunForm
    {
        return match (true) {
            $isRace => RunForm::Race,
            $prSet => RunForm::Pr,
            $distance >= BadgeEvaluator::LONG_SLOW_DISTANCE_THRESHOLD_M => RunForm::Long,
            $polyline === null => RunForm::NoGps,
            default => RunForm::Easy,
        };
    }

    private static function kindLabel(bool $isRace, float $distance, Effort $effort): string
    {
        return match (true) {
            $isRace => 'race day',
            $distance >= BadgeEvaluator::LONG_SLOW_DISTANCE_THRESHOLD_M => 'long run',
            $effort === Effort::Easy => 'easy run',
            default => 'run',
        };
    }

    private static function flavorLine(?string $flavor): ?string
    {
        $line = trim(str_replace('**', '', $flavor ?? ''));

        return $line === '' ? null : $line;
    }

    /**
     * @return array{distance_m: int, pace: string}|null
     */
    private static function partialKm(?ActivityDetail $detail): ?array
    {
        $partial = StreamSummary::fromArray($detail->stream_summary ?? [])->partialSplit();
        $metres = Numeric::int($partial['distance_m'] ?? 0);
        $pace = $partial['pace'] ?? null;

        return $metres > 0 && is_string($pace) ? ['distance_m' => $metres, 'pace' => $pace] : null;
    }

    private static function splitsUnavailable(?ActivityDetail $detail, float $distance): ?string
    {
        return match (true) {
            self::perKm($detail) === [] => 'no km splits',
            $distance < self::SPLITS_MIN_DISTANCE_M => 'under 3 km',
            default => null,
        };
    }

    /**
     * The session's reps, or a race's every km.
     *
     * @param  list<array{kind: string, metres: int, seconds: int}>|null  $reps
     * @return array{mode: string, by?: string, segments: list<array{kind: string, metres: int, seconds: int}>}
     */
    private static function splits(?ActivityDetail $detail, ?array $reps): array
    {
        return $reps === null
            ? ['mode' => 'splits', 'segments' => self::kmSplits($detail)]
            : ['mode' => 'reps', 'by' => self::repsBy($reps), 'segments' => $reps];
    }

    /**
     * `time` when every rep runs within a few seconds of a whole or half minute and the lengths
     * are not all round 100 m; `distance` otherwise, so an ambiguous set reads as distance.
     *
     * @param  list<array{kind: string, metres: int, seconds: int}>  $segments
     */
    private static function repsBy(array $segments): string
    {
        $reps = array_filter($segments, static fn (array $segment): bool => $segment['kind'] === 'rep');
        $timed = array_all($reps, static fn (array $rep): bool => abs($rep['seconds'] - self::TIMED_REP_STEP_SEC * round($rep['seconds'] / self::TIMED_REP_STEP_SEC)) <= self::TIMED_REP_TOLERANCE_SEC);
        $roundLengths = array_all($reps, static function (array $rep): bool {
            $nearest = round($rep['metres'] / 100) * 100;

            return $nearest > 0 && abs($rep['metres'] - $nearest) <= $nearest * self::ROUND_REP_LENGTH_SHARE;
        });

        return $timed && ! $roundLengths ? 'time' : 'distance';
    }

    /**
     * @return list<array{kind: string, metres: int, seconds: int}>|null
     */
    private static function lapReps(?ActivityDetail $detail): ?array
    {
        $laps = array_values(StreamSummary::fromArray($detail->stream_summary ?? [])->laps() ?? []);
        $reps = IntervalDetector::reps(IntervalDetector::lapPaces($laps));
        if ($reps === []) {
            return null;
        }

        $sum = static fn (array $slice): array => [
            array_sum(array_map(static fn (array $lap): float => Numeric::float($lap['distance_m'] ?? 0), $slice)),
            array_sum(array_map(static fn (array $lap): float => Numeric::float($lap['elapsed_sec'] ?? 0), $slice)),
        ];
        $stretches = [];
        $cursor = 0;
        foreach ($reps as $index => $rep) {
            $stretches[] = [$index === 0 ? 'warmup' : 'recovery', ...$sum(array_slice($laps, $cursor, $rep[0] - $cursor))];
            $stretches[] = ['rep', ...$sum(array_slice($laps, $rep[0], count($rep)))];
            $cursor = array_last($rep) + 1;
        }
        $stretches[] = ['cooldown', ...$sum(array_slice($laps, $cursor))];

        return self::segments($stretches);
    }

    /**
     * The blocks the day's judge found in this run's stream, as
     * `start_sec:end_sec:start_m:end_m` spans, with the run around them.
     *
     * @return list<array{kind: string, metres: int, seconds: int}>|null
     */
    private static function streamBlocks(?ActivityDetail $detail, ?PlannedSession $session): ?array
    {
        if (! $detail instanceof ActivityDetail) {
            return null;
        }
        $evidence = $session->intent_evidence ?? [];
        $spans = $evidence['stream_spans'] ?? null;
        if (! is_string($spans) || $spans === '' || ($evidence['stream_activity_id'] ?? null) !== $detail->activity_id) {
            return null;
        }

        $stretches = [];
        $at = [0.0, 0.0];
        foreach (explode(',', $spans) as $index => $span) {
            [$startSec, $endSec, $startM, $endM] = array_map(floatval(...), explode(':', $span) + [0, 0, 0, 0]);
            $stretches[] = [$index === 0 ? 'warmup' : 'recovery', $startM - $at[0], $startSec - $at[1]];
            $stretches[] = ['rep', $endM - $startM, $endSec - $startSec];
            $at = [$endM, $endSec];
        }
        $stretches[] = ['cooldown', (float) ($detail->distance ?? 0) - $at[0], (float) ($detail->elapsed_time ?? 0) - $at[1]];

        return self::segments($stretches);
    }

    private static function daySession(?ActivityDetail $detail, int $userId): ?PlannedSession
    {
        $day = $detail?->start_date_local?->toDateString();

        return $day === null ? null : PlannedSession::query()->where('user_id', $userId)->whereDate('date', $day)->first();
    }

    /**
     * Intervals when the laps show reps or the day's judged run did an interval plan; tempo when it
     * did a tempo plan, with the blocks the day's judge measured on it. A plan names the run only
     * when the judge found it done or this run shows reps.
     *
     * @return array{type: string, blocks: array{count: int, minutes: int}|null}|null
     */
    private static function workout(?ActivityDetail $detail, int $userId, ?PlannedSession $session, bool $lapReps, bool $repsShown): ?array
    {
        $done = $repsShown || in_array($session?->intent_verdict, [IntentVerdict::Hit, IntentVerdict::TooHard], true);
        $planned = $session instanceof PlannedSession && $done && self::isJudgedRun($detail, $userId, $session)
            ? EffectiveSession::settledTypeOf($session)
            : null;
        if ($planned === SessionType::Tempo) {
            return ['type' => 'tempo', 'blocks' => self::tempoBlocks($session->intent_evidence ?? [])];
        }

        return $lapReps || $planned === SessionType::Interval ? ['type' => 'intervals', 'blocks' => null] : null;
    }

    /** The run whose stream the judge measured, or the day's longest when it measured none. */
    private static function isJudgedRun(?ActivityDetail $detail, int $userId, PlannedSession $session): bool
    {
        $measured = ($session->intent_evidence ?? [])['stream_activity_id'] ?? null;

        return $measured === null ? self::isDaysLongest($detail, $userId) : $measured === $detail?->activity_id;
    }

    private static function isDaysLongest(?ActivityDetail $detail, int $userId): bool
    {
        $day = $detail?->start_date_local;
        if ($day === null) {
            return false;
        }
        $longest = ActivityDetail::query()->forUser($userId)->startedOn($day)->max('activity_details.distance');

        return (float) ($detail->distance ?? 0) >= Numeric::float($longest ?? 0);
    }

    /**
     * @param  array<string, int|float|string>  $evidence
     * @return array{count: int, minutes: int}|null
     */
    private static function tempoBlocks(array $evidence): ?array
    {
        if (! is_numeric($evidence['block_pace_sec'] ?? null) || ! is_numeric($evidence['block_minutes'] ?? null)) {
            return null;
        }

        return DayRanLabel::blockSplit($evidence);
    }

    /**
     * @param  list<array{0: string, 1: float, 2: float}>  $stretches  kind, metres, seconds
     * @return list<array{kind: string, metres: int, seconds: int}>
     */
    private static function segments(array $stretches): array
    {
        $segments = [];
        foreach ($stretches as [$kind, $metres, $seconds]) {
            $metres = (int) round($metres);
            $seconds = (int) round($seconds);
            if ($metres > 0 && $seconds > 0) {
                $segments[] = ['kind' => $kind, 'metres' => $metres, 'seconds' => $seconds];
            }
        }

        return $segments;
    }

    /**
     * Every km the stream summary split the run into, then its trailing part km.
     *
     * @return list<array{kind: string, metres: int, seconds: int}>
     */
    private static function kmSplits(?ActivityDetail $detail): array
    {
        $segments = [];
        foreach (self::perKm($detail) as $row) {
            $seconds = Numeric::int($row['elapsed_sec'] ?? 0);
            if ($seconds > 0) {
                $segments[] = ['kind' => 'km', 'metres' => Numeric::int($row['distance_m'] ?? 1000), 'seconds' => $seconds];
            }
        }

        $partial = self::partialKm($detail);
        $pace = $partial === null ? null : PaceFormatter::parse($partial['pace']);
        if ($partial !== null && $pace !== null) {
            $segments[] = ['kind' => 'partial', 'metres' => $partial['distance_m'], 'seconds' => (int) round($pace * $partial['distance_m'] / 1000)];
        }

        return $segments;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function perKm(?ActivityDetail $detail): array
    {
        return array_values(StreamSummary::fromArray($detail->stream_summary ?? [])->perKm() ?? []);
    }

}
