<?php

declare(strict_types=1);

use App\Enums\Effort;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\PlannedSession;
use App\Models\RunCard;
use App\Models\User;
use App\Services\Run\Story\Card\CardFacts;
use App\Services\Run\Story\Card\RunForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $detailAttrs
 * @param  array<string, mixed>  $cardAttrs
 */
function factsFor(array $detailAttrs = [], array $cardAttrs = [], ?string $flavor = null, int $userId = 1, Effort $effort = Effort::Easy): CardFacts
{
    $detail = ActivityDetail::factory()->make(array_merge([
        'activity_id' => 1,
        'distance' => 5_284.0,
        'elapsed_time' => 1_938,
        'average_heartrate' => 141.6,
        'total_elevation_gain' => 18.4,
        'summary_polyline' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@',
        'location_name' => 'Senayan, Jakarta Pusat, Indonesia',
        'start_date_local' => Carbon::parse('2026-09-13 05:41:00'),
        'weather_temp_c' => 29,
        'weather_wind_speed_kmh' => 8,
        'workout_type' => 0,
        'stream_summary' => null,
    ], $detailAttrs));

    $activity = Activity::factory()->make(['id' => 1, 'user_id' => $userId]);
    $activity->setRelation('detail', $detail);

    $card = RunCard::factory()->make(array_merge([
        'activity_id' => 1,
        'rarity' => 'common',
        'badges' => [],
        'pr_set' => false,
    ], $cardAttrs));
    $card->id = 418;
    $card->setRelation('activity', $activity);

    return CardFacts::from($card, $effort, $flavor);
}

it('reads distance at the one decimal the rest of the app prints', function (): void {
    expect(factsFor()->km)->toBe('5.3');
});

it('stamps the day in lowercase with no year, and the start clock beside it', function (): void {
    expect(factsFor()->date)->toBe('sun 13 sep')
        ->and(factsFor()->clock)->toBe('05:41');
});

it('ships the effort the run page paints its hero with', function (): void {
    expect(factsFor(effort: Effort::Steady)->toArray()['effort'])->toBe('steady');
});

it('marks a new best apart from the form, so a race that set one still says so', function (): void {
    expect(factsFor()->newBest)->toBeFalse()
        ->and(factsFor([], ['pr_set' => true])->toArray()['new_best'])->toBeTrue()
        ->and(factsFor(['workout_type' => 1], ['pr_set' => true])->newBest)->toBeTrue();
});

it('names the run without claiming an easy day the effort does not show', function (array $detail, Effort $effort, bool $prSet, string $kind): void {
    expect(factsFor($detail, ['pr_set' => $prSet], effort: $effort)->kind)->toBe($kind);
})->with([
    'easy' => [[], Effort::Easy, false, 'easy run'],
    'hard, no workout found' => [[], Effort::Hard, false, 'run'],
    'unknown' => [[], Effort::Unknown, false, 'run'],
    'long' => [['distance' => 18_400.0], Effort::Steady, false, 'long run'],
    'a long record' => [['distance' => 18_400.0], Effort::Steady, true, 'long run'],
    'race' => [['workout_type' => 1], Effort::Hard, false, 'race day'],
    'no gps' => [['summary_polyline' => null], Effort::Easy, false, 'easy run'],
]);

it('resolves the run form, race first and easy last', function (): void {
    expect(factsFor()->form)->toBe(RunForm::Easy)
        ->and(factsFor(['distance' => 18_400.0])->form)->toBe(RunForm::Long)
        ->and(factsFor([], ['pr_set' => true])->form)->toBe(RunForm::Pr)
        ->and(factsFor(['workout_type' => 1])->form)->toBe(RunForm::Race)
        ->and(factsFor(['summary_polyline' => null])->form)->toBe(RunForm::NoGps)
        // A race keeps its own form even when it also set a PR and ran long.
        ->and(factsFor(['workout_type' => 1, 'distance' => 18_400.0], ['pr_set' => true])->form)
        ->toBe(RunForm::Race);
});

