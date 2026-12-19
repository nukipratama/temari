<?php

declare(strict_types=1);

use App\Enums\PlanPhase;
use App\Enums\SessionType;
use App\Enums\PaceBand;
use App\Enums\PrescriptionReason;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Plan\IntensityPrescription;
use App\Services\Run\Plan\ReadinessClamp;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\SessionSegment;
use App\Services\Run\Plan\TimeTrial;

const CLAMP_PACES = ['easy' => 360, 'marathon' => 300, 'threshold' => 270, 'interval' => 240];
const CLAMP_BASELINE_KM = 16.0;
const CLAMP_MULTIPLIER = 1.0;

/** @return array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose?: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}}|null */
function applyClamp(SessionType $type, ReadinessCeiling $ceiling): ?array
{
    return ReadinessClamp::apply($type, PlanPhase::Build, null, CLAMP_BASELINE_KM, CLAMP_MULTIPLIER, INF, CLAMP_PACES, $ceiling);
}

it('never clamps anything under the optimistic QualityOk ceiling', function (): void {
    foreach ([SessionType::Rest, SessionType::Easy, SessionType::Long, SessionType::Tempo, SessionType::Interval] as $type) {
        expect(applyClamp($type, ReadinessCeiling::QualityOk))->toBeNull();
    }
});

it('never clamps a rest day, since nothing is more restrictive than rest', function (): void {
    foreach ([ReadinessCeiling::Rest, ReadinessCeiling::EasyOnly, ReadinessCeiling::ModerateOk] as $ceiling) {
        expect(applyClamp(SessionType::Rest, $ceiling))->toBeNull();
    }
});

it('never clamps easy, since it only needs the floor above rest', function (): void {
    foreach ([ReadinessCeiling::EasyOnly, ReadinessCeiling::ModerateOk] as $ceiling) {
        expect(applyClamp(SessionType::Easy, $ceiling))->toBeNull();
    }
});

it('ModerateOk leaves long days alone and reduces a quality day without replacing its type', function (): void {
    expect(applyClamp(SessionType::Long, ReadinessCeiling::ModerateOk))->toBeNull();

    $prescription = new IntensityPrescription(20, PaceBand::Threshold, 270, PrescriptionReason::Held);
    $clamp = nonNull(ReadinessClamp::apply(
        SessionType::Tempo,
        PlanPhase::Build,
        null,
        CLAMP_BASELINE_KM,
        CLAMP_MULTIPLIER,
        INF,
        CLAMP_PACES,
        ReadinessCeiling::ModerateOk,
        reasons: ['demanding_session_within_24h'],
        prescription: $prescription,
    ));
    $hardSegments = array_filter($clamp['segments'], static fn ($segment): bool => $segment->paceLabel !== PaceBand::Easy);

    expect($clamp['session_type'])->toBe(SessionType::Tempo)
        ->and(array_sum(array_map(static fn ($segment): float => $segment->minutes ?? 0.0, $hardSegments)))->toBe(15.0)
        ->and(data_get($clamp, 'quality_dose'))->toMatchArray([
            'hard_minutes' => 15,
            'original_hard_minutes' => 20,
            'pace_band' => 'threshold',
            'pace_sec_per_km' => 270,
        ])
        ->and($clamp['note'])->toContain('demanding session within the last day');
});

/**
 * @param  list<string>  $reasons
 * @return array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string, quality_dose?: array{hard_minutes: int, original_hard_minutes: int, pace_band: string, pace_sec_per_km: int|null}}|null
 */
function applyQualityClamp(IntensityPrescription $prescription, array $reasons, SessionType $type = SessionType::Tempo, ReadinessCeiling $ceiling = ReadinessCeiling::ModerateOk): ?array
{
    return ReadinessClamp::apply($type, PlanPhase::Build, null, CLAMP_BASELINE_KM, CLAMP_MULTIPLIER, INF, CLAMP_PACES, $ceiling, reasons: $reasons, prescription: $prescription);
}

