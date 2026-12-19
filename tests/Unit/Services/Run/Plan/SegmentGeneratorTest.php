<?php

declare(strict_types=1);

use App\Enums\FallOffTilt;
use App\Enums\PaceBand;
use App\Enums\PlanPhase;
use App\Enums\PrescriptionReason;
use App\Enums\SegmentKey;
use App\Enums\SessionType;
use App\Services\Run\Plan\LongRunCap;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\SessionSegment;
use App\Services\Run\Plan\IntensityPrescription;

const PACES = ['easy' => 360, 'marathon' => 300, 'threshold' => 270, 'interval' => 240];

// No race, a race below the marathon-pace threshold, and one at or above it —
// the three inputs `WeekPlanBuilder::isMarathonDistance()` distinguishes.
const RACE_DISTANCES = ['no race' => null, '10K' => 10_000.0, 'marathon' => 42_195.0];

it('keeps a bounded hard dose and turns the rest of the outing into explicit Easy distance', function (): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, 270, PrescriptionReason::ConservativeStart);
    $segments = SegmentGenerator::forPrescription(SessionType::Tempo, PlanPhase::Build, 10.4, PACES, $prescription);

    $hardMinutes = array_sum(array_map(
        fn ($segment): float => $segment->key === SegmentKey::Main ? (float) $segment->minutes : 0.0,
        $segments,
    ));

    expect($hardMinutes)->toBe(20.0)
        ->and(array_column(array_map(fn ($segment): array => $segment->toArray(), $segments), 'key'))->toContain('easy')
        ->and(SegmentGenerator::segmentSumKm($segments))->toBe(10.4);
});

it('builds race-specific Long work as Easy opening, bounded work, and Easy finish', function (): void {
    $prescription = new IntensityPrescription(40, PaceBand::Marathon, 300, PrescriptionReason::Held);
    $segments = SegmentGenerator::forPrescription(SessionType::Long, PlanPhase::Peak, 24.0, PACES, $prescription);

    expect(array_map(fn ($segment): SegmentKey => $segment->key, $segments))->toBe([
        SegmentKey::Easy,
        SegmentKey::Main,
        SegmentKey::Easy,
    ])->and($segments[1]->minutes)->toBe(40.0)
        ->and(SegmentGenerator::segmentSumKm($segments))->toBe(24.0);
});

it('keeps the hard-day shape when VDOT is unavailable without inventing pace or distance', function (): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, null, PrescriptionReason::Held);
    $segments = SegmentGenerator::forPrescription(SessionType::Tempo, PlanPhase::Build, 10.0, null, $prescription);

    expect(array_map(fn ($segment): SegmentKey => $segment->key, $segments))->toContain(SegmentKey::Main, SegmentKey::Easy)
        ->and($segments[1]->minutes)->toBe(10.0)
        ->and($segments[1]->paceSecPerKm)->toBeNull();
});

it('returns no segments for a rest day', function (): void {
    expect(SegmentGenerator::generate(SessionType::Rest, PlanPhase::Base, null, 1, 16.0, 1.0, INF, PACES))->toBe([]);
});

it('returns no core km for a rest day', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Rest, 1, 16.0, 1.0, INF))->toBe(0.0);
});

it('gives an Easy day a single main segment, sized at the week\'s even easy share', function (): void {
    $alone = SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);
    $oneOfThree = SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 3, 16.0, 1.0, INF, PACES);

    expect($alone)->toHaveCount(1)
        ->and($alone[0]->key)->toBe(SegmentKey::Main)
        ->and($alone[0]->paceLabel)->toBe(PaceBand::Easy)
        ->and($alone[0]->zone)->toBe('Z2')
        // 16 * 0.65 = 10.4km at 360 sec/km = 62.4 minutes
        ->and($alone[0]->minutes)->toBe(62.4)
        // 16 * (0.65 + 0.40 * 2) / 3 = 7.7km at 360 sec/km = 46.2 minutes
        ->and($oneOfThree[0]->minutes)->toBe(46.2);
});

it('gives a Long day a single main segment at Easy pace outside a marathon race-pace phase', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Long, PlanPhase::Build, 42_195.0, 1, 16.0, 1.0, INF, PACES);

    expect($segments)->toHaveCount(1)
        ->and($segments[0]->key)->toBe(SegmentKey::Main)
        ->and($segments[0]->paceLabel)->toBe(PaceBand::Easy)
        // 16km at 360 sec/km = 96 minutes
        ->and($segments[0]->minutes)->toBe(96.0);
});

