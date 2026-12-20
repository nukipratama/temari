<?php

declare(strict_types=1);

namespace App\Services\AI\Narrators;

use App\Enums\IntentVerdict;
use App\Services\Run\Metrics\PaceFormatter;

/**
 * Whether a post-run story's title, body and caption quote only paces, distances and
 * shares its tools returned, tell the day's stored verdict the same way round,
 * and never call the pacing even over km splits that spread past 4%. See
 * `docs/decisions/the-post-run-speech-is-checked-before-it-is-saved.md`.
 */
final class SpeechFactCheck
{
    private const string PACE = '/\b\d{1,2}:\d{2}(?::\d{2})?\b/';

    private const string DISTANCE = '/\b\d+(?:\.\d+)?(?=\s?km\b)/i';

    private const string SHARE = '/\b\d+(?:\.\d+)?(?=\s?(?:%|percent\b))/i';

    private const string AGAINST_THE_ASK = ' than (?:written|planned|asked|prescribed|the plan|the day asked|the session asked|it asked|the script)\b/i';

    private const string EASIER = '/\b(?:easier|softer|gentler|slower|lighter)'.self::AGAINST_THE_ASK;

    private const float EVEN_SPREAD_LIMIT = 0.04;

    private const string EVEN_PACING = '/\b(?:even(?:ly)?[ -]pac(?:e[ds]?|ing)|paced evenly|even[ -]splits?|(?:almost|nearly|dead|perfectly|pretty|stayed|held) even\b(?! (?:though|if|when|as|then|so|more|less|faster|slower|harder|easier|better|worse)\b))/i';

    private const string NEGATED = '/\b(?:not|never)\b|n[\'\x{2019}]t/iu';

    private const string HARDER = '/\b(?:harder|faster|quicker|heavier)'.self::AGAINST_THE_ASK;

    /**
     * The corrective sentence the model is re-asked with, or null to accept.
     *
     * @param  array<string, mixed>  $facts  each tool's result, keyed by tool name
     */
    public static function complaint(string $speech, array $facts, ?IntentVerdict $verdict): ?string
    {
        $reasons = [];

        $unsourced = array_values(array_diff(self::cited($speech), self::sourced($facts)));
        if ($unsourced !== []) {
            $reasons[] = 'it quotes '.implode(', ', $unsourced).', which no tool returned';
        }

        if (self::turnsAround($speech, $verdict)) {
            $reasons[] = "it sets the run against the plan the other way round from the day's verdict (intent in get_planned_sessions)";
        }

        $spread = self::unevenSplits($speech, $facts);
        if ($spread !== null) {
            $reasons[] = $spread;
        }

        if ($reasons === []) {
            return null;
        }

        return 'Rewrite the title, body and caption: '.implode('; also ', $reasons).'. Quote only paces, distances and percentages '
            .'a tool returned, take how the session went from intent and intent_detail, and change nothing else.';
    }

    /** @return list<string> */
    private static function cited(string $speech): array
    {
        $figures = [];
        foreach ([self::PACE, self::DISTANCE, self::SHARE] as $pattern) {
            preg_match_all($pattern, $speech, $matches);
            foreach ($matches[0] as $match) {
                $figures = [...$figures, ...QuotedFigures::in($match)];
            }
        }

        return array_values(array_unique($figures));
    }

    /**
     * Every figure the tools returned, plus each decimal rounded to the
     * precision a sentence quotes it at and each h:mm:ss clock read as h:mm,
     * on a 12-hour clock too. Each value is read on its own, so a JSON list
     * such as [120,120,120] never reads as one comma-grouped number.
     *
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    private static function sourced(array $facts): array
    {
        $figures = self::figuresIn(json_decode((string) json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), true));

        foreach ($figures as $figure) {
            $parts = explode(':', $figure);
            if (count($parts) === 3) {
                $figures[] = $parts[0].':'.$parts[1];
                if ((int) $parts[0] > 12) {
                    $figures[] = ((int) $parts[0] - 12).':'.$parts[1];
                }
            } elseif (count($parts) === 1) {
                $figures[] = (string) (int) round((float) $figure);
                $figures = [...$figures, ...QuotedFigures::in((string) round((float) $figure, 1))];
            }
        }

        return array_values(array_unique($figures));
    }

    /** @return list<string> */
    private static function figuresIn(mixed $value): array
    {
        return match (true) {
            is_array($value) => array_merge([], ...array_map(self::figuresIn(...), array_values($value))),
            is_string($value) => QuotedFigures::in($value),
            is_int($value), is_float($value) => QuotedFigures::in((string) json_encode($value)),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private static function unevenSplits(string $speech, array $facts): ?string
    {
        if (! self::callsPacingEven($speech)) {
            return null;
        }

        $perKm = data_get($facts, 'get_km_splits.per_km');
        $paces = [];
        foreach (is_array($perKm) ? $perKm : [] as $row) {
            $label = is_array($row) && is_string($row['pace'] ?? null) ? $row['pace'] : '';
            $seconds = PaceFormatter::parse($label);
            if ($seconds !== null) {
                $paces[$label] = $seconds;
            }
        }

        if (count($paces) < 2) {
            return null;
        }

        $fastest = min($paces);

        return (max($paces) - $fastest) / $fastest > self::EVEN_SPREAD_LIMIT
            ? 'pace was not even: km splits ran '.array_search($fastest, $paces, true).' to '.array_search(max($paces), $paces, true)
            : null;
    }

    private static function callsPacingEven(string $speech): bool
    {
        return array_any(preg_split('/[.!?\n]+/', $speech) ?: [], fn ($sentence) => preg_match(self::EVEN_PACING, $sentence) === 1 && preg_match(self::NEGATED, $sentence) !== 1);
    }

    private static function turnsAround(string $speech, ?IntentVerdict $verdict): bool
    {
        $easier = preg_match(self::EASIER, $speech) === 1;
        $harder = preg_match(self::HARDER, $speech) === 1;

        return match ($verdict) {
            IntentVerdict::TooHard => $easier,
            IntentVerdict::Missed => $harder,
            IntentVerdict::Hit => $easier || $harder,
            IntentVerdict::Unknown, null => false,
        };
    }
}
