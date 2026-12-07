<?php

declare(strict_types=1);

namespace App\Services\AI\Narrators;

use App\Enums\IntentVerdict;
use App\Enums\Mood;
use App\Enums\SessionType;
use App\Services\Run\Plan\IntentOutcome;

/**
 * Wording that should never reach a stored read: a verdict or field label
 * where the outcome should have been described, or a plan sentence copied
 * where the narrator should have used its own words.
 */
final class OutcomeLabels
{
    private const int COPIED_RUN_WORDS = 8;

    public static function labelIn(string $text): bool
    {
        $values = implode('|', array_map(
            static fn (IntentVerdict $verdict): string => str_replace('_', '[_ ]', $verdict->value),
            IntentVerdict::cases(),
        ));

        return preg_match('/\b[a-z]+_[a-z_]+\b|\bverdicts?\b|\bintent\s+reads?\b|\b(?:intent|verdict)\W{0,3}(?:'.$values.')\b|\b(?:'.$values.')\s+(?:mark|verdict)\b/i', $text) === 1;
    }

    public static function moodLabelIn(string $text): bool
    {
        $names = array_map(static fn (Mood $mood): string => $mood->value, Mood::cases());
        $moods = implode('|', $names);
        $notSessionTypes = implode('|', array_diff($names, array_map(static fn (SessionType $type): string => $type->value, SessionType::cases())));

        return preg_match('/\b(?:(?:called|labell?ed|tagged|marked|rated|logged)\s+(?:it|that|this|the\s+(?:run|day|week|month))(?:\s+as)?\s+(?:a\s+)?|(?:was|were|is|got)\s+(?:called|labell?ed|tagged|marked|rated|logged)\s+(?:as\s+)?(?:a\s+)?)(?:'.$notSessionTypes.')\b|\b(?:labell?ed|tagged|marked|rated|logged)(?:\s+(?:as|and|both|it|easy|moderate|hard|(?:that|this|the)\s+(?:run|day|week|month)))*\s+(?:'.$notSessionTypes.')\b(?!\s+(?:a|an|the|it|your)\b)|\bmood\W{0,3}(?:of\s+)?(?:'.$moods.')\b|\b(?:'.$moods.')\s+mood\b/i', $text) === 1;
    }

    public static function copiedIntentIn(string $text): bool
    {
        $copyable = [];
        foreach (IntentOutcome::sentences() as $sentence) {
            foreach (self::runsOfWords($sentence) as $run) {
                $copyable[$run] = true;
            }
        }

        return array_any(self::runsOfWords($text), static fn (string $run): bool => isset($copyable[$run]));
    }

    /** A rewrite instruction naming what leaked into $field, or null when nothing did. */
    public static function complaint(string $text, string $field, bool $moodNames = false): ?string
    {
        if (self::labelIn($text) || ($moodNames && self::moodLabelIn($text))) {
            return "{$field} names the outcome with a label (a field, verdict or mood name) instead of describing it. "
                ."Rewrite {$field} so it says what the run did in plain words, keeping the same meaning, and change nothing else.";
        }

        if (self::copiedIntentIn($text)) {
            return "{$field} repeats a sentence from the plan's own wording word for word. "
                ."Rewrite {$field} so it says the same thing in your own words, keeping the same meaning, and change nothing else.";
        }

        return null;
    }

    /** @return list<string> */
    private static function runsOfWords(string $text): array
    {
        preg_match_all("/[\\p{L}\\p{N}']+/u", str_replace('’', "'", mb_strtolower($text)), $matches);
        $words = $matches[0];

        $runs = [];
        for ($start = 0; $start + self::COPIED_RUN_WORDS <= count($words); $start++) {
            $runs[] = implode(' ', array_slice($words, $start, self::COPIED_RUN_WORDS));
        }

        return $runs;
    }
}