it('eases a time trial to an easy run of the trial distance at ModerateOk', function (array $reasons): void {
    $reasons = array_values(array_map(static fn (mixed $reason): string => is_string($reason) ? $reason : throw new InvalidArgumentException('Reason is not a string.'), $reasons));
    $trial = new TimeTrial(5_000, 1_500);
    $clamp = nonNull(applyQualityClamp($trial->prescription(), $reasons, SessionType::Interval));

    expect($clamp['session_type'])->toBe(SessionType::Easy)
        ->and($clamp['core_km'])->toBe(5.0)
        ->and($clamp)->not->toHaveKey('quality_dose')
        ->and($clamp['segments'][0]->paceLabel)->toBe(PaceBand::Easy);
})->with([
    'ahead of plan' => [['running_ahead_of_plan']],
    'demanding session' => [['demanding_session_within_24h']],
]);

it('falls back to the generic note for a retired reason code from an older snapshot', function (string $reason): void {
    expect(ReadinessClamp::noteFor(SessionType::Interval, ReadinessCeiling::EasyOnly, [$reason]))
        ->toBe(ReadinessClamp::noteFor(SessionType::Interval, ReadinessCeiling::EasyOnly))
        ->and(ReadinessClamp::paceEaseNote([$reason]))->toBe(ReadinessClamp::paceEaseNote());
})->with([
    'pain' => ['concerning_pain_reported'],
    'illness' => ['illness_reported'],
    'severe fatigue' => ['severe_fatigue_or_soreness_reported'],
    'mild sleep' => ['fair_sleep_with_load_support'],
    'stale feedback' => ['stale_recovery_feedback_not_applied'],
]);

it('preserves the event distance and gives a conservative effort note at ModerateOk', function (): void {
    $clamp = nonNull(ReadinessClamp::apply(
        SessionType::Race,
        PlanPhase::Taper,
        10_000,
        CLAMP_BASELINE_KM,
        CLAMP_MULTIPLIER,
        INF,
        CLAMP_PACES,
        ReadinessCeiling::ModerateOk,
        reasons: ['volume_increased_sharply'],
    ));

    expect($clamp['session_type'])->toBe(SessionType::Race)
        ->and($clamp['core_km'])->toBe(10.0)
        ->and(SegmentGenerator::segmentSumKm($clamp['segments']))->toBe(10.0)
        ->and($clamp['note'])->toContain('event distance');
});

it('reports the whole interval repetitions actually offered and falls back when none can be reduced', function (): void {
    foreach ([14 => 9, 3 => 0] as $original => $expected) {
        $clamp = nonNull(ReadinessClamp::apply(
            SessionType::Interval,
            PlanPhase::Build,
            null,
            CLAMP_BASELINE_KM,
            1.0,
            INF,
            CLAMP_PACES,
            ReadinessCeiling::ModerateOk,
            prescription: new IntensityPrescription($original, PaceBand::Interval, 240, null)
        ));
        $minutes = array_sum(array_map(static fn ($segment): float => $segment->paceLabel === PaceBand::Easy ? 0.0 : ($segment->minutes ?? 0.0), $clamp['segments']));
        expect($minutes)->toBe((float) $expected);
        if ($expected > 0) {
            expect(data_get($clamp, 'quality_dose.hard_minutes'))->toBe($expected)
                ->and($clamp['note'])->toContain("{$expected} hard minutes");
        } else {
            expect($clamp['session_type'])->toBe(SessionType::Easy)->and($clamp)->not->toHaveKey('quality_dose');
        }
    }
});

it('EasyOnly scales a long day down to a shorter easy run, sized Medium like a week\'s only Easy day', function (): void {
    $clamp = nonNull(applyClamp(SessionType::Long, ReadinessCeiling::EasyOnly));
    $expectedSegments = SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 1, CLAMP_BASELINE_KM, CLAMP_MULTIPLIER, INF, CLAMP_PACES);

    expect($clamp['session_type'])->toBe(SessionType::Easy)
        ->and($clamp['segments'])->toEqual($expectedSegments);
});

it('never turns a progression-capped Long into a longer Easy run', function (): void {
    $clamp = nonNull(ReadinessClamp::apply(
        SessionType::Long,
        PlanPhase::Build,
        null,
        CLAMP_BASELINE_KM,
        CLAMP_MULTIPLIER,
        INF,
        CLAMP_PACES,
        ReadinessCeiling::EasyOnly,
        longRunProgressionCapKm: 5.0,
    ));

    expect($clamp['core_km'])->toBe(5.0)
        ->and(SegmentGenerator::segmentSumKm($clamp['segments']))->toBe(5.0);
});