it('separates having a route from the run\'s form', function (): void {
    // A long run whose GPS dropped still composes as a long run, but has no trace.
    $facts = factsFor(['distance' => 18_400.0, 'summary_polyline' => null]);

    expect($facts->form)->toBe(RunForm::Long)
        ->and($facts->polyline)->toBeNull();
});

it('carries every optional fact, since the chips that hide them live in the browser', function (): void {
    $facts = factsFor();

    expect($facts->heartRate)->toBe('142')
        ->and($facts->elevation)->toBe('18')
        ->and($facts->weather)->toBe('29°C');
});

it('ships no badges: no print reads them', function (): void {
    expect(factsFor([], ['badges' => ['climber']])->toArray())->not->toHaveKey('badges');
});

it('ships the whole print as one payload the client can draw without a round trip', function (): void {
    $payload = factsFor()->toArray();

    expect($payload['form'])->toBe('easy')
        ->and($payload['rarity'])->toBe('common')
        ->and($payload['km'])->toBe('5.3')
        ->and($payload['time'])->toBe('32:18')
        ->and($payload['pace'])->toBe('6:07')
        ->and($payload['heart_rate'])->toBe('142')
        ->and($payload['elevation'])->toBe('18')
        ->and($payload['place'])->toBe('Senayan, Jakarta Pusat, Indonesia')
        ->and($payload['date'])->toBe('sun 13 sep')
        ->and($payload['serial'])->toBe('TMR-0418')
        ->and($payload['polyline'])->not->toBeNull();
});

it('names a race the way the athlete wrote it', function (): void {
    expect(factsFor(['workout_type' => 1, 'name' => ' Jakarta City 10K '])->raceName)->toBe('Jakarta City 10K')
        ->and(factsFor(['workout_type' => 1, 'name' => ''])->raceName)->toBe('race')
        ->and(factsFor(['name' => 'Morning Run'])->raceName)->toBeNull();
});

it('ships the paces the run page draws its ring from, with the last part km apart', function (): void {
    $summary = [
        'per_km' => [['km' => 1, 'pace' => '6:40'], ['km' => 2, 'pace' => '5:00']],
        'partial_split' => ['distance_m' => 284, 'pace' => '5:50', 'avg_hr' => 150],
    ];
    $facts = factsFor(['stream_summary' => $summary]);

    expect($facts->toArray()['km_paces'])->toBe(['6:40', '5:00'])
        ->and($facts->toArray()['partial_km'])->toBe(['distance_m' => 284, 'pace' => '5:50'])
        ->and(factsFor()->kmPaces)->toBe([])
        ->and(factsFor()->partialKm)->toBeNull();
});

it('leaves out what the run does not have rather than printing a stand-in', function (): void {
    expect(factsFor(['location_name' => null])->place)->toBeNull()
        ->and(factsFor(['distance' => 0.0])->pace)->toBeNull()
        ->and(factsFor(['weather_temp_c' => null])->weather)->toBeNull();
});

it('seeds the map from the card', function (): void {
    expect(factsFor()->serial)->toBe('TMR-0418');
});

it('ships the card flavor sentence for the one-liner, bold markers removed', function (): void {
    $facts = factsFor(flavor: '  Held **Z2** the whole way. ');

    expect($facts->flavor)->toBe('Held Z2 the whole way.')
        ->and($facts->toArray()['flavor'])->toBe('Held Z2 the whole way.');
});

it('ships no flavor sentence until one is generated', function (?string $flavor): void {
    expect(factsFor(flavor: $flavor)->flavor)->toBeNull()
        ->and(factsFor(flavor: $flavor)->toArray())->toHaveKey('flavor', null);
})->with([
    'not generated' => [null],
    'blank' => ['   '],
]);

/**
 * @param  list<int>  $kmSeconds
 * @param  array{distance_m: int, pace: string}|null  $partial
 * @return array<string, mixed>
 */
