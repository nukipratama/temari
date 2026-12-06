<?php

declare(strict_types=1);

use App\Services\Run\Ingest\StreamAnalysis;
use Illuminate\Support\Arr;

function streamAnalysis(): StreamAnalysis
{
    return new StreamAnalysis();
}

/** @return array<string, array{lo: int, hi: int}> */
function defaultZones(): array
{
    return [
        'Z1' => ['lo' => 117, 'hi' => 140],
        'Z2' => ['lo' => 140, 'hi' => 156],
        'Z3' => ['lo' => 156, 'hi' => 170],
        'Z4' => ['lo' => 170, 'hi' => 179],
        'Z5' => ['lo' => 179, 'hi' => 999],
    ];
}

/**
 * @param list<int> $paces
 * @param list<int|float|null> $hearts
 * @param list<float> $elevationDifferences
 * @return list<array<string, float|int|null>>
 */
function segmentDriftSplits(array $paces, array $hearts, array $elevationDifferences = []): array
{
    $splits = [];
    foreach ($paces as $index => $pace) {
        $splits[] = [
            'split' => $index + 1,
            'distance' => 1000.0,
            'elapsed_time' => $pace,
            'moving_time' => $pace,
            'average_speed' => 1000 / $pace,
            'average_heartrate' => $hearts[$index] ?? null,
            'elevation_difference' => $elevationDifferences[$index] ?? 0.0,
        ];
    }

    return $splits;
}

it('classifies seconds by HR zone and returns min + pct', function (): void {
    // 600s split across 4 HR bands: 180s @130(Z1), 180s @148(Z2), 180s @162(Z3), 60s @175(Z4).
    $time = [];
    $hr = [];
    for ($t = 0; $t <= 600; $t += 60) {
        $time[] = $t;
        $hr[] = match (true) {
            $t < 180 => 130,
            $t < 360 => 148,
            $t < 540 => 162,
            default => 175,
        };
    }

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'heartrate' => ['data' => $hr]],
        defaultZones(),
        null,
        170,
    );

    expect($summary['time_in_zone_min'])->toBe([
        'Z1' => 3.0, 'Z2' => 3.0, 'Z3' => 3.0, 'Z4' => 1.0, 'Z5' => 0.0,
    ]);
});

it('has gapless HR zones in config so every boundary bpm lands in exactly one zone', function (): void {
    /** @var array<string, array{lo: int, hi: int}> $zones */
    $zones = config('runner.hr_zones');
    $ordered = array_values($zones);

    // Each zone's hi equals the next zone's lo: no gaps, no overlaps.
    for ($i = 0; $i < count($ordered) - 1; $i++) {
        expect($ordered[$i]['hi'])->toBe($ordered[$i + 1]['lo']);
    }

    // Sweep every boundary bpm (each zone's lo) and assert it matches exactly
    // one zone under the inclusive-lo / exclusive-hi rule.
    foreach ($zones as $range) {
        $bpm = $range['lo'];
        $matches = 0;
        foreach ($zones as $z) {
            if ($bpm >= $z['lo'] && $bpm < $z['hi']) {
                $matches++;
            }
        }
        expect($matches)->toBe(1, "bpm {$bpm} should match exactly one zone");
    }
});

it('counts a boundary bpm second into a zone using the real config zones', function (): void {
    // 138 bpm is the Z1.hi / Z2.lo boundary. Under the gapless config it must
    // land in Z2 and contribute its 60s.
    /** @var array<string, array{lo: int, hi: int}> $zones */
    $zones = config('runner.hr_zones');

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => [0, 60, 120]], 'heartrate' => ['data' => [138, 138]]],
        $zones,
        null,
        170,
    );

    expect(data_get($summary, 'time_in_zone_min.Z2'))->toBe(2.0)
        ->and(data_get($summary, 'time_in_zone_pct.Z2'))->toBe(100.0);
});