it('EasyOnly scales quality work down to a short easy run', function (): void {
    $clamp = nonNull(applyClamp(SessionType::Interval, ReadinessCeiling::EasyOnly));
    $expectedSegments = SegmentGenerator::easyBlock(SegmentGenerator::coreKmFor(SessionType::Interval, 0, CLAMP_BASELINE_KM, CLAMP_MULTIPLIER, INF), CLAMP_PACES);

    expect($clamp['session_type'])->toBe(SessionType::Easy)
        ->and($clamp['segments'])->toEqual($expectedSegments);
});

it('a Long-downgrade is bigger than a Tempo/Interval-downgrade under EasyOnly', function (): void {
    $fromLong = nonNull(applyClamp(SessionType::Long, ReadinessCeiling::EasyOnly));
    $fromTempo = nonNull(applyClamp(SessionType::Tempo, ReadinessCeiling::EasyOnly));

    expect($fromLong['segments'][0]->minutes)->toBeGreaterThan(nonNull($fromTempo['segments'][0]->minutes));
});

it('gives distinct notes for a long-run downgrade versus a quality-work downgrade', function (): void {
    $longNote = nonNull(applyClamp(SessionType::Long, ReadinessCeiling::EasyOnly))['note'];
    $tempoNote = nonNull(applyClamp(SessionType::Tempo, ReadinessCeiling::EasyOnly))['note'];

    expect($longNote)->not->toBe($tempoNote);
});

it('leaves a race alone when readiness is clear', function (): void {
    expect(applyClamp(SessionType::Race, ReadinessCeiling::QualityOk))->toBeNull()
        ->and(ReadinessClamp::downgradeFor(SessionType::Race, ReadinessCeiling::QualityOk))->toBeNull();
});

it('paceEaseApplies only for an Easy day at EasyOnly and a Long day at ModerateOk', function (): void {
    foreach (SessionType::cases() as $type) {
        foreach (ReadinessCeiling::cases() as $ceiling) {
            $expected = ($type === SessionType::Easy && $ceiling === ReadinessCeiling::EasyOnly)
                || ($type === SessionType::Long && $ceiling === ReadinessCeiling::ModerateOk);

            expect(ReadinessClamp::paceEaseApplies($type, $ceiling))
                ->toBe($expected, "{$type->value} under {$ceiling->value}");
        }
    }
});

/** One lever per day: apply() already downgrades every case paceEaseApplies() would otherwise also fire on. */
it('paceEaseApplies never overlaps with a day apply() already clamps', function (): void {
    foreach (SessionType::cases() as $type) {
        foreach (ReadinessCeiling::cases() as $ceiling) {
            if (ReadinessClamp::paceEaseApplies($type, $ceiling)) {
                expect(applyClamp($type, $ceiling))->toBeNull();
            }
        }
    }
});

it('paceEaseNote is a non-empty templated string', function (): void {
    expect(ReadinessClamp::paceEaseNote())->not->toBe('')->toBeString();
});

// noteFor() is the same explanation apply() builds, reached without a segment
// list. The pair only stays honest if every combination agrees, including which
// ones have nothing to explain at all.
it('gives the same note as apply for every session and ceiling', function (): void {
    foreach (SessionType::cases() as $type) {
        foreach (ReadinessCeiling::cases() as $ceiling) {
            expect(ReadinessClamp::noteFor($type, $ceiling))
                ->toBe(applyClamp($type, $ceiling)['note'] ?? null, "{$type->value} under {$ceiling->value}");
        }
    }
});