function splitsSummary(array $kmSeconds, ?array $partial = null): array
{
    $perKm = [];
    foreach ($kmSeconds as $index => $seconds) {
        $perKm[] = ['km' => $index + 1, 'distance_m' => 1000, 'elapsed_sec' => $seconds, 'pace' => '0:00'];
    }

    return ['per_km' => $perKm, 'partial_split' => $partial];
}

it('ships every km of a race as a split, the partial last km its own short one', function (): void {
    $facts = factsFor([
        'workout_type' => 1,
        'distance' => 6_400.0,
        'stream_summary' => splitsSummary([362, 365, 367, 371, 374, 378], ['distance_m' => 400, 'pace' => '6:20']),
    ]);

    expect($facts->splitsUnavailable)->toBeNull()
        ->and($facts->splits)->toBe([
            'mode' => 'splits',
            'segments' => [
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 362],
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 365],
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 367],
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 371],
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 374],
                ['kind' => 'km', 'metres' => 1000, 'seconds' => 378],
                ['kind' => 'partial', 'metres' => 400, 'seconds' => 152],
            ],
        ])
        ->and($facts->toArray())->toHaveKey('splits', $facts->splits)
        ->and($facts->toArray())->toHaveKey('splits_unavailable', null);
});

it('ships every km of a race over ten km whole, for the chart to draw before the print merges them', function (): void {
    $facts = factsFor([
        'workout_type' => 1,
        'distance' => 21_100.0,
        'stream_summary' => splitsSummary(array_fill(0, 21, 330), ['distance_m' => 100, 'pace' => '4:58']),
    ]);

    $segments = $facts->splits['segments'] ?? [];

    expect($segments)->toHaveCount(22)
        ->and(array_count_values(array_column($segments, 'kind')))->toBe(['km' => 21, 'partial' => 1])
        ->and(array_last($segments))->toBe(['kind' => 'partial', 'metres' => 100, 'seconds' => 30]);
});

it('ships no partial split when the race ended on a whole km', function (): void {
    $segments = factsFor([
        'workout_type' => 1,
        'distance' => 5_000.0,
        'stream_summary' => splitsSummary([360, 360, 360, 360, 360]),
    ])->splits['segments'] ?? [];

    expect(array_column($segments, 'kind'))->toBe(['km', 'km', 'km', 'km', 'km']);
});

it('turns splits off under 3 km', function (): void {
    $facts = factsFor([
        'workout_type' => 1,
        'distance' => 2_900.0,
        'stream_summary' => splitsSummary([360, 360], ['distance_m' => 900, 'pace' => '6:00']),
    ]);

    expect($facts->splits)->toBeNull()
        ->and($facts->splitsUnavailable)->toBe('under 3 km')
        ->and($facts->toArray())->toHaveKey('splits_unavailable', 'under 3 km');
});

it('turns splits off when the run has no km splits', function (): void {
    $facts = factsFor(['workout_type' => 1, 'distance' => 8_000.0, 'stream_summary' => null]);

    expect($facts->splits)->toBeNull()
        ->and($facts->splitsUnavailable)->toBe('no km splits');
});

it('ships no splits for a run that is neither a session nor a race, and no reason to grey them out', function (array $detail): void {
    $facts = factsFor($detail);

    expect($facts->splits)->toBeNull()
        ->and($facts->splitsUnavailable)->toBeNull();
})->with([
    'an even easy run' => [['distance' => 8_000.0, 'stream_summary' => splitsSummary(array_fill(0, 8, 410))]],
    'a short one' => [['distance' => 2_900.0, 'stream_summary' => splitsSummary([360, 360], ['distance_m' => 900, 'pace' => '6:00'])]],
    'one with no km splits' => [['distance' => 8_000.0, 'stream_summary' => null]],
]);

/**
 * @param  list<array{0: int, 1: int}>  $laps  [distance_m, elapsed_sec]
 * @return array<string, mixed>
 */