it('returns no zone summary when streams are missing HR', function (): void {
    $summary = streamAnalysis()->compute(
        ['time' => ['data' => [0, 60, 120]]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('time_in_zone_min');
});

/**
 * One sample a second for $seconds seconds, the heart rate at each second from $heartRate.
 *
 * @param  callable(int): int  $heartRate
 * @param  (callable(int): float)|null  $velocity
 * @return array<string, array{data: list<int|float>}>
 */
function easyCapStreams(int $seconds, callable $heartRate, ?callable $velocity = null): array
{
    $time = range(0, $seconds - 1);
    $streams = ['time' => ['data' => $time], 'heartrate' => ['data' => array_map($heartRate, $time)]];
    if ($velocity !== null) {
        $streams['velocity_smooth'] = ['data' => array_map($velocity, $time)];
    }

    return $streams;
}

it('measures time over the easy cap against the top of zone 2, with a 5 bpm margin', function (int $bpm, int $expected): void {
    expect(streamAnalysis()->easyCapOverage(easyCapStreams(900, static fn (int $t): int => $bpm), defaultZones()))
        ->toBe(['easy_cap_bpm' => 156, 'over_easy_cap_sec' => $expected]);
})->with([
    'inside the margin' => [161, 0],
    'past the margin' => [162, 599],
]);

it('ignores the first five minutes of the recording', function (): void {
    $hotStart = easyCapStreams(900, static fn (int $t): int => $t < 270 ? 175 : 140);

    expect(data_get(streamAnalysis()->easyCapOverage($hotStart, defaultZones()), 'over_easy_cap_sec'))->toBe(0);
});

it('reads a 30-second rolling average, so a short spike does not count', function (): void {
    $spike = easyCapStreams(900, static fn (int $t): int => $t >= 400 && $t < 410 ? 180 : 150);
    $surge = easyCapStreams(900, static fn (int $t): int => $t >= 400 && $t < 460 ? 180 : 150);

    expect(data_get(streamAnalysis()->easyCapOverage($spike, defaultZones()), 'over_easy_cap_sec'))->toBe(0)
        ->and(data_get(streamAnalysis()->easyCapOverage($surge, defaultZones()), 'over_easy_cap_sec'))->toBeGreaterThan(50)->toBeLessThan(70);
});

it('counts only moving time over the cap, and skips implausible samples', function (): void {
    $stopped = easyCapStreams(900, static fn (int $t): int => $t >= 600 && $t < 700 ? 170 : 150, static fn (int $t): float => $t >= 600 && $t < 700 ? 0.0 : 3.0);
    $dropout = easyCapStreams(900, static fn (int $t): int => $t % 2 === 0 ? 0 : 150);

    expect(data_get(streamAnalysis()->easyCapOverage($stopped, defaultZones()), 'over_easy_cap_sec'))->toBeInt()->toBeLessThan(30)
        ->and(data_get(streamAnalysis()->easyCapOverage($dropout, defaultZones()), 'over_easy_cap_sec'))->toBe(0);
});

it('reports no easy-cap figure without a heart-rate stream or a zone 3', function (): void {
    $noHeartRate = ['time' => ['data' => range(0, 899)]];
    $allDropout = easyCapStreams(900, static fn (int $t): int => 0);

    expect(streamAnalysis()->easyCapOverage($noHeartRate, defaultZones()))->toBe([])
        ->and(streamAnalysis()->easyCapOverage($allDropout, defaultZones()))->toBe([])
        ->and(streamAnalysis()->easyCapOverage(easyCapStreams(900, static fn (int $t): int => 170), ['Z1' => ['lo' => 100, 'hi' => 999]]))->toBe([]);
});

it('writes the easy-cap figure into the stream summary', function (): void {
    $summary = streamAnalysis()->compute(easyCapStreams(900, static fn (int $t): int => 170), defaultZones(), null, 170);

    expect($summary)->toMatchArray(['easy_cap_bpm' => 156, 'over_easy_cap_sec' => 599]);
});

it('measures v2 drift inside the steady segment and ignores a fast finish', function (): void {
    $steadyPaces = array_fill(0, 8, 420);
    $steadyHearts = [140, 140, 140, 140, 154, 154, 154, 154];
    $steady = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits($steadyPaces, $steadyHearts),
        170,
    );
    $fastFinish = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits([...$steadyPaces, 360], [...$steadyHearts, 180]),
        170,
    );

    expect($fastFinish['drift_metric_version'])->toBe(2)
        ->and($fastFinish['steady_effort_decoupling_pct'])->toEqualWithDelta($steady['steady_effort_decoupling_pct'], 0.01)
        ->and($fastFinish['steady_effort_hr_drift_bpm'])->toEqualWithDelta($steady['steady_effort_hr_drift_bpm'], 0.01)
        ->and($fastFinish['hr_drift_bpm'])->toBe(40.0)
        ->and($steady['hr_drift_bpm'])->toBe(14.0);
});

it('does not let a stride-like pace surge enter the selected steady segment', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [420, 420, 420, 420, 330, 420, 420, 420, 420],
            [140, 140, 140, 140, 180, 150, 150, 150, 150],
        ),
        170,
    );

    expect($summary['steady_effort_decoupling_pct'])->toBe(0.0)
        ->and($summary['steady_effort_hr_drift_bpm'])->toBe(0.0);
});

it('reads a pace fade at a held heart rate as positive v2 drift', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [420, 420, 420, 420, 420, 450, 450, 450, 450],
            array_fill(0, 9, 150),
        ),
        170,
    );

    expect($summary['steady_effort_decoupling_pct'])->toEqualWithDelta(7.1, 0.1)
        ->and($summary['steady_effort_hr_drift_bpm'])->toBe(0.0);
});

it('withholds v2 drift for interval splits without a comparable steady segment', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [420, 300, 510, 300, 510, 300, 510, 300, 510],
            [140, 150, 145, 155, 145, 160, 150, 165, 155],
        ),
        170,
    );

    expect($summary['drift_metric_version'])->toBe(2)
        ->and($summary['steady_effort_decoupling_pct'])->toBeNull()
        ->and($summary['steady_effort_hr_drift_bpm'])->toBeNull();
});

it('excludes the first ten percent of moving time from a long warm-up', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [300, 300, 600, 600, ...array_fill(0, 8, 600)],
            [120, 125, 140, 140, ...array_fill(0, 8, 154)],
        ),
        170,
    );

    expect($summary['steady_effort_hr_drift_bpm'])->toBe(2.8);
});

it('withholds v2 drift when a short run has less than twenty steady minutes', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits([360, 360, 360], [140, 145, 150]),
        170,
    );

    expect($summary['steady_effort_decoupling_pct'])->toBeNull()
        ->and($summary['steady_effort_hr_drift_bpm'])->toBeNull();
});

it('withholds v2 drift when a steady segment has an HR gap', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            array_fill(0, 7, 420),
            [140, 140, null, 145, 150, 150, 150],
        ),
        170,
    );

    expect($summary['steady_effort_decoupling_pct'])->toBeNull()
        ->and($summary['steady_effort_hr_drift_bpm'])->toBeNull();
});

it('uses the longest segment with complete readings when a longer segment has an HR gap', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [420, 420, 420, 420, 420, 480, 480, 480, 480],
            [140, 140, 140, null, 154, 140, 140, 152, 152],
        ),
        170,
    );

    expect($summary['steady_effort_hr_drift_bpm'])->toBe(12.0)
        ->and($summary['steady_effort_decoupling_pct'])->toBeGreaterThan(0);
});

