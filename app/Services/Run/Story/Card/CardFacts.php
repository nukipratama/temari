<?php

declare(strict_types=1);

namespace App\Services\Run\Story\Card;

use App\Enums\Badge;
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
 * Distance is the app's own 2-decimal reading and the date stamp is the app's
 * own `j M Y`, cased up for the mono labels the styles set them in.
 */
final readonly class CardFacts
{
    private const float SPLITS_MIN_DISTANCE_M = 3_000;

    private const int TIMED_REP_STEP_SEC = 30;

    private const int TIMED_REP_TOLERANCE_SEC = 3;

    private const float ROUND_REP_LENGTH_SHARE = 0.02;

    /**
     * @param  list<string>  $badges  emoji-stripped display names
     * @param  list<float>  $paceProfile  per-km effort, 0 slowest to 1 fastest
     * @param  array{mode: string, by?: string, segments: list<array{kind: string, metres: int, seconds: int}>}|null  $splits
     * @param  array{type: string, blocks: array{count: int, minutes: int}|null}|null  $workout
     */
    public function __construct(
        public RunForm $form,
        public Rarity $rarity,
        public string $kind,
        public string $km,
        public float $distanceKm,
        public string $time,
        public string $pace,
        public ?string $heartRate,
        public ?string $elevation,
        public string $place,
        public string $placeShort,
        public ?string $weather,
        public string $dateLong,
        public string $dateShort,
        public string $clock,
        public array $badges,
        public string $serial,
        public ?string $polyline,
        public ?string $raceName,
        public ?string $raceDistance,
        public array $paceProfile,
        public ?string $flavor = null,
        public ?array $splits = null,
        public ?string $splitsUnavailable = null,
        public ?array $workout = null,
    ) {
    }

    public static function from(RunCard $card, ?string $flavor = null): self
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
            rarity: $card->rarity,
            kind: self::kindLabel($form),
            km: DistanceFormatter::kmString($distance, DistanceFormatter::EXACT) ?? '0.00',
            distanceKm: $distance / 1000,
            time: DurationFormatter::hms($elapsed),
            pace: $secPerKm === null ? '—' : PaceFormatter::format($secPerKm),
            heartRate: $detail?->average_heartrate !== null
                ? (string) (int) round($detail->average_heartrate)
                : null,
            elevation: $detail?->total_elevation_gain !== null
                ? (string) (int) round($detail->total_elevation_gain)
                : null,
            place: $detail->location_name ?? 'no location',
            placeShort: mb_strtoupper(self::firstSegment($detail?->location_name) ?? 'no location'),
            weather: self::weather($detail),
            dateLong: mb_strtoupper($detail?->start_date_local?->format('D j M Y') ?? ''),
            dateShort: $detail?->start_date_local?->format('d.m.y') ?? '',
            clock: $detail?->start_date_local?->format('H:i') ?? '',
            badges: self::badgeNames($card->badges ?? []),
            serial: sprintf('TMR-%04d', Numeric::int($card->getKey())),
            polyline: $polyline,
            raceName: $isRace ? mb_strtoupper(trim($detail->name ?? '') ?: 'race') : null,
            raceDistance: $isRace ? self::raceDistanceLabel($distance) : null,
            paceProfile: self::paceProfile($detail),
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
            'rarity' => $this->rarity->value,
            'kind' => $this->kind,
            'km' => $this->km,
            'distance_km' => $this->distanceKm,
            'time' => $this->time,
            'pace' => $this->pace,
            'heart_rate' => $this->heartRate,
            'elevation' => $this->elevation,
            'place' => $this->place,
            'place_short' => $this->placeShort,
            'weather' => $this->weather,
            'date_long' => $this->dateLong,
            'date_short' => $this->dateShort,
            'clock' => $this->clock,
            'badges' => $this->badges,
            'serial' => $this->serial,
            'polyline' => $this->polyline,
            'race_name' => $this->raceName,
            'race_distance' => $this->raceDistance,
            'pace_profile' => $this->paceProfile,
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

    private static function kindLabel(RunForm $form): string
    {
        return match ($form) {
            RunForm::Easy => 'EASY RUN',
            RunForm::Long => 'LONG RUN',
            RunForm::Race => 'RACE',
            RunForm::Pr => 'PERSONAL RECORD',
            RunForm::NoGps => 'NO GPS',
        };
    }

    /**
     * The names of the known badges among the first three slugs, with their
     * emoji emblem removed.
     *
     * @param  array<int, string>  $slugs
     * @return list<string>
     */
    private static function badgeNames(array $slugs): array
    {
        $names = [];
        foreach (array_slice(array_values($slugs), 0, 3) as $slug) {
            $label = Badge::tryFrom($slug)?->label();
            if ($label === null) {
                continue;
            }
            $names[] = self::stripEmoji($label);
        }

        return $names;
    }

    private static function stripEmoji(string $value): string
    {
        $stripped = preg_replace(
            '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0E}\x{FE0F}\x{200D}]/u',
            '',
            $value,
        ) ?? $value;

        return trim($stripped);
    }

    private static function flavorLine(?string $flavor): ?string
    {
        $line = trim(str_replace('**', '', $flavor ?? ''));

        return $line === '' ? null : $line;
    }

    private static function firstSegment(?string $location): ?string
    {
        if ($location === null) {
            return null;
        }

        $first = trim(explode(',', $location)[0]);

        return $first === '' ? null : $first;
    }

    /** "29°C · WIND 15 KM/H", dropping either half that has no reading. */
    private static function weather(?ActivityDetail $detail): ?string
    {
        if ($detail?->weather_temp_c === null) {
            return null;
        }

        $label = "{$detail->weather_temp_c}°C";
        if ($detail->weather_wind_speed_kmh !== null) {
            $label .= " · wind {$detail->weather_wind_speed_kmh} km/h";
        }

        return $label;
    }

    private static function raceDistanceLabel(float $meters): string
    {
        return match (true) {
            abs($meters - 42_195) < 600 => 'FULL',
            abs($meters - 21_097.5) < 400 => 'HALF',
            abs($meters - 10_000) < 250 => '10K',
            abs($meters - 5_000) < 150 => '5K',
            default => (int) round($meters / 1000).'K',
        };
    }

    /**
     * Per-km effort normalised across the run, so a style can draw the shape of
     * the run itself instead of inventing terrain. Empty below three splits,
     * where a profile would read as noise.
     *
     * @return list<float>
     */
    private static function paceProfile(?ActivityDetail $detail): array
    {
        $seconds = array_values(array_map(
            fn (array $row): int => Numeric::int($row['elapsed_sec'] ?? 0),
            array_filter(self::perKm($detail), fn (array $row): bool => Numeric::int($row['elapsed_sec'] ?? 0) > 0),
        ));
        if (count($seconds) < 3) {
            return [];
        }

        $slowest = max($seconds);
        $fastest = min($seconds);
        $span = $slowest - $fastest;

        return array_map(
            fn (int $value): float => $span === 0 ? 0.5 : round(($slowest - $value) / $span, 3),
            $seconds,
        );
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
     * when the judge found it done or measured its blocks in this run.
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

        $partial = StreamSummary::fromArray($detail->stream_summary ?? [])->partialSplit();
        $metres = Numeric::int($partial['distance_m'] ?? 0);
        $pace = PaceFormatter::parse(is_string($partial['pace'] ?? null) ? $partial['pace'] : '');
        if ($metres > 0 && $pace !== null) {
            $segments[] = ['kind' => 'partial', 'metres' => $metres, 'seconds' => (int) round($pace * $metres / 1000)];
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