function lapSummary(array $laps): array
{
    return splitsSummary(array_fill(0, 9, 330)) + ['laps' => array_map(
        static fn (array $lap, int $index): array => ['lap' => $index + 1, 'distance_m' => $lap[0], 'elapsed_sec' => $lap[1]],
        $laps,
        array_keys($laps),
    )];
}

const LAP_SESSION = [[2000, 710], [800, 197], [400, 150], [800, 196], [400, 150], [800, 193], [1500, 550]];

it('charts the reps the run page reads off the laps, with the laps around them as warm-up, recoveries and cool-down', function (): void {
    $facts = factsFor(['distance' => 6_700.0, 'stream_summary' => lapSummary(LAP_SESSION)]);

    expect($facts->splits)->toBe([
        'mode' => 'reps',
        'by' => 'distance',
        'segments' => [
            ['kind' => 'warmup', 'metres' => 2000, 'seconds' => 710],
            ['kind' => 'rep', 'metres' => 800, 'seconds' => 197],
            ['kind' => 'recovery', 'metres' => 400, 'seconds' => 150],
            ['kind' => 'rep', 'metres' => 800, 'seconds' => 196],
            ['kind' => 'recovery', 'metres' => 400, 'seconds' => 150],
            ['kind' => 'rep', 'metres' => 800, 'seconds' => 193],
            ['kind' => 'cooldown', 'metres' => 1500, 'seconds' => 550],
        ],
    ]);
});

it('charts a rep split by an extra lap press as one rep and leaves a stub lap out', function (): void {
    $facts = factsFor(['distance' => 6_700.0, 'stream_summary' => lapSummary([[2000, 710], [800, 197], [400, 150], [500, 123], [300, 74], [400, 150], [800, 193], [1500, 550], [14, 5]])]);

    expect($facts->splits['segments'] ?? null)->toBe([
        ['kind' => 'warmup', 'metres' => 2000, 'seconds' => 710],
        ['kind' => 'rep', 'metres' => 800, 'seconds' => 197],
        ['kind' => 'recovery', 'metres' => 400, 'seconds' => 150],
        ['kind' => 'rep', 'metres' => 800, 'seconds' => 197],
        ['kind' => 'recovery', 'metres' => 400, 'seconds' => 150],
        ['kind' => 'rep', 'metres' => 800, 'seconds' => 193],
        ['kind' => 'cooldown', 'metres' => 1500, 'seconds' => 550],
    ]);
});

/**
 * @param  array<string, int|string>  $evidence
 */
function judgedDay(User $user, array $evidence): void
{
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-13',
        'session_type' => 'tempo',
        'intent_verdict' => 'hit',
        'intent_evidence' => $evidence,
    ]);
}

it('charts the blocks the judge found in the stream for this run, split around them', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['block_source' => 'stream', 'stream_spans' => '600:1200:1500:3500,1380:1980:3900:5867', 'stream_activity_id' => 1]);

    $facts = factsFor(['distance' => 8_000.0, 'elapsed_time' => 2_880, 'stream_summary' => splitsSummary(array_fill(0, 8, 360))], userId: $user->id);

    expect($facts->splits)->toBe([
        'mode' => 'reps',
        'by' => 'distance',
        'segments' => [
            ['kind' => 'warmup', 'metres' => 1500, 'seconds' => 600],
            ['kind' => 'rep', 'metres' => 2000, 'seconds' => 600],
            ['kind' => 'recovery', 'metres' => 400, 'seconds' => 180],
            ['kind' => 'rep', 'metres' => 1967, 'seconds' => 600],
            ['kind' => 'cooldown', 'metres' => 2133, 'seconds' => 900],
        ],
    ]);
});

it('ignores stream blocks the judge found in another run of the day', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['stream_spans' => '600:1200:1500:3500', 'stream_activity_id' => 99]);

    $facts = factsFor(['distance' => 8_000.0, 'stream_summary' => splitsSummary(array_fill(0, 8, 360))], userId: $user->id);

    expect($facts->splits)->toBeNull();
});