it('switches a Long day to Marathon pace only in Peak/Taper for a marathon-distance race', function (): void {
    $peakMarathon = SegmentGenerator::generate(SessionType::Long, PlanPhase::Peak, 42_195.0, 1, 16.0, 1.0, INF, PACES);
    $peakNonMarathon = SegmentGenerator::generate(SessionType::Long, PlanPhase::Peak, null, 1, 16.0, 1.0, INF, PACES);
    $buildMarathon = SegmentGenerator::generate(SessionType::Long, PlanPhase::Build, 42_195.0, 1, 16.0, 1.0, INF, PACES);

    expect($peakMarathon[0]->paceLabel)->toBe(PaceBand::Marathon)
        ->and($peakNonMarathon[0]->paceLabel)->toBe(PaceBand::Easy)
        ->and($buildMarathon[0]->paceLabel)->toBe(PaceBand::Easy);
});

it('carves a Tempo day\'s fixed 10min warmup out of its distance, leaving the rest at Threshold', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);

    // 16 * 0.65 = 10.4km for the whole outing. The 10min warmup at 360 sec/km
    // shows as 1.7km, leaving 8.7km. Build runs the threshold work as two
    // blocks around a 2min easy recovery.
    expect($segments)->toHaveCount(4)
        ->and($segments[0]->key)->toBe(SegmentKey::Warmup)
        ->and($segments[0]->minutes)->toBe(10.0)
        ->and($segments[0]->paceLabel)->toBe(PaceBand::Easy)
        ->and($segments[0]->km)->toBe(1.7)
        ->and($segments[1]->key)->toBe(SegmentKey::Main)
        ->and($segments[1]->paceLabel)->toBe(PaceBand::Threshold)
        ->and($segments[1]->km)->toBe(4.2)
        ->and($segments[2]->key)->toBe(SegmentKey::Recovery)
        ->and($segments[2]->minutes)->toBe(2.0)
        ->and($segments[2]->paceLabel)->toBe(PaceBand::Easy)
        ->and($segments[3]->key)->toBe(SegmentKey::Main)
        ->and($segments[3]->km)->toBe(4.2);
});

it('progresses a Tempo day from several blocks to one continuous effort', function (): void {
    $blocks = fn (PlanPhase $phase): int => count(array_filter(
        SegmentGenerator::generate(SessionType::Tempo, $phase, null, 1, 16.0, 1.0, INF, PACES),
        fn ($s): bool => $s->key === SegmentKey::Main,
    ));

    expect($blocks(PlanPhase::Base))->toBe(3)
        ->and($blocks(PlanPhase::Build))->toBe(2)
        ->and($blocks(PlanPhase::Peak))->toBe(1)
        ->and($blocks(PlanPhase::Taper))->toBe(2);
});

it('keeps a Tempo day continuous when it is too small to break up', function (): void {
    // At the long-run floor in a reduced week the threshold work barely exists;
    // splitting it three ways would leave nothing in each block.
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Base, null, 1, 3.0, 0.5, INF, PACES);

    expect(array_filter($segments, fn ($s): bool => $s->key === SegmentKey::Recovery))->toBe([])
        ->and($segments)->toHaveCount(2);
});

it('spends the whole prescribed distance and no more, so the card and the run agree', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);

    $km = array_sum(array_map(
        fn ($s): float => $s->minutes * 60 / $s->paceSecPerKm,
        $segments,
    ));

    expect(round($km, 1))->toBe(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 16.0, 1.0, INF));
});

it('never lets the warmup swallow more than half a session too small to hold it', function (): void {
    // A 3km long-run floor in a reduced taper week: the 12min warmup alone
    // would be 2km of a 0.6km day.
    $segments = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Taper, null, 1, 3.0, 0.5, INF, PACES);

    $warmupKm = $segments[0]->minutes * 60 / $segments[0]->paceSecPerKm;
    $dayKm = SegmentGenerator::coreKmFor(SessionType::Interval, 1, 3.0, 0.5, INF);

    expect($segments[0]->key)->toBe(SegmentKey::Warmup)
        ->and($warmupKm)->toBeGreaterThan($dayKm)
        ->and(array_filter($segments, fn ($s): bool => $s->key === SegmentKey::Interval))->not->toBeEmpty();
});

it('switches a Tempo day to Marathon pace only in Peak/Taper for a marathon-distance race', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Taper, 42_195.0, 1, 16.0, 1.0, INF, PACES);

    expect($segments[1]->paceLabel)->toBe(PaceBand::Marathon);
});

it('does not scale a Tempo day\'s warmup when volumeScale changes, only its main set', function (): void {
    $scaled = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES, volumeScale: 1.3);

    // 10.4 * 1.3 = 13.5km outing, less the same fixed 1.7km warmup, and the
    // 11.8km that leaves is split across Build's two threshold blocks.
    expect($scaled[0]->minutes)->toBe(10.0)
        ->and($scaled[0]->km)->toBe(1.7)
        ->and($scaled[1]->km)->toBe(5.7)
        ->and($scaled[3]->km)->toBe(5.8);
});