it('uses grade-adjusted pace to keep an even downhill segment steady', function (): void {
    $summary = streamAnalysis()->compute(
        [],
        defaultZones(),
        segmentDriftSplits(
            [420, 420, 420, 420, 320, 320, 320, 320],
            array_fill(0, 8, 145),
            [0, 0, 0, 0, -50, -50, -50, -50],
        ),
        170,
    );

    expect($summary['steady_effort_decoupling_pct'])->toBeFloat()->toEqualWithDelta(0.0, 0.1)
        ->and($summary['steady_effort_hr_drift_bpm'])->toBe(0.0);
});

it('detects a stop when velocity drops below 0.5 m/s', function (): void {
    $time = [0, 60, 120, 180, 240, 300];
    // 120s stopped between t=120 and t=240.
    $velocity = [2.5, 2.5, 0.0, 0.0, 2.5, 2.5];

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'velocity_smooth' => ['data' => $velocity]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->toMatchArray([
        'stopped_time_sec' => 120,
        'stop_count' => 1,
    ]);
});

// The published figure is grade-adjusted by contract, so the gradient is one of
// the streams the reading is made of rather than an optional refinement. Where
// it is missing the run must not be scored as though the ground were flat — the
// exact reading the grade correction exists to refuse. The positive case with a
// gradient present is asserted further down ("still reports drift on a flat run").
it('publishes no decoupling when the run carries no gradient stream to correct pace with', function (): void {
    $time = [];
    $hr = [];
    $velocity = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 1800 ? 140 : 150;
        $velocity[] = 2.5;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('does not read a heart-rate dropout in the first half as cardiac drift', function (): void {
    // Identical effort throughout, but the strap loses contact for ten minutes
    // early on and Strava ships those samples as 0 bpm. Averaged in, they drag
    // the first half's mean HR down and the run reports a ~40% drift it never
    // ran. The prod week of 2026-09-05 stored 47.1% this way.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = $t >= 300 && $t < 900 ? 0 : 145;
        $velocity[] = 2.5;
        $grade[] = 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary['decoupling_pct'])->toEqualWithDelta(0.0, 0.2);
});

it('weighs a half by the seconds each sample is worth, not by sample count', function (): void {
    // Steady 2.5 m/s throughout except for one crawling sample just above the
    // stop threshold, which stands for two metres of the run. As an arithmetic
    // mean of per-sample s/km it contributes ~1960 s/km against 400, dragging
    // the second half's average pace out by a fifth on its own.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = 145;
        $velocity[] = $t === 2400 ? 0.51 : 2.5;
        $grade[] = 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary['decoupling_pct'])->toEqualWithDelta(0.0, 2.0);
});

it('splits the halves at the time midpoint, not the middle sample', function (): void {
    // The watch samples every second for the first 20 minutes and every 30
    // seconds after, so the middle *index* lands at 11 minutes. HR steps up at
    // the run's real midpoint: split by index most of that step falls in the
    // "first" half and the run reads +1.0% instead of the +7.1% it ran.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 5400; $t += ($t < 1200 ? 1 : 30)) {
        $time[] = $t;
        $hr[] = $t < 2700 ? 140 : 150;
        $velocity[] = 2.5;
        $grade[] = 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($time[(int) (count($time) / 2)])->toBeLessThan(2700)
        ->and($summary['decoupling_pct'])->toEqualWithDelta(7.1, 0.2);
});