it('names the run the judge measured after the plan when it is not the day\'s longest', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-13',
        'session_type' => 'interval',
        'intent_verdict' => 'hit',
        'intent_evidence' => ['stream_spans' => '600:1200:1500:3500', 'stream_activity_id' => 1],
    ]);
    $longer = Activity::factory()->for($user)->create(['analyzed_at' => now()]);
    ActivityDetail::factory()->for($longer)->create(['start_date_local' => Carbon::parse('2026-09-13 17:00:00'), 'distance' => 9_000.0]);

    $facts = factsFor(['distance' => 6_000.0, 'elapsed_time' => 2_160, 'stream_summary' => splitsSummary(array_fill(0, 6, 360))], userId: $user->id);

    expect($facts->workout)->toBe(['type' => 'intervals', 'blocks' => null])
        ->and($facts->splits['mode'] ?? null)->toBe('reps');
});

it('leaves the day\'s longest run unnamed when the judge measured another run', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-13',
        'session_type' => 'interval',
        'intent_verdict' => 'hit',
        'intent_evidence' => ['stream_spans' => '600:1200:1500:3500', 'stream_activity_id' => 99],
    ]);

    $facts = factsFor(['distance' => 9_000.0, 'stream_summary' => splitsSummary(array_fill(0, 9, 360))], userId: $user->id);

    expect($facts->workout)->toBeNull()
        ->and($facts->splits)->toBeNull();
});

it('reads reps off the laps before any stream blocks the judge stored', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['stream_spans' => '600:1200:1500:3500', 'stream_activity_id' => 1]);

    $facts = factsFor(['distance' => 6_700.0, 'stream_summary' => lapSummary(LAP_SESSION)], userId: $user->id);

    expect(array_column($facts->splits['segments'] ?? [], 'kind'))->toBe(['warmup', 'rep', 'recovery', 'rep', 'recovery', 'rep', 'cooldown']);
});

it('reads reps whose laps run a whole or half minute, over lengths that are no round 100 m, as time-based', function (): void {
    $facts = factsFor(['distance' => 6_000.0, 'stream_summary' => lapSummary([[2000, 710], [1070, 240], [400, 180], [1050, 242], [400, 180], [1090, 238], [1500, 550]])]);

    expect($facts->splits['mode'] ?? null)->toBe('reps')
        ->and($facts->splits['by'] ?? null)->toBe('time');
});

it('reads reps over round 100 m lengths as distance-based even when their laps run round minutes', function (): void {
    $facts = factsFor(['distance' => 6_000.0, 'stream_summary' => lapSummary([[2000, 710], [400, 90], [200, 90], [400, 91], [200, 90], [400, 89], [1500, 550]])]);

    expect($facts->splits['by'] ?? null)->toBe('distance');
});

it('defaults reps that fit neither reading to distance-based', function (): void {
    $facts = factsFor(['distance' => 6_000.0, 'stream_summary' => lapSummary([[2000, 710], [877, 197], [400, 150], [861, 196], [400, 150], [869, 193], [1500, 550]])]);

    expect($facts->splits['by'] ?? null)->toBe('distance');
});

it('reads stream blocks by the same rule, a run of round-minute blocks over odd lengths being time-based', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['stream_spans' => '600:840:1500:2570,1020:1260:2970:4010', 'stream_activity_id' => 1]);

    $facts = factsFor(['distance' => 6_000.0, 'elapsed_time' => 1_800, 'stream_summary' => splitsSummary(array_fill(0, 6, 300))], userId: $user->id);

    expect($facts->splits['by'] ?? null)->toBe('time');
});

it('ships no basis for a race charted by its km', function (): void {
    $facts = factsFor(['workout_type' => 1, 'distance' => 9_000.0, 'stream_summary' => splitsSummary(array_fill(0, 9, 330))]);

    expect($facts->splits)->not->toHaveKey('by');
});