it('builds an Interval day as a warmup then alternating reps and recoveries, with no cooldown', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);

    // 16 * 0.40 = 6.4km outing, less a 2km warmup = 4.4km for the work. A Build
    // rep is 3min (0.75km at 240 sec/km) and its recovery 2min (0.333km at 360),
    // so round((4.4 + 0.333) / 1.083) = 4 reps and 3 recoveries between them.
    expect($segments[0]->key)->toBe(SegmentKey::Warmup)
        ->and($segments[0]->minutes)->toBe(12.0);

    $body = array_slice($segments, 1);
    $intervalCount = count(array_filter($body, fn ($s) => $s->key === SegmentKey::Interval));
    $recoveryCount = count(array_filter($body, fn ($s) => $s->key === SegmentKey::Recovery));

    expect($intervalCount)->toBe(4)
        ->and($recoveryCount)->toBe(3) // one fewer recovery than reps — the day ends on work
        ->and($body[0]->key)->toBe(SegmentKey::Interval)
        ->and(nonNull(collect($body)->last())->key)->toBe(SegmentKey::Interval)
        ->and($body[0]->minutes)->toBe(3.0)
        ->and($body[0]->paceLabel)->toBe(PaceBand::Interval)
        ->and($body[0]->zone)->toBe('Z5');
});

it('gives Interval days a longer rep and same recovery in Peak than in Build', function (): void {
    $build = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);
    $peak = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Peak, null, 1, 16.0, 1.0, INF, PACES);

    $buildRep = nonNull(array_first(array_filter($build, fn ($s) => $s->key === SegmentKey::Interval)));
    $peakRep = nonNull(array_first(array_filter($peak, fn ($s) => $s->key === SegmentKey::Interval)));

    expect($buildRep->minutes)->toBe(3.0)
        ->and($peakRep->minutes)->toBe(4.0);
});

it('gives Interval days shorter reps and longer recovery in Taper, sharpening rather than grinding', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Taper, null, 1, 16.0, 1.0, INF, PACES);

    $rep = nonNull(array_first(array_filter($segments, fn ($s) => $s->key === SegmentKey::Interval)));
    $recovery = nonNull(array_first(array_filter($segments, fn ($s) => $s->key === SegmentKey::Recovery)));

    expect($rep->minutes)->toBe(2.0)
        ->and($recovery->minutes)->toBe(3.0);
});

it('falls back to a single rep when no VDOT estimate exists to size the work budget', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Build, null, 1, 16.0, 1.0, INF, null);
    $reps = array_values(array_filter($segments, fn ($s) => $s->key === SegmentKey::Interval));

    // Every segment's minutes here comes from a fixed table (warmup/cooldown,
    // and a rep's own length per phase) — none of that needs pace, only the
    // aggregate REP COUNT does (work-budget minutes ÷ rep length), so losing
    // VDOT only collapses the count to a single rep, it doesn't null anyone's
    // minutes. Only the pace each segment would run at goes unknown.
    expect($reps)->toHaveCount(1)
        ->and($reps[0]->minutes)->toBe(3.0)
        ->and($reps[0]->paceSecPerKm)->toBeNull()
        ->and($segments[0]->key)->toBe(SegmentKey::Warmup)
        ->and($segments[0]->minutes)->toBe(12.0)
        ->and($segments[0]->paceSecPerKm)->toBeNull();
});

it('renders a null main-set minutes/pace with no VDOT estimate, keeping fixed warmup/cooldown minutes', function (): void {
    foreach ([SessionType::Easy, SessionType::Long, SessionType::Tempo] as $type) {
        $segments = SegmentGenerator::generate($type, PlanPhase::Build, null, 1, 16.0, 1.0, INF, null);
        foreach ($segments as $segment) {
            expect($segment->paceSecPerKm)->toBeNull();
            if ($segment->key === SegmentKey::Main) {
                expect($segment->minutes)->toBeNull();
            } else {
                expect($segment->minutes)->not->toBeNull();
            }
        }
    }
});

it('coreKmFor stays available with no VDOT estimate at all — it never needs pace', function (): void {
    // The headline distance_km figure (PlanRenderer::dayPayload()) is built
    // from this, deliberately independent of $paces — a brand new user with
    // no PR history yet still sees a real target, same guarantee DistanceBandKm
    // gave before this class existed.
    expect(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 16.0, 1.0, INF))->toBe(10.4);
});

it('rounds a session\'s segment distances so they add up to the figure on the card', function (): void {
    // Every long-run baseline in a realistic range, so a case where the two
    // parts each round the same way past the midpoint can't slip through --
    // and across every phase and race distance, since both reshape the day:
    // the phase decides how many blocks the threshold work is broken into,
    // and a marathon-distance race swaps the band the main set is run at.
    foreach (PlanPhase::cases() as $phase) {
        foreach (RACE_DISTANCES as $label => $raceDistanceM) {
            foreach (range(30, 250) as $tenths) {
                $longRunKm = $tenths / 10;
                $segments = SegmentGenerator::generate(SessionType::Tempo, $phase, $raceDistanceM, 1, $longRunKm, 1.0, INF, PACES);

                $shown = round(array_sum(array_map(fn ($s): float => $s->km ?? throw new InvalidArgumentException('Segment has no km.'), $segments)), 1);
                $headline = SegmentGenerator::coreKmFor(SessionType::Tempo, 1, $longRunKm, 1.0, INF);

                expect($shown)->toBe($headline, "{$phase->value}, {$label}, long_run_km {$longRunKm}");
            }
        }
    }
});

