<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\IntentVerdict;
use App\Services\Run\Ingest\StreamAnalysis;
use App\Services\Run\Metrics\PaceFormatter;

/**
 * A persisted {@see SessionIntentJudge} verdict in plain words, with every
 * comparison already made: a reader is never handed a pace and a limit and
 * left to work out which side of it the run landed on.
 */
final class IntentOutcome
{
    /** The smallest gap between moving and effort-adjusted pace worth naming. */
    public const int EFFORT_ADJUSTED_MIN_GAP_SEC = 5;

    public const string EASY_HIT = 'it stayed at the easy effort the day asked for';

    private const string STEADY = 'steady';

    private const string BLOCK = 'block';

    private const string REPS = 'reps';

    private const string ESTIMATED_ZONES = 'the heart-rate zones behind this are estimated, so it is a rough read';

    private const array ORDINALS = ['first', 'second', 'third', 'fourth', 'fifth', 'sixth'];

    private const array SENTENCE_SAMPLES = [
        [IntentVerdict::Hit, ['ceiling_pace_sec' => 1]],
        [IntentVerdict::Hit, ['ceiling_pace_sec' => 1, 'limit' => 'marathon']],
        [IntentVerdict::Hit, ['block_minutes' => 1]],
        [IntentVerdict::Hit, ['reps_prescribed' => 1]],
        [IntentVerdict::Hit, []],
        [IntentVerdict::Missed, ['reps_prescribed' => 1]],
        [IntentVerdict::Missed, []],
        [IntentVerdict::TooHard, ['ceiling_pace_sec' => 1]],
        [IntentVerdict::TooHard, ['ceiling_pace_sec' => 1, 'limit' => 'marathon']],
        [IntentVerdict::TooHard, ['ceiling_pace_sec' => 1, 'stimulus_family' => 'hard']],
        [IntentVerdict::TooHard, ['ceiling_pace_sec' => 1, 'limit' => 'marathon', 'stimulus_family' => 'hard']],
        [IntentVerdict::TooHard, ['eased_from' => 'tempo', 'original_completed' => 'yes', 'concern' => 'strong']],
        [IntentVerdict::TooHard, ['eased_from' => 'interval', 'original_completed' => 'yes']],
        [IntentVerdict::TooHard, ['eased_from' => 'interval', 'original_completed' => 'excessive']],
        [IntentVerdict::TooHard, ['eased_from' => 'long', 'original_completed' => 'yes']],
        [IntentVerdict::TooHard, ['eased_from' => 'long', 'original_completed' => 'excessive']],
        [IntentVerdict::TooHard, ['eased_from' => 'tempo', 'original_completed' => 'yes']],
        [IntentVerdict::TooHard, ['eased_from' => 'tempo', 'original_completed' => 'excessive']],
        [IntentVerdict::TooHard, ['easy_parts' => 'too_hard']],
        [IntentVerdict::TooHard, ['reps_prescribed' => 1, 'control' => 'excessive']],
        [IntentVerdict::TooHard, ['block_minutes' => 1, 'control' => 'excessive']],
        [IntentVerdict::TooHard, ['block_minutes' => 1, 'control' => 'excessive', 'target_pace_sec' => 300, 'block_paces' => '200,200']],
        [IntentVerdict::TooHard, ['block_minutes' => 1, 'control' => 'excessive', 'target_pace_sec' => 300, 'block_paces' => '200,300,400']],
        [IntentVerdict::Unknown, []],
    ];

    /**
     * The verdict as a clause that stands on its own.
     *
     * @param  array<string, int|float|string>  $evidence
     */
    public static function outcome(IntentVerdict $verdict, array $evidence): string
    {
        $family = self::family($evidence);

        return match ($verdict) {
            IntentVerdict::Hit => match ($family) {
                self::STEADY => self::marathonLimit($evidence)
                    ? 'it held no harder than the marathon effort the day asked for'
                    : self::EASY_HIT,
                self::BLOCK => 'the hard block got done at the effort it asked for',
                self::REPS => 'the reps got done at the effort they asked for',
                default => 'the session did the job it was written for',
            },
            IntentVerdict::Missed => $family === self::REPS
                ? 'the reps never reached the effort they asked for'
                : 'the hard effort the day asked for never showed up',
            IntentVerdict::TooHard => self::tooHardOutcome($family, $evidence)
                ?? 'it ran harder than the '.self::limitName($evidence).' effort the day asked for',
            IntentVerdict::Unknown => "this run's data can't tell how the effort went",
        };
    }