it('writes the clamp line as a lowercase one-liner for every clamp-reason combination', function (array $reasons, string $expected): void {
    /** @var list<string> $reasons */
    $line = ReadinessClamp::clampLine(SessionType::Tempo, SessionType::Easy, $reasons);

    expect($line)->toBe($expected)
        ->and($line)->toBe(mb_strtolower($line))
        ->and(preg_match('/[.!?]\s+\S/', $line))->toBe(0);
})->with([
    'ran today' => [['already_ran_today'], 'easy today, replacing tempo because you already ran today.'],
    'demanding session' => [['demanding_session_within_24h'], 'easy today, replacing tempo because you had a demanding session within 24h.'],
    'ran today and demanding session' => [['already_ran_today', 'demanding_session_within_24h'], 'easy today, replacing tempo because you already ran today and had a demanding session within 24h.'],
    'order follows the clause table, not the input' => [['demanding_session_within_24h', 'already_ran_today'], 'easy today, replacing tempo because you already ran today and had a demanding session within 24h.'],
    'closely spaced sessions' => [['closely_spaced_demanding_sessions'], 'easy today, replacing tempo because you had hard sessions close together.'],
    'load above range' => [['weekly_load_above_personal_range'], 'easy today, replacing tempo because you have a training load above your usual range.'],
    'fatigued form' => [['training_form_fatigued'], 'easy today, replacing tempo because you are showing fatigue.'],
    'uniform load' => [['high_training_monotony'], 'easy today, replacing tempo because you have had an unusually uniform load.'],
    'sharp volume ramp' => [['volume_increased_sharply'], 'easy today, replacing tempo because you have ramped your volume sharply.'],
    'ahead of plan' => [['running_ahead_of_plan'], "easy today, replacing tempo because you have run well past this week's plan."],
    'three reasons' => [['already_ran_today', 'demanding_session_within_24h', 'running_ahead_of_plan'], "easy today, replacing tempo because you already ran today, had a demanding session within 24h and have run well past this week's plan."],
    'no known reason' => [[], 'easy today, replacing tempo.'],
    'a reason with no clamp effect' => [['conflicting_form_signals'], 'easy today, replacing tempo.'],
]);

it('names the replaced session in the clamp line', function (SessionType $original, string $expected): void {
    expect(ReadinessClamp::clampLine($original, SessionType::Easy, ['already_ran_today']))->toBe($expected);
})->with([
    'interval' => [SessionType::Interval, 'easy today, replacing interval because you already ran today.'],
    'long' => [SessionType::Long, 'easy today, replacing long because you already ran today.'],
    'race' => [SessionType::Race, 'easy today, replacing race because you already ran today.'],
]);

it('keeps a lengthened quality day\'s distance at ModerateOk and cuts only its hard minutes', function (): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, 270, null);
    $clamp = nonNull(ReadinessClamp::apply(SessionType::Tempo, PlanPhase::Build, null, 4.0, 1.0, INF, CLAMP_PACES, ReadinessCeiling::ModerateOk, 8.0, prescription: $prescription, easyFloorKm: 5.0));

    expect($clamp['session_type'])->toBe(SessionType::Tempo)
        ->and($clamp['core_km'])->toBe(SegmentGenerator::coreKmFor(SessionType::Tempo, 0, 4.0, 1.0, INF, null, 8.0, prescription: $prescription, easyFloorKm: 5.0, phase: PlanPhase::Build))
        ->and($clamp['core_km'])->toBeGreaterThan(2.6)
        ->and(data_get($clamp, 'quality_dose.hard_minutes'))->toBe(15);
});

it('never lets an eased quality day past the 110% cap', function (): void {
    $clamp = nonNull(ReadinessClamp::apply(SessionType::Tempo, PlanPhase::Build, null, 20.0, 1.0, INF, CLAMP_PACES, ReadinessCeiling::ModerateOk, 9.0, prescription: new IntensityPrescription(20, PaceBand::Threshold, 270, null), easyFloorKm: 5.0));

    expect($clamp['core_km'])->toBe(9.0);
});

it('never lets a quality day eased at EasyOnly past the 110% cap', function (SessionType $type): void {
    $clamp = nonNull(ReadinessClamp::apply($type, PlanPhase::Build, null, 20.0, 1.0, INF, CLAMP_PACES, ReadinessCeiling::EasyOnly, 5.0, prescription: new IntensityPrescription(20, PaceBand::Threshold, 270, null), easyFloorKm: 5.0));

    expect($clamp['core_km'])->toBe(5.0)
        ->and(SegmentGenerator::segmentSumKm($clamp['segments']))->toBe(5.0);
})->with([SessionType::Tempo, SessionType::Interval]);

it('never lets a quality day eased at ModerateOk without a stored prescription past the 110% cap', function (SessionType $type): void {
    $clamp = nonNull(ReadinessClamp::apply($type, PlanPhase::Build, null, 20.0, 1.0, INF, CLAMP_PACES, ReadinessCeiling::ModerateOk, 5.0));

    expect($clamp['session_type'])->toBe(SessionType::Easy)
        ->and($clamp['core_km'])->toBe(5.0)
        ->and(SegmentGenerator::segmentSumKm($clamp['segments']))->toBe(5.0);
})->with([SessionType::Tempo, SessionType::Interval]);