it('reports what an Interval day actually asks for, which its budget cannot always be', function (): void {
    // A whole number of fixed-duration reps rarely lands on an arbitrary
    // kilometre budget: this is quantisation, not a rounding slip, and it is
    // why segmentSumKm() exists rather than the day reporting coreKmFor().
    $paces = ['easy' => 450, 'marathon' => 408, 'threshold' => 378, 'interval' => 354];
    $segments = SegmentGenerator::generate(SessionType::Interval, PlanPhase::Build, null, 1, 9.1, 1.08, INF, $paces);

    $budget = round(SegmentGenerator::coreKmFor(SessionType::Interval, 1, 9.1, 1.08, INF) * 1.0, 1);
    $asked = SegmentGenerator::segmentSumKm($segments);

    expect($asked)->not->toBeNull()
        ->and($asked)->not->toBe($budget)
        ->and(abs($asked - $budget))->toBeLessThan(0.6);
});

it('reports a Tempo and an Easy day at exactly their budget', function (): void {
    foreach (PlanPhase::cases() as $phase) {
        foreach (RACE_DISTANCES as $label => $raceDistanceM) {
            foreach (range(30, 250) as $tenths) {
                $longRunKm = $tenths / 10;

                foreach ([SessionType::Tempo, SessionType::Easy, SessionType::Long] as $type) {
                    $segments = SegmentGenerator::generate($type, $phase, $raceDistanceM, 1, $longRunKm, 1.0, INF, PACES);

                    expect(SegmentGenerator::segmentSumKm($segments))
                        ->toBe(SegmentGenerator::coreKmFor($type, 1, $longRunKm, 1.0, INF), "{$type->value} in {$phase->value}, {$label}, at {$longRunKm}");
                }
            }
        }
    }
});

it('reports no distance at all when no VDOT estimate can size the day', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, null);

    expect(SegmentGenerator::segmentSumKm($segments))->toBeNull()
        ->and(SegmentGenerator::segmentSumKm([]))->toBeNull();
});

it('leaves a bookend\'s distance null when no VDOT estimate can size it', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, null);

    $mainKm = array_sum(array_map(
        fn ($s): float => $s->km ?? 0.0,
        array_filter($segments, fn ($s): bool => $s->key === SegmentKey::Main),
    ));

    expect($segments[0]->key)->toBe(SegmentKey::Warmup)
        ->and($segments[0]->km)->toBeNull()
        // With nothing carved out, the threshold blocks still hold the whole day.
        ->and(round($mainKm, 1))->toBe(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 16.0, 1.0, INF));
});

it('gives a race day one block at the race distance, untouched by the volume multiplier', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 21_097.0, 1, 16.0, 0.5, INF, PACES);

    expect($segments)->toHaveCount(1)
        ->and($segments[0]->key)->toBe(SegmentKey::Main)
        ->and($segments[0]->km)->toBe(21.1);
});

it('races a marathon at marathon pace and anything shorter at threshold', function (): void {
    $marathon = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 42_195.0, 1, 16.0, 1.0, INF, PACES);
    $tenK = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES);

    expect($marathon[0]->paceLabel)->toBe(PaceBand::Marathon)
        ->and($tenK[0]->paceLabel)->toBe(PaceBand::Threshold);
});

it('runs race day at the goal pace rather than at the threshold band', function (): void {
    // A 10K goal of 59:00 is 5:54/km, well slower than this athlete's 4:30/km
    // threshold: the race is run at the goal, not at the training zone.
    $segments = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES, 1.0, 3_540);

    expect($segments[0]->paceSecPerKm)->toBe(354)
        ->and($segments[0]->minutes)->toBe(59.0)
        ->and($segments[0]->paceLabel)->toBe(PaceBand::Threshold);
});

it('falls back to the pace band on a race day with no goal time behind it', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES);

    expect($segments[0]->paceSecPerKm)->toBe(PACES['threshold']);
});

it('sizes a race day from the race rather than the training baseline', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Race, 1, 16.0, 1.0, INF, 10_000.0))->toBe(10.0)
        ->and(SegmentGenerator::coreKmFor(SessionType::Race, 1, 99.0, 2.0, INF, 10_000.0))->toBe(10.0);
});

it('never scales a race by a redistributed week, since the event is the distance it is', function (): void {
    $full = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES, 1.0);
    $scaled = SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES, 0.5);

    expect($scaled[0]->km)->toBe($full[0]->km);
});