    /**
     * Every clause {@see self::outcome()} can say, for checking that a
     * narrator did not copy one.
     *
     * @return list<string>
     */
    public static function sentences(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $sample): string => self::outcome($sample[0], $sample[1]),
            self::SENTENCE_SAMPLES,
        )));
    }

    /**
     * The numbers behind the verdict as one sentence, or null when the judge
     * recorded none worth saying.
     *
     * @param  array<string, int|float|string>  $evidence
     */
    public static function detail(IntentVerdict $verdict, array $evidence, ?int $ranPaceSec): ?string
    {
        if ($verdict === IntentVerdict::Unknown) {
            return null;
        }
        $detail = isset($evidence['original_completed'])
            ? self::stimulusDetail($evidence)
            : match (self::family($evidence)) {
                self::STEADY => self::steadyDetail($verdict, $evidence, $ranPaceSec),
                self::BLOCK, self::REPS => self::qualityDetail($verdict, $evidence),
                default => null,
            };

        return ($evidence['zones'] ?? null) === 'estimated'
            ? ($detail === null ? '' : "{$detail}; ").self::ESTIMATED_ZONES
            : $detail;
    }

    /**
     * The detail the day card adds under its ran line: a quality day's block
     * and rep figures already sit on that line, so only the zones caveat stays.
     *
     * @param  array<string, int|float|string>  $evidence
     */
    public static function cardDetail(IntentVerdict $verdict, array $evidence, ?int $ranPaceSec): ?string
    {
        if (isset($evidence['original_completed']) || ! in_array(self::family($evidence), [self::BLOCK, self::REPS], true)) {
            return self::detail($verdict, $evidence, $ranPaceSec);
        }

        return ($evidence['zones'] ?? null) === 'estimated' ? self::ESTIMATED_ZONES : null;
    }

    /**
     * The pace the day's card shows, followed by the hill-adjusted pace the
     * judge graded on when the two differ by at least
     * {@see self::EFFORT_ADJUSTED_MIN_GAP_SEC}, or when they fall on opposite
     * sides of $ceilingSec so the moving pace alone would contradict the
     * comparison that follows.
     */
    public static function averaged(int $judgedPaceSec, ?int $ranPaceSec, ?int $ceilingSec = null): string
    {
        if ($ranPaceSec === null) {
            return 'averaged '.self::pace($judgedPaceSec);
        }

        $splitByCeiling = $ceilingSec !== null && ($ranPaceSec >= $ceilingSec) !== ($judgedPaceSec >= $ceilingSec);
        if (abs($judgedPaceSec - $ranPaceSec) < self::EFFORT_ADJUSTED_MIN_GAP_SEC && ! $splitByCeiling) {
            return 'averaged '.self::pace($ranPaceSec);
        }

        return 'averaged '.self::pace($ranPaceSec).'; effort-adjusted for hills that is '.self::pace($judgedPaceSec);
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function steadyDetail(IntentVerdict $verdict, array $evidence, ?int $ranPaceSec): ?string
    {
        if (! is_numeric($evidence['pace_sec'] ?? null) || ! is_numeric($evidence['ceiling_pace_sec'] ?? null)) {
            return null;
        }

        $judged = (int) $evidence['pace_sec'];
        $ceiling = (int) $evidence['ceiling_pace_sec'];
        $overCap = self::overCap($evidence, 'over_cap_minutes');
        $onZoneShare = ($evidence['basis'] ?? null) === 'heart_rate' && isset($evidence['zone'], $evidence['above_zone_pct']);

        return match (true) {
            $overCap !== null && $verdict === IntentVerdict::Hit => self::averaged($judged, $ranPaceSec)
                .", and heart rate kept it easy: only {$overCap}",
            $overCap !== null => self::averaged($judged, $ranPaceSec).", and {$overCap}",
            $onZoneShare && $verdict === IntentVerdict::Hit => self::averaged($judged, $ranPaceSec)
                .', but heart rate kept it '.(self::marathonLimit($evidence) ? 'in range' : 'easy').": only {$evidence['above_zone_pct']}% of the run went above {$evidence['zone']}",
            $onZoneShare => self::averaged($judged, $ranPaceSec)
                .", and {$evidence['above_zone_pct']}% of the run sat above {$evidence['zone']}",
            $verdict === IntentVerdict::TooHard => self::averaged($judged, $ranPaceSec, $ceiling)
                .', quicker than the '.self::limitName($evidence).' limit of '.self::pace($ceiling),
            default => self::averaged($judged, $ranPaceSec),
        };
    }

    /**
     * A too-hard reading that is not simply "quicker than easy": an eased
     * session run as originally written, hard work added to an easy day, or a
     * quality block run well past its target.
     *
     * @param  array<string, int|float|string>  $evidence
     */
    private static function tooHardOutcome(?string $family, array $evidence): ?string
    {
        if (isset($evidence['eased_from'], $evidence['original_completed'])) {
            if (($evidence['concern'] ?? null) === 'strong') {
                return 'the hard session went ahead against advice to rest or go easy after reported pain, illness or severe fatigue';
            }

            [$name, $pronoun] = match ($evidence['eased_from']) {
                'interval' => ['intervals', 'they'],
                'long' => ['long-run block', 'it'],
                default => ['tempo', 'it'],
            };

            return $evidence['original_completed'] === 'excessive'
                ? "{$name} completed well past its target effort, and {$pronoun} exceeded the recovery advice shown"
                : "{$name} completed, though {$pronoun} exceeded the recovery advice shown";
        }

        if (($evidence['easy_parts'] ?? null) === 'too_hard') {
            return 'the easy running around the marathon-pace block went over the heart-rate cap';
        }

        if (($evidence['control'] ?? null) === 'excessive') {
            return match (true) {
                $family === self::REPS => 'the reps ran well past the effort they asked for',
                count(self::blocks($evidence)) > 1 => self::blockByBlock(self::blocks($evidence)),
                default => 'the hard block ran well past the effort it asked for',
            };
        }

        return ($evidence['stimulus_family'] ?? null) === 'hard' && $family === self::STEADY
            ? 'an unplanned hard effort, harder than the '.self::limitName($evidence).' effort the day asked for'
            : null;
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function stimulusDetail(array $evidence): ?string
    {
        if (! is_numeric($evidence['stimulus_minutes'] ?? null) || ! isset($evidence['stimulus_family'])) {
            return null;
        }

        $source = match ($evidence['stimulus_source'] ?? null) {
            'heart_rate' => 'heart rate',
            'laps' => 'laps',
            default => 'pace',
        };

        return 'about '.self::minutes((float) $evidence['stimulus_minutes'])." minutes of {$evidence['stimulus_family']} effort were measured from {$source}";
    }

    /**
     * How long the run sat over its heart-rate cap, worded, or null when the
     * evidence carries no cap reading under $key.
     *
     * @param  array<string, int|float|string>  $evidence
     */
    private static function overCap(array $evidence, string $key): ?string
    {
        if (! is_numeric($evidence[$key] ?? null) || ! is_numeric($evidence['hr_cap_bpm'] ?? null)) {
            return null;
        }

        return self::minutes((float) $evidence[$key]).' min ran more than '.StreamAnalysis::EASY_CAP_MARGIN_BPM.' bpm over the '.(int) $evidence['hr_cap_bpm'].' bpm cap';
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function marathonLimit(array $evidence): bool
    {
        return ($evidence['limit'] ?? null) === 'marathon';
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function limitName(array $evidence): string
    {
        return self::marathonLimit($evidence) ? 'marathon' : 'easy';
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function qualityDetail(IntentVerdict $verdict, array $evidence): ?string
    {
        $target = is_numeric($evidence['target_pace_sec'] ?? null) ? self::pace((int) $evidence['target_pace_sec']) : null;
        $targetName = self::family($evidence) === self::REPS ? 'rep pace' : 'target pace';
        $hit = ($evidence['block_verdict'] ?? $verdict->value) === IntentVerdict::Hit->value;
        $excessive = ($evidence['control'] ?? null) === 'excessive';
        $parts = [];

        $onPace = is_numeric($evidence['block_pace_sec'] ?? null)
            ? (int) $evidence['block_pace_sec'] <= (int) ($evidence['target_pace_sec'] ?? 0) + SessionIntentJudge::PACE_TOLERANCE_SEC
            : $hit && ($evidence['basis'] ?? null) !== 'heart_rate';
        $comparison = match (true) {
            $excessive => "well quicker than the {$target} {$targetName}",
            $onPace => "on the {$target} {$targetName}",
            default => "slower than the {$target} {$targetName}",
        };

        if (is_numeric($evidence['reps_at_pace'] ?? null) && $target !== null) {
            $parts[] = ($excessive
                ? "{$evidence['reps_at_pace']} of {$evidence['reps_prescribed']} reps ran well quicker than the {$target} {$targetName}"
                : ($hit ? '' : 'only ')."{$evidence['reps_at_pace']} of {$evidence['reps_prescribed']} reps landed on the {$target} {$targetName}")
                .(is_numeric($evidence['rep_pace_sec'] ?? null) ? ', averaging '.self::pace((int) $evidence['rep_pace_sec']) : '');
        } elseif (is_numeric($evidence['block_pace_sec'] ?? null) && $target !== null) {
            $blocks = self::blocks($evidence);
            $parts[] = count($blocks) > 1
                ? 'the blocks averaged '.self::pace((int) $evidence['block_pace_sec']).' ('.implode(', ', array_map(static fn (array $block): string => PaceFormatter::format((float) $block['pace']), $blocks))."), {$comparison}"
                : 'the block averaged '.self::pace((int) $evidence['block_pace_sec']).", {$comparison}";
        } elseif (isset($evidence['window']) && is_numeric($evidence['window_pace_sec'] ?? null) && $target !== null) {
            $parts[] = 'best '.self::windowWords((string) $evidence['window']).' stretch averaged '.self::pace((int) $evidence['window_pace_sec']).", {$comparison}";
        }

        if (($evidence['basis'] ?? null) === 'heart_rate' && isset($evidence['zone']) && is_numeric($evidence['zone_minutes'] ?? null)) {
            $minutes = self::minutes((float) $evidence['zone_minutes']);
            $needed = self::minutes(self::minutesNeeded($evidence));
            $parts[] = $hit
                ? "heart rate spent {$minutes} minutes in {$evidence['zone']} or above, enough for the {$needed} minutes asked"
                : "heart rate spent only {$minutes} of the {$needed} minutes asked in {$evidence['zone']} or above";
        }

        $easyParts = self::overCap($evidence, 'easy_over_cap_minutes');
        if ($easyParts !== null) {
            $parts[] = "around the block {$easyParts}";
        }

        return $parts === [] ? null : implode($hit ? ', but ' : ', and ', $parts);
    }

    /**
     * Each measured block's pace beside the target it was run against.
     *
     * @param  array<string, int|float|string>  $evidence
     * @return list<array{pace: int, target: int}>
     */
    private static function blocks(array $evidence): array
    {
        if (! isset($evidence['block_paces']) || ! is_numeric($evidence['target_pace_sec'] ?? null)) {
            return [];
        }

        $paces = array_map(intval(...), explode(',', (string) $evidence['block_paces']));
        $targets = isset($evidence['block_targets']) ? array_map(intval(...), explode(',', (string) $evidence['block_targets'])) : [];

        return array_map(static fn (int $pace, int $index): array => ['pace' => $pace, 'target' => $targets[$index] ?? (int) $evidence['target_pace_sec']], $paces, array_keys($paces));
    }

    /**
     * Which blocks drove a too-hard verdict, in the order they were run.
     *
     * @param  list<array{pace: int, target: int}>  $blocks
     */
    private static function blockByBlock(array $blocks): string
    {
        $groups = [];
        foreach ($blocks as $index => $block) {
            $groups[match (true) {
                $block['pace'] < $block['target'] * (1 - SessionIntentJudge::EXCESSIVE_FRACTION) => 'ran well past the effort it asked for',
                $block['pace'] <= $block['target'] + SessionIntentJudge::PACE_TOLERANCE_SEC => 'held near target',
                default => 'fell short of target pace',
            }][] = $index;
        }

        if (array_keys($groups) === ['ran well past the effort it asked for']) {
            return 'the hard blocks ran well past the effort they asked for';
        }

        $clauses = [];
        foreach ($groups as $words => $indexes) {
            $named = array_map(static fn (int $index): string => self::ORDINALS[$index] ?? 'block '.($index + 1), $indexes);
            $clauses[] = count($named) > 1
                ? 'the '.implode(', ', array_slice($named, 0, -1)).' and '.end($named).' blocks '.str_replace('it asked', 'they asked', $words)
                : 'the '.$named[0].($clauses === [] ? ' block ' : ' ').$words;
        }

        return implode('; ', $clauses);
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function minutesNeeded(array $evidence): float
    {
        return self::family($evidence) === self::REPS
            ? (float) ($evidence['reps_needed'] ?? 0) * (float) ($evidence['rep_minutes'] ?? 0)
            : (float) ($evidence['block_minutes'] ?? 0);
    }

    /** @param  array<string, int|float|string>  $evidence */
    private static function family(array $evidence): ?string
    {
        return match (true) {
            isset($evidence['reps_prescribed']) => self::REPS,
            isset($evidence['block_minutes']) => self::BLOCK,
            isset($evidence['ceiling_pace_sec']) => self::STEADY,
            default => null,
        };
    }

    private static function windowWords(string $window): string
    {
        if (preg_match('/^(\d+)(min|s)$/', $window, $match) !== 1) {
            return $window;
        }

        return $match[1].($match[2] === 'min' ? '-minute' : '-second');
    }

    private static function minutes(float $minutes): string
    {
        return (string) (int) round($minutes);
    }

    private static function pace(int $secPerKm): string
    {
        return PaceFormatter::format((float) $secPerKm).'/km';
    }
}