it('names a run intervals when its laps show reps, with no plan for the day', function (): void {
    $facts = factsFor(['distance' => 6_700.0, 'stream_summary' => lapSummary(LAP_SESSION)]);

    expect($facts->workout)->toBe(['type' => 'intervals', 'blocks' => null])
        ->and($facts->toArray()['workout'])->toBe(['type' => 'intervals', 'blocks' => null]);
});

it('names no workout for a run with neither reps nor a quality plan', function (): void {
    expect(factsFor()->workout)->toBeNull()
        ->and(factsFor()->toArray())->toHaveKey('workout', null);
});

it('names a tempo by the blocks the judge measured, split evenly', function (array $evidence, ?array $blocks): void {
    $user = User::factory()->create();
    judgedDay($user, $evidence);

    expect(factsFor(userId: $user->id)->workout)->toBe(['type' => 'tempo', 'blocks' => $blocks]);
})->with([
    'one block' => [['block_minutes' => 20, 'blocks_prescribed' => 1, 'block_pace_sec' => 290], ['count' => 1, 'minutes' => 20]],
    'two blocks' => [['block_minutes' => 20, 'blocks_prescribed' => 2, 'block_pace_sec' => 290], ['count' => 2, 'minutes' => 10]],
    'never measured' => [['block_minutes' => 20, 'window' => '20min'], null],
]);

it('names a run on an interval day intervals when the judge says the session was done, even with no reps in its laps', function (string $verdict): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-13', 'session_type' => 'interval', 'intent_verdict' => $verdict]);

    expect(factsFor(userId: $user->id)->workout)->toBe(['type' => 'intervals', 'blocks' => null]);
})->with(['hit', 'too_hard']);

it('names a missed session after its plan when the judge still found its blocks in this run, so the label and the chart agree', function (): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-13',
        'session_type' => 'tempo',
        'intent_verdict' => 'missed',
        'intent_evidence' => ['block_minutes' => 10, 'blocks_prescribed' => 1, 'block_pace_sec' => 290, 'stream_spans' => '600:1200:1500:3500', 'stream_activity_id' => 1],
    ]);

    $facts = factsFor(['distance' => 8_000.0, 'elapsed_time' => 2_880, 'stream_summary' => splitsSummary(array_fill(0, 8, 360))], userId: $user->id);

    expect($facts->splits['mode'] ?? null)->toBe('reps')
        ->and($facts->workout)->toBe(['type' => 'tempo', 'blocks' => ['count' => 1, 'minutes' => 10]]);
});

it('names no workout on a quality day the judge did not find done', function (string $type, ?string $verdict): void {
    $user = User::factory()->create();
    PlannedSession::factory()->for($user)->create(['date' => '2026-09-13', 'session_type' => $type, 'intent_verdict' => $verdict, 'intent_evidence' => ['block_minutes' => 20, 'block_pace_sec' => 290]]);

    $facts = factsFor(['distance' => 8_000.0, 'stream_summary' => splitsSummary(array_fill(0, 8, 410))], userId: $user->id);

    expect($facts->workout)->toBeNull()
        ->and($facts->kind)->toBe('easy run');
})->with([
    'interval, missed' => ['interval', 'missed'],
    'interval, unknown' => ['interval', 'unknown'],
    'interval, not judged yet' => ['interval', null],
    'tempo, missed' => ['tempo', 'missed'],
    'tempo, not judged yet' => ['tempo', null],
]);

it('reads the day as the session it settled into, so an eased workout names none', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['effective_type' => 'easy']);

    expect(factsFor(userId: $user->id)->workout)->toBeNull();
});

it('names only the day\'s longest run after the plan, not a shorter jog beside it', function (): void {
    $user = User::factory()->create();
    judgedDay($user, ['block_minutes' => 20, 'block_pace_sec' => 290]);
    $longer = Activity::factory()->for($user)->create(['analyzed_at' => now()]);
    ActivityDetail::factory()->for($longer)->create(['start_date_local' => Carbon::parse('2026-09-13 17:00:00'), 'distance' => 9_000.0]);

    expect(factsFor(userId: $user->id)->workout)->toBeNull();
});