it('never redistributes a Long day through its hard ceilings', function (): void {
    $segments = SegmentGenerator::generate(
        SessionType::Long,
        PlanPhase::Build,
        null,
        1,
        20.0,
        1.0,
        15.0,
        PACES,
        volumeScale: 1.35,
        longRunProgressionCapKm: 8.8,
    );

    expect(SegmentGenerator::segmentSumKm($segments))->toBe(8.8);
});

/**
 * Unlike the persisted `planned_sessions.prescribed_km` (a compliance
 * denominator written once by ComplianceScorer), this only ever sums the
 * segments it is handed.
 */
it('sums the segments it is given rather than reading a stored prescription', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Tempo, PlanPhase::Build, null, 1, 16.0, 1.0, INF, PACES);

    expect(SegmentGenerator::segmentSumKm($segments))
        ->toBe(round(array_sum(array_map(fn ($segment): float => $segment->km ?? 0.0, $segments)), 1));
});

it('builds the same session from an already-sized core distance as generate() does from the baseline', function (): void {
    foreach ([SessionType::Easy, SessionType::Long, SessionType::Tempo, SessionType::Interval, SessionType::Rest] as $type) {
        $coreKm = SegmentGenerator::coreKmFor($type, 1, 16.0, 1.2, INF);

        expect(SegmentGenerator::forCoreKm($type, PlanPhase::Peak, 42_195.0, $coreKm, PACES))
            ->toEqual(SegmentGenerator::generate($type, PlanPhase::Peak, 42_195.0, 1, 16.0, 1.2, INF, PACES));
    }

    expect(SegmentGenerator::forCoreKm(SessionType::Race, PlanPhase::Taper, 10_000.0, 10.0, PACES, 3_000))
        ->toEqual(SegmentGenerator::generate(SessionType::Race, PlanPhase::Taper, 10_000.0, 1, 16.0, 1.0, INF, PACES, 1.0, 3_000));
});

it('bounds every running session by the recent single-run cap, not only the long run', function (SessionType $type, int $easyDays): void {
    expect(SegmentGenerator::coreKmFor($type, $easyDays, 20.0, 1.0, INF, longRunProgressionCapKm: 11.0))
        ->toBeLessThanOrEqual(11.0);
})->with([
    'long' => [SessionType::Long, 0],
    'tempo' => [SessionType::Tempo, 0],
    'interval' => [SessionType::Interval, 0],
    'the only easy day' => [SessionType::Easy, 1],
    'one of three easy days' => [SessionType::Easy, 3],
]);

it('lengthens only an endurance-tilted long run, by a tenth', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, INF, fallOffTilt: FallOffTilt::Endurance))->toBe(17.6)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, INF, fallOffTilt: FallOffTilt::Speed))->toBe(16.0)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, INF))->toBe(16.0)
        ->and(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 16.0, 1.0, INF, fallOffTilt: FallOffTilt::Endurance))
        ->toBe(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 16.0, 1.0, INF))
        ->and(SegmentGenerator::coreKmFor(SessionType::Easy, 1, 16.0, 1.0, INF, fallOffTilt: FallOffTilt::Endurance))
        ->toBe(SegmentGenerator::coreKmFor(SessionType::Easy, 1, 16.0, 1.0, INF));
});

it('keeps an endurance-tilted long run under the long-run cap and the progression cap', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, 17.0, fallOffTilt: FallOffTilt::Endurance))->toBe(17.0)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, INF, longRunProgressionCapKm: 16.5, fallOffTilt: FallOffTilt::Endurance))->toBe(16.5)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 1, 16.0, 1.0, 15.0, fallOffTilt: FallOffTilt::Endurance))->toBe(15.0);

    $segments = SegmentGenerator::generate(SessionType::Long, PlanPhase::Build, 10_000.0, 1, 16.0, 1.0, 17.0, PACES, 1.2, fallOffTilt: FallOffTilt::Endurance);

    expect(SegmentGenerator::segmentSumKm($segments))->toBe(17.0);
});

it('writes goal-pace work in the kind\'s own shape rather than the day\'s type', function (SessionType $type, string $kind, SegmentKey $workKey, int $blocks): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, 285, null, ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 285, 'kind' => $kind, 'band' => 'on_track']);
    $work = array_values(array_filter(
        SegmentGenerator::forPrescription($type, PlanPhase::Peak, 11.0, PACES, $prescription),
        static fn ($segment): bool => $segment->paceLabel !== PaceBand::Easy,
    ));

    expect($work)->toHaveCount($blocks)
        ->and(array_unique(array_map(static fn ($segment): string => $segment->key->value, $work)))->toBe([$workKey->value])
        ->and(array_unique(array_map(static fn ($segment): ?int => $segment->paceSecPerKm, $work)))->toBe([285]);
})->with([
    '10K reps on a tempo day' => [SessionType::Tempo, '10k', SegmentKey::Interval, 5],
    'half block on an interval day' => [SessionType::Interval, 'half', SegmentKey::Main, 1],
]);