it('withholds a decoupling reading no athlete could have produced', function (): void {
    // HR triples across the halves at a held pace. Whatever happened to this
    // run, it is not a fact about aerobic drift, so no number is published.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 1800 ? 60 : 180;
        $velocity[] = 2.5;
        $grade[] = 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('stops reading where the gradient stream stops, rather than calling the rest flat', function (): void {
    // The grade trace covers the first 45 minutes; after that the athlete slows
    // to 2.0 m/s on a climb. Scored as flat ground that slowdown is a 20% drop
    // in the HR/pace ratio the run never earned. The covered window is a steady
    // 45 minutes and reads as one.
    $time = [];
    $hr = [];
    $velocity = [];
    for ($t = 0; $t <= 5400; $t += 30) {
        $time[] = $t;
        $hr[] = 145;
        $velocity[] = $t < 2700 ? 2.5 : 2.0;
    }
    $grade = array_fill(0, 90, 0.0);

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary['decoupling_pct'])->toEqualWithDelta(0.0, 0.2);
});

it('omits decoupling on a run too short to sustain the measurement', function (): void {
    // Ten minutes. Halving that leaves five-minute windows whose HR/pace ratio
    // moves on traffic and terrain, which the narrator then reports as drift.
    $time = [];
    $hr = [];
    $velocity = [];
    for ($t = 0; $t <= 600; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 300 ? 140 : 150;
        $velocity[] = 2.5;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('counts only moving time toward the sustained-effort floor', function (): void {
    // 50 minutes elapsed, but stopped for most of it: a long coffee break must
    // not qualify a short run for the drift metrics.
    $time = [];
    $hr = [];
    $velocity = [];
    for ($t = 0; $t <= 3000; $t += 30) {
        $time[] = $t;
        $hr[] = 145;
        $velocity[] = $t < 600 ? 2.5 : 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('finds the best 5-min pace as fastest sustained window', function (): void {
    // Base 2.5 m/s (6:40/km), 6-min block at 3.5 m/s (4:46/km) midway.
    $time = [];
    $velocity = [];
    for ($t = 0; $t <= 1800; $t += 30) {
        $time[] = $t;
        $velocity[] = ($t >= 600 && $t <= 960) ? 3.5 : 2.5;
    }

    $pace = streamAnalysis()->bestEffortPace($time, $velocity, 300);

    expect($pace)->toBeString()->toBe('4:46');
});

it('returns null best-effort pace when the run is too short', function (): void {
    expect(streamAnalysis()->bestEffortPace([0, 30, 60], [2.5, 2.5, 2.5], 300))->toBeNull();
});

it('keeps best-effort pace at the true 5:33 rate without window inflation', function (array $time): void {
    /** @var list<int> $time */
    $velocity = array_fill(0, count($time), 3.0);

    expect(streamAnalysis()->bestEffortPace($time, $velocity, 300))->toBe('5:33');
})->with([
    'a steady run' => [range(0, 1200, 60)],
    'sparse 120s sampling' => [range(0, 1200, 120)],
    'an 11s mid-run gap (auto-pause)' => [[...range(0, 150), ...range(161, 360)]],
]);

it('credits a best-effort window only the distance the watch recorded across a pause', function (): void {
    // 10 min at 3 m/s, a 200 s pause the watch records no samples for, then 10 min more.
    // velocity_smooth still reads 3 m/s on the sample before the pause.
    $time = [...range(0, 600, 10), ...range(800, 1400, 10)];
    $distance = array_map(fn (int $t): float => 3.0 * ($t <= 600 ? $t : $t - 200), $time);
    $velocity = array_fill(0, count($time), 3.0);

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'velocity_smooth' => ['data' => $velocity], 'distance' => ['data' => $distance]],
        defaultZones(),
        null,
        170,
    );

    expect($summary['best_20min_pace'])->toBe('6:40')
        ->and($summary['best_10min_pace'])->toBe('5:33');
});

it('emits the best_30min_pace window from compute()', function (): void {
    // Steady 3.0 m/s for >30min so the 1800s window qualifies. The key name
    // must match what PrCategory::Best30Min and EstimateThresholdAction read.
    $time = [];
    $velocity = [];
    for ($t = 0; $t <= 2000; $t += 10) {
        $time[] = $t;
        $velocity[] = 3.0;
    }

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'velocity_smooth' => ['data' => $velocity]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->toHaveKey('best_30min_pace')
        ->and($summary['best_30min_pace'])->toBe('5:33');
});

it('computes per-km splits + negative_split + hr drift + cadence drop from splits', function (): void {
    // 53 minutes of moving time, so the sustained-effort metrics stay in play,
    // and a 9% second-half surge, comfortably over the negative-split margin.
    $splits = [
        ['split' => 1, 'distance' => 1000, 'elapsed_time' => 420, 'moving_time' => 420, 'average_speed' => 2.38, 'average_heartrate' => 140, 'average_cadence' => 82],
        ['split' => 2, 'distance' => 1000, 'elapsed_time' => 420, 'moving_time' => 420, 'average_speed' => 2.38, 'average_heartrate' => 142, 'average_cadence' => 82],
        ['split' => 3, 'distance' => 1000, 'elapsed_time' => 420, 'moving_time' => 420, 'average_speed' => 2.38, 'average_heartrate' => 144, 'average_cadence' => 81],
        ['split' => 4, 'distance' => 1000, 'elapsed_time' => 420, 'moving_time' => 420, 'average_speed' => 2.38, 'average_heartrate' => 146, 'average_cadence' => 81],
        ['split' => 5, 'distance' => 1000, 'elapsed_time' => 385, 'moving_time' => 385, 'average_speed' => 2.60, 'average_heartrate' => 150, 'average_cadence' => 80],
        ['split' => 6, 'distance' => 1000, 'elapsed_time' => 385, 'moving_time' => 385, 'average_speed' => 2.60, 'average_heartrate' => 152, 'average_cadence' => 80],
        ['split' => 7, 'distance' => 1000, 'elapsed_time' => 385, 'moving_time' => 385, 'average_speed' => 2.60, 'average_heartrate' => 155, 'average_cadence' => 80],
        ['split' => 8, 'distance' => 1000, 'elapsed_time' => 385, 'moving_time' => 385, 'average_speed' => 2.60, 'average_heartrate' => 158, 'average_cadence' => 80],
    ];

    $summary = streamAnalysis()->compute([], defaultZones(), $splits, 170);

    expect($summary['per_km'])->toHaveCount(8)
        ->and(arrayOf($summary['per_km'])[0])->toMatchArray(['km' => 1, 'pace' => '7:00', 'avg_hr' => 140])
        ->and($summary)->not->toHaveKey('partial_split')
        ->and($summary['negative_split'])->toBeTrue()
        ->and($summary['hr_drift_bpm'])->toBeFloat()->toEqualWithDelta(18.0, 0.01)
        ->and($summary['cadence_drop_spm'])->toBeFloat()->toEqualWithDelta(4.0, 0.01);
});

it('measures pace variability as the spread of kilometre splits, not of the velocity stream', function (): void {
    $splits = [
        ['split' => 1, 'distance' => 1000, 'moving_time' => 473, 'average_speed' => 2.11],
        ['split' => 2, 'distance' => 1000, 'moving_time' => 463, 'average_speed' => 2.16],
        ['split' => 3, 'distance' => 1000, 'moving_time' => 484, 'average_speed' => 2.07],
        ['split' => 4, 'distance' => 1000, 'moving_time' => 477, 'average_speed' => 2.10],
        ['split' => 5, 'distance' => 1000, 'moving_time' => 458, 'average_speed' => 2.18],
    ];

    // Splits spanning 26 seconds: a steady run, nowhere near an "uneven" threshold.
    $summary = streamAnalysis()->compute([], defaultZones(), $splits, 170);

    expect($summary['pace_variability_sec'])->toBeFloat()->toBeLessThan(15.0);
});

it('omits pace variability below two full kilometres', function (): void {
    $splits = [['split' => 1, 'distance' => 1000, 'moving_time' => 420, 'average_speed' => 2.38]];

    expect(streamAnalysis()->compute([], defaultZones(), $splits, 170))
        ->not->toHaveKey('pace_variability_sec');
});

it('omits hr drift on a run too short for drift to mean anything', function (): void {
    // Four kilometres, 27 minutes: the HR gap between the first and last km here
    // is warm-up and terrain, not cardiac drift.
    $splits = [
        ['split' => 1, 'distance' => 1000, 'moving_time' => 420, 'average_speed' => 2.38, 'average_heartrate' => 140],
        ['split' => 2, 'distance' => 1000, 'moving_time' => 410, 'average_speed' => 2.44, 'average_heartrate' => 145],
        ['split' => 3, 'distance' => 1000, 'moving_time' => 400, 'average_speed' => 2.50, 'average_heartrate' => 150],
        ['split' => 4, 'distance' => 1000, 'moving_time' => 390, 'average_speed' => 2.56, 'average_heartrate' => 155],
    ];

    expect(streamAnalysis()->compute([], defaultZones(), $splits, 170))
        ->not->toHaveKey('hr_drift_bpm');
});

it('requires a deliberate surge before calling a run a negative split', function (): void {
    // Second half 5% quicker: real, but inside the band a flat run drifts into.
    $splits = [
        ['split' => 1, 'distance' => 1000, 'moving_time' => 420, 'average_speed' => 2.38],
        ['split' => 2, 'distance' => 1000, 'moving_time' => 410, 'average_speed' => 2.44],
        ['split' => 3, 'distance' => 1000, 'moving_time' => 400, 'average_speed' => 2.50],
        ['split' => 4, 'distance' => 1000, 'moving_time' => 390, 'average_speed' => 2.56],
    ];

    expect(streamAnalysis()->compute([], defaultZones(), $splits, 170)['negative_split'])->toBeFalse();
});

it('emits the trailing sub-km segment as partial_split without touching per_km or aggregates', function (): void {
    $splits = [
        ['split' => 1, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 140, 'average_cadence' => 82],
        ['split' => 2, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 142, 'average_cadence' => 82],
        ['split' => 3, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 145, 'average_cadence' => 81],
        ['split' => 4, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 148, 'average_cadence' => 81],
        ['split' => 5, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 150, 'average_cadence' => 80],
        ['split' => 6, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 152, 'average_cadence' => 80],
        ['split' => 7, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 154, 'average_cadence' => 80],
        ['split' => 8, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78, 'average_heartrate' => 155, 'average_cadence' => 80],
        ['split' => 9, 'distance' => 700, 'elapsed_time' => 252, 'moving_time' => 252, 'average_speed' => 2.78, 'average_heartrate' => 158, 'average_cadence' => 80],
    ];

    $summary = streamAnalysis()->compute([], defaultZones(), $splits, 170);

    // per_km stays full-km only; the partial rides on its own key.
    expect($summary['per_km'])->toHaveCount(8)
        ->and($summary['partial_split'])->toBe([
            'distance_m' => 700,
            'pace' => '6:00',
            'avg_hr' => 158,
            'avg_cadence_spm' => 160,
        ])
        // hr_drift is first→last FULL km (140→155 = 15), unaffected by the partial's 158.
        ->and($summary['hr_drift_bpm'])->toEqualWithDelta(15.0, 0.01);
});

it('drops a sub-100m trailing sliver rather than emitting a partial_split', function (): void {
    $splits = [
        ['split' => 1, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78],
        ['split' => 2, 'distance' => 1000, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.78],
        ['split' => 3, 'distance' => 40, 'elapsed_time' => 14, 'moving_time' => 14, 'average_speed' => 2.78],
    ];

    $summary = streamAnalysis()->compute([], defaultZones(), $splits, 170);

    expect($summary['per_km'])->toHaveCount(2)
        ->and($summary)->not->toHaveKey('partial_split');
});

it('classifies cadence into <165, 165-175, >175 buckets and optimal pct', function (): void {
    $time = [0, 60, 120, 180, 240, 300, 360, 420];
    // Cadence stream is RPM per foot; ×2 → SPM 160/160/170/170/180/180/178.
    $cadence = [80, 80, 85, 85, 90, 90, 89];

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'cadence' => ['data' => $cadence]],
        defaultZones(),
        null,
        170,
    );

    expect($summary['cadence_distribution_pct'])
        ->toMatchArray([
            '<165' => 28.6,
            '165-175' => 28.6,
            '>175' => 42.9,
        ])
        ->and($summary['optimal_cadence_pct'])->toBeFloat();
});

it('returns null best-effort pace when velocity array is shorter than time', function (): void {
    expect(streamAnalysis()->bestEffortPace([0, 30, 60, 90, 120, 150, 180, 210, 240, 270, 300], [2.5, 2.5], 300))
        ->toBeNull();
});

it('returns null best-effort pace when velocity is all zero (no distance covered)', function (): void {
    $time = range(0, 600, 30);
    $velocity = array_fill(0, count($time), 0.0);

    expect(streamAnalysis()->bestEffortPace($time, $velocity, 300))->toBeNull();
});

it('skips zone summary when no second matches any zone band', function (): void {
    $time = [0, 60, 120, 180];
    $hr = [80, 80, 80, 80];
    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'heartrate' => ['data' => $hr]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('time_in_zone_min');
});

it('omits decoupling when every sample is stopped (no moving seconds)', function (): void {
    $time = range(0, 600, 60);
    $hr = array_fill(0, count($time), 150);
    $velocity = array_fill(0, count($time), 0.0);

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('omits decoupling when only one half has moving samples', function (): void {
    $time = range(0, 600, 60);
    $hr = array_fill(0, count($time), 150);
    $velocity = [0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 2.5, 2.5, 2.5, 2.5, 2.5];

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('omits cadence summary when all dt are zero (degenerate time array)', function (): void {
    $time = [0, 0, 0, 0];
    $cadence = [85, 85, 85, 85];

    $summary = streamAnalysis()->compute(
        ['time' => ['data' => $time], 'cadence' => ['data' => $cadence]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('cadence_distribution_pct');
});

// Ascent is deliberately absent: Strava's own total_elevation_gain is the one
// elevation figure the UI and the narration quote, and a second stream-derived
// number disagreed with it by more than 5 m on 40% of real runs.
it('integrates altitude into descent meters without recomputing ascent', function (): void {
    $altitude = [100, 105, 110, 108, 115, 113];
    $summary = streamAnalysis()->compute(
        ['altitude' => ['data' => $altitude]],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->toMatchArray(['descent_m' => 4])
        ->and($summary)->not->toHaveKey('ascent_m');
});

/**
 * 1 Hz 3 km dataset @ 6:00/km. Cadence per-leg: km1=85, km2=88, km3=80 (×2 → 170/176/160).
 *
 * @return array{0: array<string, array{data: list<int|float>}>, 1: list<array<string, mixed>>}
 */
function buildCadenceTestRun(): array
{
    $duration = 1080;
    $speedMs = 1000.0 / 360.0;
    $time = [];
    $distance = [];
    $cadence = [];
    for ($t = 0; $t <= $duration; $t++) {
        $time[] = $t;
        $distance[] = round($t * $speedMs, 2);
        $km = (int) floor(($t * $speedMs) / 1000) + 1;
        $cadence[] = match ($km) {
            1 => 85,
            2 => 88,
            default => 80,
        };
    }

    $splits = [
        ['split' => 1, 'distance' => 1000.0, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.778, 'average_heartrate' => 150],
        ['split' => 2, 'distance' => 1000.0, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.778, 'average_heartrate' => 152],
        ['split' => 3, 'distance' => 1000.0, 'elapsed_time' => 360, 'moving_time' => 360, 'average_speed' => 2.778, 'average_heartrate' => 154],
    ];

    return [[
        'time' => ['data' => $time],
        'distance' => ['data' => $distance],
        'cadence' => ['data' => $cadence],
        'velocity_smooth' => ['data' => array_fill(0, $duration + 1, $speedMs)],
    ], $splits];
}

it('populates per-km avg_cadence_spm from the cadence stream + distance stream', function (): void {
    [$streams, $splits] = buildCadenceTestRun();

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect($summary['per_km'])->toHaveCount(3);
    expect(data_get($summary, 'per_km.0.avg_cadence_spm'))->toBe(170)
        ->and(data_get($summary, 'per_km.1.avg_cadence_spm'))->toBe(176)
        ->and(data_get($summary, 'per_km.2.avg_cadence_spm'))->toBe(160);
});

it('skips per-km cadence when the distance stream is empty', function (): void {
    [$streams, $splits] = buildCadenceTestRun();
    unset($streams['distance']);

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect($summary['per_km'])->toHaveCount(3);
    expect(arrayOf($summary['per_km'])[0])->not->toHaveKey('avg_cadence_spm');
});

it('omits avg_cadence_spm for km buckets with no cadence samples', function (): void {
    [$streams, $splits] = buildCadenceTestRun();
    // Cut the last third → km 3 bucket stays empty.
    $streams['cadence']['data'] = array_slice($streams['cadence']['data'], 0, 720);

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect(arrayOf($summary['per_km'])[0])->toHaveKey('avg_cadence_spm')
        ->and(arrayOf($summary['per_km'])[1])->toHaveKey('avg_cadence_spm')
        ->and(arrayOf($summary['per_km'])[2])->not->toHaveKey('avg_cadence_spm');
});

it('skips per-km cadence when time stream has only one sample', function (): void {
    [$streams, $splits] = buildCadenceTestRun();
    $streams['time']['data'] = [0];
    $streams['distance']['data'] = [0.0];
    $streams['cadence']['data'] = [85];

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect(arrayOf($summary['per_km'])[0])->not->toHaveKey('avg_cadence_spm');
});

it('ignores cadence samples where dt <= 0 (degenerate time array)', function (): void {
    [$streams, $splits] = buildCadenceTestRun();
    $streams['time']['data'] = array_fill(0, 720, 0);
    $streams['distance']['data'] = array_slice($streams['distance']['data'], 0, 720);
    $streams['cadence']['data'] = array_slice($streams['cadence']['data'], 0, 720);

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect(arrayOf($summary['per_km'])[0])->not->toHaveKey('avg_cadence_spm')
        ->and(arrayOf($summary['per_km'])[1])->not->toHaveKey('avg_cadence_spm');
});

it('preserves a pre-existing avg_cadence_spm from splits_metric', function (): void {
    // Splits value wins over the stream-walker fallback.
    [$streams, $splits] = buildCadenceTestRun();
    $splits[0]['average_cadence'] = 100;

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect(data_get($summary, 'per_km.0.avg_cadence_spm'))->toBe(200)
        ->and(data_get($summary, 'per_km.1.avg_cadence_spm'))->toBe(176);
});

function paceToSec(string $pace): int
{
    [$m, $s] = explode(':', $pace);

    return (int) $m * 60 + (int) $s;
}

it('derives max sustained grade over a rolling window and rejects spikes', function (): void {
    // 121s @ 1 Hz: flat for the first minute, ~10% climb for the second, with a
    // single 30% GPS spike that a per-sample max would wrongly surface.
    $time = range(0, 120);
    $velocity = array_fill(0, 121, 2.5);
    $grade = [];
    for ($t = 0; $t <= 120; $t++) {
        $grade[] = $t < 60 ? 0.0 : 10.0;
    }
    $grade[90] = 30.0; // spike

    $summary = streamAnalysis()->compute([
        'time' => ['data' => $time],
        'velocity_smooth' => ['data' => $velocity],
        'grade_smooth' => ['data' => $grade],
    ], defaultZones(), null, 170);

    expect($summary['max_grade_pct'])->toBeGreaterThanOrEqual(9.0)->toBeLessThanOrEqual(13.0)
        ->and($summary['climb_time_pct'])->toBe(50.0);
});

it('grade-adjusts pace faster than raw on a sustained climb', function (): void {
    $time = range(0, 60);
    $velocity = array_fill(0, 61, 2.5); // raw pace 1000/2.5 = 400s = 6:40 /km
    $grade = array_fill(0, 61, 10.0);

    $summary = streamAnalysis()->compute([
        'time' => ['data' => $time],
        'velocity_smooth' => ['data' => $velocity],
        'grade_smooth' => ['data' => $grade],
    ], defaultZones(), null, 170);

    // Uphill effort is worth a faster flat pace, so GAP < raw 400s.
    expect(paceToSec(Arr::string($summary, 'gap_pace')))->toBeLessThan(400)->toBeGreaterThan(180);
});

it('leaves GAP equal to raw pace and grade zero on flat ground', function (): void {
    $time = range(0, 60);
    $velocity = array_fill(0, 61, 2.5);
    $grade = array_fill(0, 61, 0.0);

    $summary = streamAnalysis()->compute([
        'time' => ['data' => $time],
        'velocity_smooth' => ['data' => $velocity],
        'grade_smooth' => ['data' => $grade],
    ], defaultZones(), null, 170);

    expect($summary['gap_pace'])->toBe('6:40')
        ->and($summary['max_grade_pct'])->toBe(0.0)
        ->and($summary['climb_time_pct'])->toBe(0.0);
});

it('omits grade metrics when there is no grade stream', function (): void {
    $summary = streamAnalysis()->compute([
        'time' => ['data' => range(0, 60)],
        'velocity_smooth' => ['data' => array_fill(0, 61, 2.5)],
    ], defaultZones(), null, 170);

    expect($summary)->not->toHaveKey('max_grade_pct')
        ->and($summary)->not->toHaveKey('climb_time_pct')
        ->and($summary)->not->toHaveKey('gap_pace');
});

// Strava streams do not always arrive the same length. Judging "sustained" from
// the full time array while decoupling only analyses the covered window would
// certify 90 minutes and then report a ratio drawn from the first ten.
it('judges sustained effort over the samples decoupling can actually analyse', function (): void {
    $time = [];
    $hr = [];
    for ($t = 0; $t <= 5400; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 2700 ? 140 : 150;
    }
    // Velocity cuts out after ten minutes.
    $velocity = array_fill(0, 21, 2.5);

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct');
});

it('merges the laps-derived per_km rows in place of the splits_metric ones', function (): void {
    // The watch says 7:00 and 7:10 (elapsed); Strava's moving_time says 6:00.
    $laps = [
        ['distance' => 1000.0, 'elapsed_time' => 420, 'average_heartrate' => 150],
        ['distance' => 1000.0, 'elapsed_time' => 430, 'average_heartrate' => 155],
        ['distance' => 400.0, 'elapsed_time' => 170],
    ];
    $splits = [
        ['split' => 1, 'distance' => 1000, 'elapsed_time' => 420, 'moving_time' => 360, 'average_speed' => 2.78],
        ['split' => 2, 'distance' => 1000, 'elapsed_time' => 430, 'moving_time' => 360, 'average_speed' => 2.78],
        ['split' => 3, 'distance' => 400, 'elapsed_time' => 170, 'moving_time' => 144, 'average_speed' => 2.78],
    ];

    $summary = streamAnalysis()->compute([], defaultZones(), $splits, 170, 2400.0, $laps);

    expect($summary['per_km'])->toBe([
        ['km' => 1, 'pace' => '7:00', 'elapsed_sec' => 420, 'distance_m' => 1000, 'avg_hr' => 150],
        ['km' => 2, 'pace' => '7:10', 'elapsed_sec' => 430, 'distance_m' => 1000, 'avg_hr' => 155],
    ])
        // partial_split keeps its own splits_metric basis.
        ->and($summary['partial_split'])->toMatchArray(['distance_m' => 400]);
});

it('emits the raw lap rows alongside per_km', function (): void {
    $laps = [
        ['distance' => 1000.0, 'elapsed_time' => 420],
        ['distance' => 647.0, 'elapsed_time' => 250],
    ];

    $summary = streamAnalysis()->compute([], defaultZones(), null, 170, 1647.0, $laps);

    expect($summary['laps'])->toBe([
        ['lap' => 1, 'distance_m' => 1000, 'elapsed_sec' => 420, 'pace' => '7:00'],
        ['lap' => 2, 'distance_m' => 647, 'elapsed_sec' => 250, 'pace' => '6:26'],
    ]);
});

it('omits the laps key when the activity has none', function (): void {
    expect(streamAnalysis()->compute([], defaultZones(), null, 170))->not->toHaveKey('laps');
});

it('still decorates lap-derived per_km rows with cadence from the stream', function (): void {
    [$streams] = buildCadenceTestRun();
    $laps = [
        ['distance' => 1000.0, 'elapsed_time' => 360],
        ['distance' => 1000.0, 'elapsed_time' => 360],
        ['distance' => 1000.0, 'elapsed_time' => 360],
    ];

    $summary = streamAnalysis()->compute($streams, defaultZones(), null, 170, 3000.0, $laps);

    expect(array_column(arrayOf($summary['per_km']), 'avg_cadence_spm'))->toBe([170, 176, 160]);
});

it('does not read a downhill finish as cardiac drift', function (): void {
    // Identical effort throughout — HR never moves — but the second half runs
    // downhill, so the athlete speeds up for free. Against RAW pace that is a
    // ~31% decoupling reading: "you fell apart". Grade-adjusted, it is the
    // steady run it actually was.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $descending = $t >= 1800;
        $time[] = $t;
        $hr[] = 140;
        // -5% costs ~0.763 of flat, so the same effort carries this much faster.
        $velocity[] = $descending ? 3.277 : 2.5;
        $grade[] = $descending ? -5.0 : 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary['decoupling_pct'])->toEqualWithDelta(0.0, 1.0);
});

it('still reports drift on a flat run, so the grade adjustment is not swallowing the signal', function (): void {
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 1800 ? 140 : 150;
        $velocity[] = 2.5;
        $grade[] = 0.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary['decoupling_pct'])->toEqualWithDelta(7.1, 0.2);
});

it('publishes no heart-rate-against-pace reading at all on genuinely steep terrain', function (): void {
    // A sustained 20% grade is outside the range the Minetti cost curve was
    // fitted for, so the corrected figure would not be trustworthy either.
    $time = [];
    $hr = [];
    $velocity = [];
    $grade = [];
    for ($t = 0; $t <= 3600; $t += 30) {
        $time[] = $t;
        $hr[] = $t < 1800 ? 140 : 150;
        $velocity[] = 2.5;
        $grade[] = 20.0;
    }

    $summary = streamAnalysis()->compute(
        [
            'time' => ['data' => $time],
            'heartrate' => ['data' => $hr],
            'velocity_smooth' => ['data' => $velocity],
            'grade_smooth' => ['data' => $grade],
        ],
        defaultZones(),
        null,
        170,
    );

    expect($summary)->not->toHaveKey('decoupling_pct')
        ->and($summary)->not->toHaveKey('hr_drift_bpm');
});

it('files Z3-or-above seconds by the grade-adjusted pace they were run at', function (): void {
    $streams = easyCapStreams(
        601,
        static fn (int $t): int => $t < 200 ? 150 : 165,
        static fn (int $t): float => $t >= 500 ? 0.0 : ($t >= 400 ? 4.0 : 2.5),
    );
    $streams['grade_smooth'] = ['data' => array_fill(0, 601, 0.0)];

    expect(streamAnalysis()->highHeartRateByPace($streams, defaultZones()))
        ->toBe(['high_hr_sec_by_gap_pace' => [250 => 100, 400 => 200, 1200 => 100]]);
});

it('reads an uphill stretch at the flat pace its effort was worth', function (): void {
    $streams = easyCapStreams(301, static fn (int $t): int => 165, static fn (int $t): float => 2.5);
    $streams['grade_smooth'] = ['data' => array_fill(0, 301, 8.0)];

    $byPace = arrayOf(data_get(streamAnalysis()->highHeartRateByPace($streams, defaultZones()), 'high_hr_sec_by_gap_pace'));

    expect(array_key_first($byPace))->toBeLessThan(400);
});

it('reports no pace breakdown without a velocity stream or a zone 3', function (): void {
    $treadmill = easyCapStreams(300, static fn (int $t): int => 165);
    $paced = easyCapStreams(300, static fn (int $t): int => 165, static fn (int $t): float => 3.0);

    expect(streamAnalysis()->highHeartRateByPace($treadmill, defaultZones()))->toBe([])
        ->and(streamAnalysis()->highHeartRateByPace($paced, ['Z1' => ['lo' => 100, 'hi' => 999]]))->toBe([])
        ->and(streamAnalysis()->compute($paced, defaultZones(), null, 170))->toHaveKey('high_hr_sec_by_gap_pace');
});

it('files each km\'s Z3-or-above seconds by pace, empty for a km that stayed under Z3', function (): void {
    $streams = easyCapStreams(601, static fn (int $t): int => $t < 400 ? 150 : 165, static fn (int $t): float => 2.5);
    $streams['distance'] = ['data' => array_map(static fn (int $t): float => $t * 2.5, range(0, 600))];

    expect(streamAnalysis()->highHeartRateByKm($streams, defaultZones()))
        ->toBe([1 => [], 2 => [400 => 200]]);
});

it('reports no per-km breakdown without a distance stream or a zone 3', function (): void {
    $streams = easyCapStreams(300, static fn (int $t): int => 165, static fn (int $t): float => 3.0);

    expect(streamAnalysis()->highHeartRateByKm($streams, defaultZones()))->toBe([])
        ->and(streamAnalysis()->highHeartRateByKm(
            [...$streams, 'distance' => ['data' => range(0, 299)]],
            ['Z1' => ['lo' => 100, 'hi' => 999]],
        ))->toBe([]);
});

it('carries each km\'s high-heart-rate histogram on its split row', function (): void {
    [$streams, $splits] = buildCadenceTestRun();
    $streams['heartrate'] = ['data' => array_map(static fn (int $t): int => $t < 360 ? 150 : 165, range(0, 1080))];

    $summary = streamAnalysis()->compute($streams, defaultZones(), $splits, 170);

    expect(data_get($summary, 'per_km.0.high_hr_sec_by_gap_pace'))->toBe([])
        ->and(data_get($summary, 'per_km.1.high_hr_sec_by_gap_pace'))->toBe([360 => 360])
        ->and(data_get($summary, 'per_km.2.high_hr_sec_by_gap_pace'))->toBe([360 => 360]);
});