it('sizes a time trial day as the trial alone and writes it as one block at the aim, like race day', function (SessionType $type): void {
    $context = ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0];
    $trial = new IntensityPrescription(25, PaceBand::Interval, 300, null, $context);
    $km = SegmentGenerator::coreKmFor($type, 1, 18.0, 1.0, 32.0, prescription: $trial);
    $segments = SegmentGenerator::forPrescription($type, PlanPhase::Build, $km, PACES, $trial);

    expect($km)->toBe(5.0)
        ->and(SegmentGenerator::coreKmFor($type, 1, 18.0, 1.0, 32.0))->not->toBe(5.0)
        ->and(array_map(static fn ($segment): array => [$segment->key->value, $segment->km, $segment->paceSecPerKm], $segments))
        ->toBe([['main', 5.0, 300]])
        ->and($segments[0]->minutes)->toBe(25.0)
        ->and(SegmentGenerator::forPrescription($type, PlanPhase::Build, 9.0, PACES, $trial))->toHaveCount(1);
})->with([SessionType::Tempo, SessionType::Interval]);

it('writes a time trial with no aim as one block of the trial distance, with no pace or minutes', function (): void {
    $context = ['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0];
    $segments = SegmentGenerator::forPrescription(SessionType::Interval, PlanPhase::Base, 5.0, null, new IntensityPrescription(30, PaceBand::Interval, null, null, $context));

    expect(array_map(static fn ($segment): array => [$segment->key->value, $segment->km, $segment->paceSecPerKm, $segment->minutes], $segments))
        ->toBe([['main', 5.0, null, null]]);
});

it('closes an ambitious session at its goal pace: the final rep of four or more, otherwise the closing quarter of each block or of the last rep', function (): void {
    $paces = ['easy' => 380, 'marathon' => 320, 'threshold' => 295, 'interval' => 270];
    $half = ['distance_m' => 21_098, 'goal_pace_sec_per_km' => 304, 'kind' => 'half', 'band' => 'ambitious', 'final_pace_sec_per_km' => 299];
    $tenK = ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 306, 'kind' => '10k', 'band' => 'ambitious', 'final_pace_sec_per_km' => 300];
    $work = static fn (PlanPhase $phase, int $minutes, int $pace, array $context, SegmentKey $key): array => array_map(
        static fn (SessionSegment $segment): array => [$segment->minutes, $segment->paceSecPerKm],
        array_values(array_filter(
            SegmentGenerator::forPrescription(SessionType::Tempo, $phase, 16.0, $paces, new IntensityPrescription($minutes, PaceBand::Threshold, $pace, null, $context)),
            static fn (SessionSegment $segment): bool => $segment->key === $key,
        )),
    );

    expect($work(PlanPhase::Build, 30, 304, $half, SegmentKey::Main))->toBe([[11.0, 304], [4.0, 299], [11.0, 304], [4.0, 299]])
        ->and($work(PlanPhase::Peak, 40, 304, $half, SegmentKey::Main))->toBe([[30.0, 304], [10.0, 299]])
        ->and($work(PlanPhase::Peak, 16, 306, $tenK, SegmentKey::Interval))->toBe([[4.0, 306], [4.0, 306], [4.0, 306], [4.0, 300]])
        ->and($work(PlanPhase::Peak, 12, 306, $tenK, SegmentKey::Interval))->toBe([[4.0, 306], [4.0, 306], [3.0, 306], [1.0, 300]]);
});

it('writes goal-pace reps at the rep length their context carries, not the phase table', function (): void {
    $paces = ['easy' => 380, 'marathon' => 320, 'threshold' => 295, 'interval' => 270];
    $context = ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track', 'rep_minutes' => 4];
    $reps = array_values(array_filter(
        SegmentGenerator::forPrescription(SessionType::Interval, PlanPhase::Taper, 10.0, $paces, new IntensityPrescription(12, PaceBand::Threshold, 300, null, $context)),
        static fn (SessionSegment $segment): bool => $segment->key === SegmentKey::Interval,
    ));

    expect(array_map(static fn (SessionSegment $segment): ?float => $segment->minutes, $reps))->toBe([4.0, 4.0, 4.0]);
});

it('writes a fast-finish long run as an easy block then the fast block, with no easy finish', function (): void {
    $paces = ['easy' => 380, 'marathon' => 320, 'threshold' => 295, 'interval' => 270];
    $context = ['kind' => 'fast_finish', 'race_kind' => '10k', 'distance_m' => 10_000];
    $segments = SegmentGenerator::forPrescription(SessionType::Long, PlanPhase::Peak, 20.0, $paces, new IntensityPrescription(20, PaceBand::Threshold, 300, null, $context));
    $tooShort = SegmentGenerator::forPrescription(SessionType::Long, PlanPhase::Peak, 3.0, $paces, new IntensityPrescription(20, PaceBand::Threshold, 300, null, $context));

    expect(array_map(static fn (SessionSegment $segment): array => [$segment->key, $segment->paceSecPerKm, $segment->km], $segments))->toBe([
        [SegmentKey::Easy, 380, 16.0],
        [SegmentKey::Main, 300, 4.0],
    ])
        ->and(array_map(static fn (SessionSegment $segment): PaceBand => $segment->paceLabel, $tooShort))->toBe([PaceBand::Easy]);
});

it('shares a week\'s easy volume evenly, keeping the total the graded split gave', function (int $easyDays): void {
    $each = SegmentGenerator::coreKmFor(SessionType::Easy, $easyDays, 100.0, 1.0, INF);

    expect($each * $easyDays)->toEqualWithDelta(100.0 * (0.65 + 0.40 * ($easyDays - 1)), 0.05 * $easyDays);
})->with([1, 2, 3, 4, 5]);

it('lifts an easy day to the floor in every phase, deload and taper included', function (float $multiplier): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Easy, 2, 6.0, $multiplier, INF, easyFloorKm: 3.9))->toBe(3.9);
})->with(['build' => 1.0, 'deload' => 0.65, 'taper' => 0.4]);

it('leaves an easy day already above the floor at its share', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Easy, 2, 20.0, 1.0, INF, easyFloorKm: 3.9))->toBe(10.5);
});

it('keeps the long run at least a quarter longer than the easy floor', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Long, 0, 3.0, 0.65, INF, easyFloorKm: 3.9))->toBe(4.9);
});

it('lets the long-run cap bound the share but never cut below the floors', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Easy, 1, 6.0, 1.0, 3.475, easyFloorKm: 3.9))->toBe(3.9)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 0, 6.0, 1.0, 3.475, easyFloorKm: 3.9))->toBe(4.9)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 0, 20.0, 1.0, 12.0, easyFloorKm: 3.9))->toBe(12.0);
});

it('lets the progression cap win over both floors', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Easy, 2, 6.0, 1.0, INF, longRunProgressionCapKm: 3.3, easyFloorKm: 3.9))->toBe(3.3)
        ->and(SegmentGenerator::coreKmFor(SessionType::Long, 0, 3.0, 1.0, INF, longRunProgressionCapKm: 4.4, easyFloorKm: 3.9))->toBe(4.4);
});

it('never lifts a quality day to the easy floor', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 4.0, 1.0, INF, easyFloorKm: 3.9))->toBe(2.6)
        ->and(SegmentGenerator::coreKmFor(SessionType::Interval, 1, 4.0, 1.0, INF, easyFloorKm: 3.9))->toBe(1.6);
});

it('gives only easy and long days a floor, the long one a quarter longer', function (): void {
    expect(SegmentGenerator::floorKmFor(SessionType::Easy, 3.62))->toBe(3.7)
        ->and(SegmentGenerator::floorKmFor(SessionType::Long, 3.62))->toBe(4.625)
        ->and(SegmentGenerator::floorKmFor(SessionType::Tempo, 3.62))->toBe(0.0)
        ->and(SegmentGenerator::floorKmFor(SessionType::Easy, null))->toBe(0.0);
});

it('keeps a redistributed long run at its floor above a lower long-run cap', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Long, PlanPhase::Build, null, 0, 6.0, 1.0, 3.475, PACES, 1.2, easyFloorKm: 3.9);

    expect(SegmentGenerator::segmentSumKm($segments))->toBe(4.9)
        ->and(SegmentGenerator::longRunCeilingKm(3.475, 3.9))->toBe(4.875)
        ->and(SegmentGenerator::longRunCeilingKm(12.0, 3.9))->toBe(12.0)
        ->and(SegmentGenerator::longRunCeilingKm(12.0, null))->toBe(12.0);
});

it('sizes the long run from its own baseline and every other day from the level\'s', function (): void {
    $cap = new LongRunCap(20.0, 4.0);
    $km = fn (SessionType $type): float => SegmentGenerator::coreKmFor($type, 2, 10.0, 1.0, $cap);
    $atLevel = fn (SessionType $type): float => SegmentGenerator::coreKmFor($type, 2, 4.0, 1.0, 20.0);

    expect($km(SessionType::Long))->toBe(10.0)
        ->and(array_map($km, [SessionType::Easy, SessionType::Tempo, SessionType::Interval]))->toBe(array_map($atLevel, [SessionType::Easy, SessionType::Tempo, SessionType::Interval]))
        ->and(SegmentGenerator::longRunCeilingKm($cap, null))->toBe(20.0);
});

it('takes a recovery or taper week\'s cut off the 110% cap, never below the long run\'s floor', function (PlanPhase $phase, ?float $easyFloorKm, float $expected): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Long, 0, 20.0, 0.9, INF, longRunProgressionCapKm: 10.0, easyFloorKm: $easyFloorKm, phase: $phase))->toBe($expected);
})->with([
    'build runs the cap' => [PlanPhase::Build, null, 10.0],
    'recovery' => [PlanPhase::Deload, null, 6.5],
    'taper' => [PlanPhase::Taper, null, 8.0],
    'recovery at the floor' => [PlanPhase::Deload, 5.6, 7.0],
    'the floor still under the cap' => [PlanPhase::Deload, 9.0, 10.0],
]);

it('leaves a recovery week\'s long run alone once its own cut is the smaller one', function (): void {
    expect(SegmentGenerator::coreKmFor(SessionType::Long, 0, 10.0, 0.65, INF, longRunProgressionCapKm: 11.0, phase: PlanPhase::Deload))->toBe(6.5);
});

it('cuts only the long run of a recovery week', function (SessionType $type): void {
    $km = fn (?PlanPhase $phase): float => SegmentGenerator::coreKmFor($type, 2, 20.0, 0.9, INF, longRunProgressionCapKm: 10.0, easyFloorKm: 5.0, phase: $phase);

    expect($km(PlanPhase::Deload))->toBe($km(null));
})->with([SessionType::Easy, SessionType::Tempo, SessionType::Interval]);

it('lengthens a quality day to the shortest outing that holds its whole session', function (SessionType $type, PlanPhase $phase, int $minutes, PaceBand $band): void {
    $prescription = new IntensityPrescription($minutes, $band, PACES[$band->value], null);
    $km = SegmentGenerator::coreKmFor($type, 1, 4.0, 1.0, INF, prescription: $prescription, easyFloorKm: 5.0, phase: $phase);
    $hardMinutes = fn (float $km): float => array_sum(array_map(
        static fn (SessionSegment $segment): float => $segment->paceLabel === PaceBand::Easy ? 0.0 : $segment->minutes ?? 0.0,
        SegmentGenerator::forPrescription($type, $phase, $km, PACES, $prescription),
    ));

    expect($km)->toBeGreaterThan(SegmentGenerator::coreKmFor($type, 1, 4.0, 1.0, INF))
        ->and($hardMinutes($km))->toEqualWithDelta($minutes, 0.2)
        ->and(SegmentGenerator::segmentSumKm(SegmentGenerator::forPrescription($type, $phase, $km, PACES, $prescription)))->toBe($km)
        ->and($hardMinutes(round($km - 0.2, 1)))->toBe(0.0);
})->with([
    'base tempo' => [SessionType::Tempo, PlanPhase::Base, 20, PaceBand::Threshold],
    'peak tempo' => [SessionType::Tempo, PlanPhase::Peak, 20, PaceBand::Threshold],
    'build reps' => [SessionType::Interval, PlanPhase::Build, 6, PaceBand::Interval],
    'taper reps' => [SessionType::Interval, PlanPhase::Taper, 4, PaceBand::Interval],
]);

it('keeps a quality day its usual size when that already holds the session, and under the 110% cap when it never can', function (): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, PACES['threshold'], null);
    $km = fn (float $longRunKm, float $capKm): float => SegmentGenerator::coreKmFor(SessionType::Tempo, 1, $longRunKm, 1.0, INF, longRunProgressionCapKm: $capKm, prescription: $prescription, easyFloorKm: 5.0, phase: PlanPhase::Build);

    expect($km(20.0, INF))->toBe(13.0)
        ->and($km(4.0, 4.4))->toBe(4.4);
});

it('sizes a session with no pace of its own at the easy one', function (): void {
    $prescription = new IntensityPrescription(20, PaceBand::Threshold, null, null);

    expect(SegmentGenerator::sessionKm(SessionType::Tempo, PlanPhase::Peak, $prescription, 5.0))->toBe(5.1);
});

it('asks for no session length where there is no quality session to hold', function (SessionType $type, ?IntensityPrescription $prescription, ?float $easyFloorKm): void {
    expect(SegmentGenerator::sessionKm($type, PlanPhase::Build, $prescription, $easyFloorKm))->toBe(0.0);
})->with([
    'no prescription' => [SessionType::Tempo, null, 5.0],
    'eased to easy' => [SessionType::Tempo, new IntensityPrescription(0, null, null, null), 5.0],
    'no known easy pace' => [SessionType::Tempo, new IntensityPrescription(20, PaceBand::Threshold, 270, null), null],
    'a race-pace long run' => [SessionType::Long, new IntensityPrescription(20, PaceBand::Marathon, 300, null), 5.0],
    'a time trial' => [SessionType::Interval, new IntensityPrescription(25, PaceBand::Interval, 300, null, ['kind' => 'time_trial', 'distance_m' => 5_000]), 5.0],
]);
