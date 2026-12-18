<?php

declare(strict_types=1);

use App\Enums\FallOffTilt;
use App\Enums\FeedbackReason;
use App\Enums\FeedbackSubject;
use App\Enums\IntentVerdict;
use App\Enums\PlanPhase;
use App\Enums\PaceBand;
use App\Enums\PlannedSessionStatus;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\Feedback;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\ComplianceScorer;
use App\Services\Run\Plan\CurrentWeekPlanBuilder;
use App\Services\Run\Metrics\ReadinessCeiling;
use App\Services\Run\Plan\PacingStrategy;
use App\Services\Run\Plan\PlannedSplit;
use App\Services\Run\Plan\PlanRenderer;
use App\Services\Run\Plan\ReadinessClamp;
use App\Services\Run\Plan\SegmentGenerator;
use App\Services\Run\Plan\SessionMatcher;
use App\Services\Run\Plan\SessionSegment;
use App\Support\Numeric;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

// PlannedSession::factory()->make() never persists the session itself, but
// its 'user_id' => User::factory() default still resolves (and creates a
// real row) regardless of make() vs create() -- a well-known Eloquent
// factory quirk, not something these tests can avoid by using make().
uses(RefreshDatabase::class);

const RENDERER_PACES = ['easy' => 360, 'marathon' => 300, 'threshold' => 270, 'interval' => 240];

/**
 * @param  array<string, mixed>  $payload
 * @return array<mixed>
 */
function renderedRecommendation(array $payload): array
{
    $token = $payload['recommendation_token'];
    $decrypted = Crypt::decryptString(is_string($token) ? $token : throw new InvalidArgumentException('Payload recommendation_token is not a string.'));

    return arrayOf(json_decode($decrypted, true, flags: JSON_THROW_ON_ERROR));
}

it('weekPhasesAndMultipliers reads each week\'s phase off its rows', function (): void {
    $sessionsByWeek = collect([
        '2026-08-03' => collect(PlannedSession::factory()->count(2)->make(['phase' => PlanPhase::Base])),
        '2026-08-10' => collect(PlannedSession::factory()->count(2)->make(['phase' => PlanPhase::Build])),
    ]);

    [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers($sessionsByWeek, selfScaled: false);

    expect($phaseByWeek->get('2026-08-03'))->toBe(PlanPhase::Base)
        ->and($phaseByWeek->get('2026-08-10'))->toBe(PlanPhase::Build)
        ->and($multiplierByWeek['2026-08-03'])->toBe(1.0)
        ->and($multiplierByWeek['2026-08-10'])->toBe(1.0);
});

it('weekPhasesAndMultipliers ramps a multi-week Build block relative to its own start', function (): void {
    $sessionsByWeek = collect([
        '2026-08-03' => collect(PlannedSession::factory()->count(2)->make(['phase' => PlanPhase::Build])),
        '2026-08-10' => collect(PlannedSession::factory()->count(2)->make(['phase' => PlanPhase::Build])),
        '2026-08-17' => collect(PlannedSession::factory()->count(2)->make(['phase' => PlanPhase::Build])),
    ]);

    [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers($sessionsByWeek, selfScaled: false);

    expect($multiplierByWeek['2026-08-03'])->toBe(1.0)
        ->and($multiplierByWeek['2026-08-10'])->toBeGreaterThan($multiplierByWeek['2026-08-03'])
        ->and($multiplierByWeek['2026-08-17'])->toBeGreaterThan($multiplierByWeek['2026-08-10']);
});

it('weekPhasesAndMultipliers reads a week\'s phase and multiplier off the same row', function (): void {
    // A pinned row is never overwritten by regeneration, so it can be left
    // holding an older phase AND an older multiplier than the rest of its
    // week. It must not decide the week just because it sorts first, and
    // whichever row does decide it, phase and multiplier come from that one
    // row — a Deload header over Build kilometres would be worse than either
    // row's own reading.
    $stalePinned = PlannedSession::factory()->make([
        'date' => '2026-08-03',
        'phase' => PlanPhase::Build,
        'pinned' => true,
        'volume_multiplier' => 1.075,
    ]);
    $fresh = collect(['2026-08-05', '2026-08-07', '2026-08-09'])->map(fn (string $date): PlannedSession => PlannedSession::factory()->make([
        'date' => $date,
        'phase' => PlanPhase::Deload,
        'volume_multiplier' => 0.65,
    ]));

    [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers(
        collect(['2026-08-03' => collect([$stalePinned, ...$fresh])]),
        selfScaled: false,
    );

    expect($phaseByWeek->get('2026-08-03'))->toBe(PlanPhase::Deload)
        ->and($multiplierByWeek['2026-08-03'])->toBe(0.65);
});

it('weekPhasesAndMultipliers lets a mid-week regeneration decide the week even when its rows are the minority', function (): void {
    // A Friday regeneration writes Friday to Sunday only; Monday to Thursday
    // keep the phase they were run under. The week is what the latest
    // generation ordered, not what most of its rows still say.
    $stale = collect(['2026-08-03', '2026-08-04', '2026-08-05', '2026-08-06'])->map(fn (string $date): PlannedSession => PlannedSession::factory()->scored()->make([
        'date' => $date,
        'phase' => PlanPhase::Build,
        'volume_multiplier' => 1.075,
    ]));
    $fresh = collect(['2026-08-07', '2026-08-08', '2026-08-09'])->map(fn (string $date): PlannedSession => PlannedSession::factory()->make([
        'date' => $date,
        'phase' => PlanPhase::Deload,
        'volume_multiplier' => 0.65,
    ]));

    [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers(
        collect(['2026-08-03' => collect([...$fresh, ...$stale])]),
        selfScaled: false,
    );

    expect($phaseByWeek->get('2026-08-03'))->toBe(PlanPhase::Deload)
        ->and($multiplierByWeek['2026-08-03'])->toBe(0.65);
});

it('weekPhasesAndMultipliers skips a stale pinned last day and reads a fully pinned week off its last row', function (): void {
    $stalePinnedSunday = PlannedSession::factory()->pinned()->make([
        'date' => '2026-08-09',
        'phase' => PlanPhase::Build,
        'volume_multiplier' => 1.075,
    ]);
    $freshSaturday = PlannedSession::factory()->make([
        'date' => '2026-08-08',
        'phase' => PlanPhase::Deload,
        'volume_multiplier' => 0.65,
    ]);
    $allPinned = collect(['2026-08-10', '2026-08-11'])->map(fn (string $date): PlannedSession => PlannedSession::factory()->pinned()->make([
        'date' => $date,
        'phase' => $date === '2026-08-11' ? PlanPhase::Peak : PlanPhase::Build,
        'volume_multiplier' => $date === '2026-08-11' ? 0.92 : 1.075,
    ]));

    [$phaseByWeek, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers(collect([
        '2026-08-03' => collect([$stalePinnedSunday, $freshSaturday]),
        '2026-08-10' => $allPinned,
    ]), selfScaled: false);

    expect($phaseByWeek->get('2026-08-03'))->toBe(PlanPhase::Deload)
        ->and($multiplierByWeek['2026-08-03'])->toBe(0.65)
        ->and($phaseByWeek->get('2026-08-10'))->toBe(PlanPhase::Peak)
        ->and($multiplierByWeek['2026-08-10'])->toBe(0.92);
});

it('weekPhasesAndMultipliers falls back to the phase-sequence recompute when a week is unstamped', function (): void {
    $stamped = PlannedSession::factory()->make(['phase' => PlanPhase::Build, 'volume_multiplier' => 1.075]);
    $unstamped = PlannedSession::factory()->make(['phase' => PlanPhase::Build, 'volume_multiplier' => null]);

    [, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers(collect([
        '2026-08-03' => collect([$stamped]),
        '2026-08-10' => collect([$unstamped]),
    ]), selfScaled: false);

    expect($multiplierByWeek['2026-08-03'])->toBe(1.0)
        ->and($multiplierByWeek['2026-08-10'])->toBe(1.075);
});

it('weekPhasesAndMultipliers holds a self-scaled arc flat when its recompute fallback triggers', function (): void {
    $stamped = PlannedSession::factory()->make(['phase' => PlanPhase::Build, 'volume_multiplier' => 1.0]);
    $unstamped = PlannedSession::factory()->make(['phase' => PlanPhase::Build, 'volume_multiplier' => null]);

    [, $multiplierByWeek] = PlanRenderer::weekPhasesAndMultipliers(collect([
        '2026-08-03' => collect([$stamped]),
        '2026-08-10' => collect([$unstamped]),
    ]), selfScaled: true);

    expect($multiplierByWeek['2026-08-03'])->toBe(1.0)
        ->and($multiplierByWeek['2026-08-10'])->toBe(1.0);
});

it('dayPayload generates segments fresh from the stored session when there is no clamp', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'pinned' => true,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
    );

    expect($payload['session_type'])->toBe('long')
        ->and($payload['segments'])->toHaveCount(1)
        ->and(data_get($payload, 'segments.0.key'))->toBe('main')
        ->and($payload['distance_km'])->toBe(20.0)
        ->and($payload['pinned'])->toBeTrue()
        ->and($payload['eased_from'])->toBeNull();
});

it('dayPayload leads today with the advised ease, the original session as context', function (): void {
    $today = Carbon::parse('2026-08-10');
    $todaySession = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'pinned' => false,
    ]);
    $clampSegments = SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 1, 20.0, 1.0, INF, RENDERER_PACES);
    $clamp = [
        'session_type' => SessionType::Easy,
        'segments' => $clampSegments,
        'core_km' => SegmentGenerator::coreKmFor(SessionType::Easy, 1, 20.0, 1.0, INF),
        'note' => 'Clamped for low readiness.',
    ];

    $payload = PlanRenderer::dayPayload($todaySession, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('easy')
        ->and($payload['distance_km'])->toBe($clamp['core_km'])
        ->and($payload['segments'])->toBe(array_map(static fn (SessionSegment $seg): array => [...$seg->toArray(), 'pace_range' => null], $clampSegments))
        ->and($payload['eased_from'])->toBe([
            'session_type' => 'long',
            'distance_km' => SegmentGenerator::coreKmFor(SessionType::Long, 1, 20.0, 1.0, INF),
            'voice' => 'Clamped for low readiness.',
        ])
        ->and($payload['advice_note'])->toBeNull()
        ->and($payload)->not->toHaveKey('clamp');

    $tomorrowSession = PlannedSession::factory()->make([
        'date' => $today->copy()->addDay(),
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'pinned' => false,
    ]);
    $unaffected = PlanRenderer::dayPayload($tomorrowSession, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($unaffected['session_type'])->toBe('long')
        ->and($unaffected['eased_from'])->toBeNull();
});

it('keeps a pinned race prescription beside conservative-effort advice and snapshots its facts', function (): void {
    $today = Carbon::parse('2026-10-01');
    $assessment = [
        'ceiling' => 'moderate_ok',
        'reasons' => ['demanding_session_within_24h'],
        'inputs' => ['ran_today' => false],
    ];
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
        'pinned' => true,
    ]);
    $clamp = ReadinessClamp::apply(
        SessionType::Race,
        PlanPhase::Build,
        10_000,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        ReadinessCeiling::ModerateOk,
        reasons: $assessment['reasons'],
    );

    $payload = PlanRenderer::dayPayload(
        $session,
        $today,
        $clamp,
        [],
        10_000,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
        readinessAssessment: $assessment,
    );
    $recommendation = renderedRecommendation($payload);

    expect($payload['session_type'])->toBe('race')
        ->and($payload['pinned'])->toBeTrue()
        ->and($payload['eased_from'])->toBeNull()
        ->and($payload['advice_note'])->toContain('demanding session within the last day')
        ->and($payload)->not->toHaveKey('readiness_assessment')
        ->and(data_get($recommendation, 'policy_version'))->toBe(2)
        ->and(data_get($recommendation, 'effective.readiness_assessment'))->toBe($assessment);
});

it('dayPayload omits the recommendation token when asked not to carry one', function (): void {
    $session = PlannedSession::factory()->make(['date' => '2026-08-12', 'session_type' => SessionType::Easy]);
    $render = fn (bool $withToken): array => PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, includeRecommendationToken: $withToken);

    expect($render(true))->toHaveKey('recommendation_token')
        ->and($render(false))->not->toHaveKey('recommendation_token');
});

it('dayPayload applies a redistributed volume scale for a non-today day', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'pinned' => false,
    ]);

    $unscaled = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
    $scaled = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, ['2026-08-12' => 0.5], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($scaled['distance_km'])->toBe(round(Numeric::float($unscaled['distance_km']) * 0.5, 1));
});

it('dayPayload gives every paced step the window it is graded in', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
        easySlowEndSecPerKm: 380,
    );

    $ranges = array_column(arrayOf($payload['segments']), 'pace_range', 'key');
    expect($ranges['warmup'])->toBe(['fast_sec_per_km' => 300, 'slow_sec_per_km' => 380])
        ->and($ranges['main'])->toBe(['fast_sec_per_km' => 257, 'slow_sec_per_km' => 280]);
});

it('dayPayload runs race day steps on the hard window even at marathon pace', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Taper,
        'session_type' => SessionType::Race,
        'race_distance_m' => 42_195,
    ]);

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-01'), null, [], 42_195.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, null, null, 14_400);

    $pace = Numeric::int(data_get($payload, 'segments.0.pace_sec_per_km'));
    expect(data_get($payload, 'segments.0.pace_range'))->toBe(['fast_sec_per_km' => (int) round($pace * 0.95), 'slow_sec_per_km' => $pace + 10]);
});

it('dayPayload prescribes race day at the athlete\'s goal pace', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Taper,
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        10_000.0,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
        null,
        null,
        3_540,
    );

    // A 59:00 10K is 5:54/km, not this athlete's 4:30/km threshold band.
    expect(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(354)
        ->and(data_get($payload, 'segments.0.minutes'))->toBe(59.0)
        ->and($payload['distance_km'])->toBe(10.0);
});

it('dayPayload returns no segments and a null distance_km for a rest day', function (): void {
    $session = PlannedSession::factory()->rest()->make(['date' => '2026-08-10', 'phase' => PlanPhase::Build]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
    );

    expect($payload['segments'])->toBe([])
        ->and($payload['distance_km'])->toBe(0.0);
});

it('dayPayload still fills distance_km with no VDOT estimate yet — only segment minutes go null', function (): void {
    $session = PlannedSession::factory()->make(['date' => '2026-08-10', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy]);

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-01'), null, [], null, 1, 20.0, 1.0, INF, null, PlannedSessionStatus::Planned);

    expect($payload)->toHaveKey('segments.0.minutes')
        ->and(data_get($payload, 'segments.0.minutes'))->toBeNull()
        ->and($payload['distance_km'])->toBe(13.0); // 20.0 * 0.65 (the week's only Easy day), pace-independent
});

it('dayPayload reports an Interval day at what its reps add up to, not at its budget', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => Carbon::parse('2026-08-01'),
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Interval,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
    );

    $summed = round(array_sum(array_column(arrayOf($payload['segments']), 'km')), 1);

    // The card and the segments beneath it are the same run — the whole point
    // of docs/decisions/a-session-is-the-whole-outing.md, and the one session
    // type most at risk of breaking it.
    expect($payload['distance_km'])->toBe($summed);
});

it('dayPayload falls back to the budget when no VDOT estimate sizes the day', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => Carbon::parse('2026-08-01'),
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Interval,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        null,
        PlannedSessionStatus::Planned,
    );

    expect($payload['distance_km'])->toBe(SegmentGenerator::coreKmFor(SessionType::Interval, 1, 20.0, 1.0, INF));
});

it('dayPayload puts the race on the card at its own distance, whatever the training baseline says', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Taper,
        'session_type' => SessionType::Race,
        'race_distance_m' => 21_097,
    ]);

    $payload = PlanRenderer::dayPayload(
        $session,
        Carbon::parse('2026-08-01'),
        null,
        ['2026-08-10' => 0.5],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
    );

    expect($payload['session_type'])->toBe('race')
        ->and($payload['distance_km'])->toBe(21.1)
        ->and($payload['segments'])->toHaveCount(1);
});

/**
 * @return array{0: PlannedSession, 1: array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string}}
 */
function tempoSessionWithEasyClamp(Carbon $today, string $note): array
{
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'pinned' => false,
    ]);
    $clamp = [
        'session_type' => SessionType::Easy,
        'segments' => SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 1, 20.0, 1.0, INF, RENDERER_PACES),
        'core_km' => SegmentGenerator::coreKmFor(SessionType::Easy, 1, 20.0, 1.0, INF),
        'note' => $note,
    ];

    return [$session, $clamp];
}

/**
 * `Readiness::assess()` caps to EasyOnly on `ranToday` alone, so finishing the
 * session is itself what clamps it. A finished day states what it came to
 * instead of offering a second outing.
 */
it('dayPayload drops the advised ease entirely once the day is credited', function (PlannedSessionStatus $status): void {
    $today = Carbon::parse('2026-08-10');
    [$session, $clamp] = tempoSessionWithEasyClamp($today, 'Quality work waits until you are fresher.');

    $payload = PlanRenderer::dayPayload($session, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, $status);

    expect($payload['session_type'])->toBe('tempo')
        ->and($payload['eased_from'])->toBeNull()
        ->and($payload['advice_note'])->toBeNull();
})->with([
    PlannedSessionStatus::Done,
    PlannedSessionStatus::Partial,
    PlannedSessionStatus::Overreached,
]);

/**
 * Nothing has been run yet, so the step-down is still a step-down.
 *
 * `Missed` and `Skip` cannot actually reach TODAY — `SessionMatcher::scoreFor()`
 * floors a non-past day short of credited back to `Planned`, and `Skip` only
 * comes from the excused-AND-past branch. They are pinned here anyway because
 * `dayPayload()` is a pure function of the status it is handed, and the
 * invariant worth holding is that everything outside `isCredited()` keeps the
 * forecast wording.
 */
it('dayPayload keeps the forecast wording on a day not yet credited', function (PlannedSessionStatus $status): void {
    $today = Carbon::parse('2026-08-10');
    [$session, $clamp] = tempoSessionWithEasyClamp($today, 'Quality work waits until you are fresher.');

    $payload = PlanRenderer::dayPayload($session, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, $status);

    expect($payload['session_type'])->toBe('easy')
        ->and(data_get($payload, 'eased_from.session_type'))->toBe('tempo')
        ->and(data_get($payload, 'eased_from.voice'))->toBe('Quality work waits until you are fresher.');
})->with([
    PlannedSessionStatus::Planned,
    PlannedSessionStatus::Missed,
    PlannedSessionStatus::Skip,
]);

it('dayPayload takes ran_anyway from the live verdict over the stored row', function (): void {
    $today = Carbon::parse('2026-08-10');
    $session = PlannedSession::factory()->make([
        'date' => $today->copy()->subDay(),
        'session_type' => SessionType::Rest,
        'ran_anyway' => false,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done, null, null, null, INF, true);

    expect($payload['ran_anyway'])->toBeTrue();
});

it('dayPayload keeps the stored ran_anyway when no live verdict is given', function (): void {
    $today = Carbon::parse('2026-08-10');
    $session = PlannedSession::factory()->make([
        'date' => $today->copy()->subDay(),
        'session_type' => SessionType::Rest,
        'ran_anyway' => true,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done);

    expect($payload['ran_anyway'])->toBeTrue();
});

it('dayPayload narrates the clamp on a day still to be run', function (): void {
    $today = Carbon::parse('2026-08-10');
    [$session, $clamp] = tempoSessionWithEasyClamp($today, 'Templated floor.');
    $voice = 'a heavy stretch is catching up, so today backs off to easy.';

    $pending = PlanRenderer::dayPayload($session, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, null, $voice);

    expect(data_get($pending, 'eased_from.voice'))->toBe($voice);
});

/** A tempo day eased to easy at 00:01 with its 6.4 km held: before credit, the easy run already leads. */
it('dayPayload leads today with its recorded ease, the tempo only as context', function (): void {
    $today = Carbon::parse('2026-09-15');
    [$session, $liveClamp] = tempoSessionWithEasyClamp($today, 'Templated floor.');
    $session->forceFill(['clamped_km' => 6.4]);
    $voice = 'you ran hard yesterday, so today is an easy 6.4 instead of the tempo.';

    $payload = PlanRenderer::dayPayload($session, $today, $liveClamp, [], null, 1, 9.8, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, null, $voice);

    expect($payload['session_type'])->toBe('easy')
        ->and($payload['distance_km'])->toBe(6.4)
        ->and(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(RENDERER_PACES['easy'])
        ->and($payload['eased_from'])->toBe([
            'session_type' => 'tempo',
            'distance_km' => null,
            'voice' => $voice,
        ])
        ->and($payload['advice_note'])->toBeNull();
});

it('renders a recorded readiness dose beside the unchanged prescribed quality session', function (): void {
    $today = Carbon::parse('2026-09-15');
    $qualityDose = [
        'hard_minutes' => 15,
        'original_hard_minutes' => 20,
        'pace_band' => PaceBand::Threshold->value,
        'pace_sec_per_km' => 270,
    ];
    $assessment = [
        'ceiling' => ReadinessCeiling::ModerateOk->value,
        'reasons' => ['demanding_session_within_24h'],
        'inputs' => [],
        'adjustment' => ['quality_dose' => $qualityDose],
    ];
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 270,
        'clamped_km' => 6.4,
        'readiness_assessment' => $assessment,
    ]);
    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 9.8, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
    $token = renderedRecommendation($payload);

    expect($payload['session_type'])->toBe('tempo')
        ->and(data_get($payload, 'eased_from.session_type'))->toBe('tempo')
        ->and(data_get($payload, 'eased_from.voice'))->toBe(ReadinessClamp::qualityDoseNote(SessionType::Tempo, $assessment['reasons'], 15, 20))
        ->and(array_sum(array_map(static fn (mixed $seg): int => in_array(data_get($seg, 'key'), ['main', 'interval'], true) ? Numeric::int(data_get($seg, 'minutes')) : 0, arrayOf($payload['segments']))))->toBeLessThan(20)
        ->and($payload)->not->toHaveKey('readiness_assessment')
        ->and(data_get($token, 'original.hard_minutes'))->toBe(20)
        ->and(data_get($token, 'effective.readiness_assessment.adjustment.quality_dose'))->toBe($qualityDose)
        ->and($session->prescribed_hard_minutes)->toBe(20);
});

it('renders a stored slowed-pace dose and an unrecognised legacy reason code from an older snapshot', function (): void {
    $today = Carbon::parse('2026-09-15');
    $qualityDose = ['hard_minutes' => 20, 'original_hard_minutes' => 20, 'pace_band' => PaceBand::Threshold->value, 'pace_sec_per_km' => 278];
    $assessment = ['ceiling' => ReadinessCeiling::ModerateOk->value, 'reasons' => ['fair_sleep_with_load_support'], 'inputs' => [], 'adjustment' => ['quality_dose' => $qualityDose]];
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 270,
        'clamped_km' => 6.4,
        'readiness_assessment' => $assessment,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 9.8, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
    $token = renderedRecommendation($payload);
    $hard = array_values(array_filter(arrayOf($payload['segments']), static fn (mixed $seg): bool => data_get($seg, 'key') === 'main'));
    $shownHard = array_values(array_filter(arrayOf(data_get($token, 'effective.segments')), static fn (mixed $seg): bool => data_get($seg, 'key') === 'main'));

    expect($payload['session_type'])->toBe('tempo')
        ->and(array_sum(array_column($hard, 'minutes')))->toBe(20.0)
        ->and(array_unique(array_column($hard, 'pace_sec_per_km')))->toBe([278])
        ->and(array_unique(array_column($shownHard, 'pace_sec_per_km')))->toBe([278])
        ->and(data_get($payload, 'eased_from.voice'))->toBe('keep all 20 hard minutes of the tempo work, a touch easier at 4:38/km.');
});

it('carries the easy heart-rate cap on easy and long days only, and only when one is given', function (SessionType $type, PlanPhase $phase, ?int $cap, ?int $expected): void {
    $today = Carbon::parse('2026-09-15');
    $session = PlannedSession::factory()->make(['date' => $today->copy()->addDay(), 'phase' => $phase, 'session_type' => $type]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], 42_195.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, easyHrCapBpm: $cap);

    expect($payload['hr_cap_bpm'])->toBe($expected);
})->with([
    'easy day' => [SessionType::Easy, PlanPhase::Build, 152, 152],
    'long day' => [SessionType::Long, PlanPhase::Build, 152, 152],
    'all marathon-pace long day' => [SessionType::Long, PlanPhase::Peak, 152, null],
    'tempo day' => [SessionType::Tempo, PlanPhase::Build, 152, null],
    'easy day on default zones' => [SessionType::Easy, PlanPhase::Build, null, null],
]);

it('dayPayload leads a distance-eased today with the easy run it recorded, even with no advisory clamp now', function (): void {
    $today = Carbon::parse('2026-09-15');
    [$session] = tempoSessionWithEasyClamp($today, 'Templated floor.');
    $session->forceFill(['clamped_km' => 3.6]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('easy')
        ->and($payload['distance_km'])->toBe(3.6)
        ->and(data_get($payload, 'eased_from.session_type'))->toBe('tempo')
        ->and(data_get($payload, 'eased_from.distance_km'))->toBe(SegmentGenerator::coreKmFor(SessionType::Tempo, 1, 20.0, 1.0, INF))
        ->and(data_get($payload, 'eased_from.voice'))->toBe(ReadinessClamp::noteFor(SessionType::Tempo, ReadinessCeiling::EasyOnly));
});

it('dayPayload reads a row left with a rest snapshot from before the rest clamp was removed as its stored session', function (): void {
    $today = Carbon::parse('2026-09-15');
    $assessment = [
        'ceiling' => 'rest',
        'reasons' => ['concerning_pain_reported', 'stale_recovery_feedback_not_applied'],
        'inputs' => ['recovery_feedback' => ['freshness' => 'current', 'concerning_pain' => true]],
    ];
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'pinned' => false,
        'readiness_assessment' => $assessment,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('long')
        ->and($payload['distance_km'])->toBe(20.0)
        ->and($payload['eased_from'])->toBeNull();
});

it('dayPayload hands an eased day back to its own narration once it is credited', function (): void {
    $today = Carbon::parse('2026-09-15');
    [$session] = tempoSessionWithEasyClamp($today, 'Templated floor.');
    $session->forceFill(['clamped_km' => 3.6]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done, null, 'a clamp line');

    expect($payload['session_type'])->toBe('easy')
        ->and($payload)->toHaveKey('eased_from.voice')
        ->and(data_get($payload, 'eased_from.voice'))->toBeNull();
});

it('dayPayload leads with an advised ease that was never recorded, so the card never shows tempo beside easy', function (): void {
    $today = Carbon::parse('2026-09-15');
    [$session, $clamp] = tempoSessionWithEasyClamp($today, 'Templated floor.');

    $payload = PlanRenderer::dayPayload($session, $today, $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('easy')
        ->and(array_column(arrayOf($payload['segments']), 'pace_label'))->each->toBe('easy')
        ->and(data_get($payload, 'eased_from.session_type'))->toBe('tempo')
        ->and($payload['advice_note'])->toBeNull();
});

/** The one lever apply() leaves alone: type and distance never move for a pace ease. */
it('dayPayload runs a pace-eased Easy day at the recorded slow end, keeping type and distance', function (): void {
    $today = Carbon::parse('2026-09-15');
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Easy,
        'pinned' => false,
        'eased_pace_sec_per_km' => 400,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('easy')
        ->and($payload['distance_km'])->toBe(13.0)
        ->and($payload['asked_km'])->toBe(13.0)
        ->and($payload['segments'])->toHaveCount(1)
        ->and(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(400)
        ->and($payload['eased_from'])->toBeNull()
        ->and($payload['pace_eased_from'])->toBe([
            'pace_sec_per_km' => RENDERER_PACES['easy'],
            'voice' => ReadinessClamp::paceEaseNote(),
        ]);
});

/**
 * A marathon-pace long run (Peak/Taper, marathon-distance goal) normally runs
 * at marathon pace — the pace ease overrides even that, to the easy slow end,
 * not to a slowed-down marathon pace.
 */
it('dayPayload overrides even a marathon-pace long run to the eased slow end', function (): void {
    $today = Carbon::parse('2026-09-15');
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Long,
        'pinned' => false,
        'eased_pace_sec_per_km' => 410,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], 42_195.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['session_type'])->toBe('long')
        ->and(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(410)
        ->and($payload['pace_eased_from'])->toBe([
            'pace_sec_per_km' => RENDERER_PACES['marathon'],
            'voice' => ReadinessClamp::paceEaseNote(),
        ]);
});

it('dayPayload keeps a pace ease\'s pace once credited, but drops the voice', function (): void {
    $today = Carbon::parse('2026-09-15');
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Easy,
        'pinned' => false,
        'eased_pace_sec_per_km' => 400,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done);

    expect(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(400)
        ->and(data_get($payload, 'pace_eased_from.pace_sec_per_km'))->toBe(RENDERER_PACES['easy'])
        ->and($payload)->toHaveKey('pace_eased_from.voice')
        ->and(data_get($payload, 'pace_eased_from.voice'))->toBeNull();
});

it('dayPayload leaves a pace-eased day paceless with no VDOT estimate, and still names the ease', function (): void {
    $today = Carbon::parse('2026-09-15');
    $session = PlannedSession::factory()->make([
        'date' => $today,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Easy,
        'pinned' => false,
        'eased_pace_sec_per_km' => 400,
    ]);

    $payload = PlanRenderer::dayPayload($session, $today, null, [], null, 1, 20.0, 1.0, INF, null, PlannedSessionStatus::Planned);

    expect($payload)->toHaveKey('segments.0.pace_sec_per_km')
        ->and(data_get($payload, 'segments.0.pace_sec_per_km'))->toBeNull()
        ->and($payload['pace_eased_from'])->toBe([
            'pace_sec_per_km' => null,
            'voice' => ReadinessClamp::paceEaseNote(),
        ]);
});

/**
 * `$clampVoice` is fetched for TODAY's date alone
 * ({@see \App\Services\Run\Plan\ClampVoiceReader::clampVoiceFor()}), but every
 * day in the rendered range is built with the same value. A past eased day
 * that is still uncredited must not borrow today's narration — it would name
 * the wrong day's session.
 */
it('dayPayload never attaches todays clamp voice to a different, uncredited eased day', function (): void {
    $today = Carbon::parse('2026-09-15');
    $pastDay = PlannedSession::factory()->make([
        'date' => Carbon::parse('2026-09-10'),
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'pinned' => false,
        'clamped_km' => 6.4,
    ]);

    $payload = PlanRenderer::dayPayload($pastDay, $today, null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Missed, null, "today's clamp voice, about a different day entirely.");

    expect(data_get($payload, 'eased_from.voice'))
        ->not->toBe("today's clamp voice, about a different day entirely.")
        ->toBe(ReadinessClamp::noteFor(SessionType::Tempo, ReadinessCeiling::EasyOnly));
});

/** @param  array{km: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string, avg_hr: int|null}>}  $activity */
function dayCreditNote(PlannedSession $session, Carbon $today, array $activity, PlannedSessionStatus $status): mixed
{
    return PlanRenderer::dayPayload(
        $session,
        $today,
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        $status,
        $activity,
    )['credit_note'];
}

/**
 * A long day whose distance arrived in pieces reads `partial` despite the
 * volume being there, so the row says why rather than leaving the athlete to
 * work it out from a 100% score beside a partial badge.
 */
it('dayPayload explains a long day that covered its distance in pieces', function (): void {
    $today = Carbon::parse('2026-08-10');
    $session = PlannedSession::factory()->create([
        'session_type' => SessionType::Long,
        'phase' => PlanPhase::Build,
        'date' => $today,
    ]);
    $inPieces = ['km' => 20.0, 'runs' => [['id' => 1, 'km' => 10.0, 'seconds' => 3000, 'started_at' => '06:00', 'avg_hr' => null], ['id' => 2, 'km' => 10.0, 'seconds' => 3000, 'started_at' => '17:30', 'avg_hr' => null]]];
    $inOne = ['km' => 20.0, 'runs' => [['id' => 1, 'km' => 18.0, 'seconds' => 5400, 'started_at' => '06:00', 'avg_hr' => null], ['id' => 2, 'km' => 2.0, 'seconds' => 600, 'started_at' => '17:30', 'avg_hr' => null]]];

    expect(dayCreditNote($session, $today, $inPieces, PlannedSessionStatus::Partial))->toContain('not in one run')
        ->and(dayCreditNote($session, $today, $inOne, PlannedSessionStatus::Done))->toBeNull()
        ->and(dayCreditNote($session, $today, $inPieces, PlannedSessionStatus::Done))->toBeNull();
});

it('dayPayload never asks a long day eased to an easy run for one go', function (): void {
    $session = PlannedSession::factory()->make([
        'session_type' => SessionType::Long,
        'phase' => PlanPhase::Build,
        'date' => Carbon::parse('2026-08-10'),
        'clamped_km' => 6.8,
    ]);
    $split = ['km' => 8.1, 'runs' => [['id' => 1, 'km' => 4.5, 'seconds' => 1800, 'started_at' => '06:00', 'avg_hr' => null], ['id' => 2, 'km' => 3.6, 'seconds' => 1440, 'started_at' => '17:30', 'avg_hr' => null]]];

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-12'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Partial, $split);

    expect($payload['session_type'])->toBe(SessionType::Easy->value)
        ->and($payload['credit_note'])->toBeNull();
});

it('dayPayload reports whether this athlete has flagged the day', function (): void {
    $user = User::factory()->create();
    $session = PlannedSession::factory()->create([
        'user_id' => $user->id,
        'session_type' => SessionType::Easy,
        'date' => Carbon::parse('2026-08-05'),
    ]);
    $today = Carbon::parse('2026-08-04');
    $render = fn (): array => PlanRenderer::dayPayload(
        $session,
        $today,
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        PlannedSessionStatus::Planned,
    );

    $this->actingAs($user);
    expect($render()['flagged'])->toBeFalse();

    Feedback::query()->create([
        'user_id' => $user->id,
        'subject_type' => FeedbackSubject::PlanDay,
        'subject_id' => $session->id,
        'reason' => FeedbackReason::TooHard,
    ]);
    app()->forgetScopedInstances();

    expect($render()['flagged'])->toBeTrue();
});

it('sessionDistanceKm reports what the generated segments add up to', function (): void {
    $segments = SegmentGenerator::generate(
        SessionType::Easy,
        PlanPhase::Base,
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
    );

    expect(PlanRenderer::sessionDistanceKm($segments, SessionType::Easy, 1, 20.0, 1.0, INF, null))
        ->toBe(SegmentGenerator::segmentSumKm($segments));
});

// An Interval day's reps are fixed-duration, so without paces nothing has a
// distance and the scaled budget stands in.
it('sessionDistanceKm falls back to the volume-scaled budget when no segment carries a distance', function (): void {
    $segments = SegmentGenerator::generate(
        SessionType::Interval,
        PlanPhase::Build,
        null,
        1,
        20.0,
        1.0,
        INF,
        null,
    );

    expect(SegmentGenerator::segmentSumKm($segments))->toBeNull();

    $budget = SegmentGenerator::coreKmFor(SessionType::Interval, 1, 20.0, 1.0, INF);

    expect(PlanRenderer::sessionDistanceKm($segments, SessionType::Interval, 1, 20.0, 1.0, INF, null))
        ->toBe($budget)
        ->and(PlanRenderer::sessionDistanceKm($segments, SessionType::Interval, 1, 20.0, 1.0, INF, null, 0.8))
        ->toBe(round($budget * 0.8, 1));
});

it('sessionDistanceKm does not let fallback redistribution exceed a Long ceiling', function (): void {
    expect(PlanRenderer::sessionDistanceKm(
        [],
        SessionType::Long,
        1,
        20.0,
        1.0,
        15.0,
        null,
        volumeScale: 1.35,
        longRunProgressionCapKm: 8.8,
    ))->toBe(8.8);
});

it('coreKmForSession scales by its own week\'s stamped multiplier, not a flat 1.0', function (): void {
    $session = PlannedSession::factory()->create([
        'date' => '2026-09-07',
        'session_type' => SessionType::Long,
        'phase' => PlanPhase::Build,
        'volume_multiplier' => 1.3,
    ]);

    expect(PlanRenderer::coreKmForSession($session, 20.0, INF, selfScaled: false))->toBe(round(20.0 * 1.3, 1));
});

it('applies the recent-capacity ceiling to every running session', function (): void {
    $user = User::factory()->create();
    $long = PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-07',
        'session_type' => SessionType::Long,
        'volume_multiplier' => 1.0,
    ]);
    $tempo = PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-09',
        'session_type' => SessionType::Tempo,
        'volume_multiplier' => 1.0,
    ]);

    expect(PlanRenderer::coreKmForSession($long, 20.0, INF, false, 8.8))->toBe(8.8)
        ->and(PlanRenderer::coreKmForSession($tempo, 20.0, INF, false, 8.8))->toBe(8.8);
});

it('coreKmForSession sizes every easy day of a week at the same even share', function (): void {
    $user = User::factory()->create();
    $firstEasy = PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-07',
        'session_type' => SessionType::Easy,
        'volume_multiplier' => 1.0,
    ]);
    $laterEasy = PlannedSession::factory()->for($user)->create([
        'date' => '2026-09-09',
        'session_type' => SessionType::Easy,
        'volume_multiplier' => 1.0,
    ]);

    expect(PlanRenderer::coreKmForSession($firstEasy, 20.0, INF, selfScaled: false))
        ->toBe(10.5)
        ->and(PlanRenderer::coreKmForSession($laterEasy, 20.0, INF, selfScaled: false))
        ->toBe(10.5);
});

/**
 * Two classes each declared their own `HISTORY_WEEKS = 3` for the same
 * trailing window, with nothing keeping them equal. The window belongs to the
 * recompute that needs it, so it is declared here and read from here.
 */
it('declares the trailing window once, where the ramp recompute needs it', function (): void {
    $constants = [];
    foreach ([CurrentWeekPlanBuilder::class, ComplianceScorer::class] as $class) {
        $constants = [...$constants, ...array_keys(new ReflectionClass($class)->getConstants())];
    }

    expect($constants)->not->toContain('HISTORY_WEEKS')
        ->and(PlanRenderer::HISTORY_WEEKS)->toBe(3);
});

/**
 * `mondayOf` in resources/js/lib/pace.ts reimplements this bucketing in local
 * wall-clock Date arithmetic. Nothing asserted the two agree, so this table is
 * the PHP half of the pair — its twin lives in resources/js/lib/pace.test.ts
 * and asserts the same dates map to the same Mondays.
 */
it('buckets cross-boundary dates into the same Monday the frontend does', function (): void {
    $expected = [
        '2026-01-01' => '2025-12-29', // year boundary, Thursday
        '2027-01-03' => '2026-12-28', // year boundary, Sunday
        '2028-02-29' => '2028-02-28', // leap day
        '2026-03-08' => '2026-03-02', // northern DST start
        '2026-11-01' => '2026-10-26', // northern DST end
        '2026-10-04' => '2026-09-28', // southern DST start
        '2026-12-31' => '2026-12-28',
    ];

    foreach ($expected as $date => $monday) {
        expect(Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString())->toBe($monday, $date);
    }
});

it('dayPayload quotes a stopped run on elapsed pace', function (): void {
    $user = User::factory()->create();
    $session = PlannedSession::factory()->for($user)->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Easy,
    ]);
    $run = Activity::factory()->for($user)->create();
    $detail = ActivityDetail::factory()->for($run)->create([
        'start_date_local' => Carbon::parse('2026-08-10 07:00:00'),
        'distance' => 10_000.0,
        'moving_time' => 3_300,
        'elapsed_time' => 3_600,
    ]);
    $activity = app(SessionMatcher::class)->activityByDate($user, Carbon::parse('2026-08-10'), Carbon::parse('2026-08-10'))['2026-08-10'];

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done, $activity);

    expect($payload['ran_pace_sec_per_km'])->toBe(360)
        ->and($payload['ran_pace_sec_per_km'])->toBe((int) $detail->paceSecPerKm())
        ->and(data_get($payload, 'activities.0.seconds'))->toBe(3_600);
});

/**
 * The day payload's `ran_pace_sec_per_km` is computed over the identical
 * runs `SessionMatcher::creditedKm()` grades the km with, not re-derived
 * at the render site — a Tempo day is one effort, so it reads the best
 * single run's own pace rather than blending in a second, unrelated run.
 */
it("dayPayload computes a Tempo day's ran pace from its best single run only", function (): void {
    $user = User::factory()->create();
    $session = PlannedSession::factory()->for($user)->make([
        'date' => '2026-08-10',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
    ]);

    $best = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($best)->create([
        'start_date_local' => Carbon::parse('2026-08-10 07:00:00'),
        'distance' => 18_000.0,
        'moving_time' => 5_400,
        'elapsed_time' => 5_400,
    ]);
    $other = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($other)->create([
        'start_date_local' => Carbon::parse('2026-08-10 17:00:00'),
        'distance' => 5_000.0,
        'moving_time' => 1_000,
        'elapsed_time' => 1_000,
    ]);

    $activity = app(SessionMatcher::class)->activityByDate($user, Carbon::parse('2026-08-10'), Carbon::parse('2026-08-10'))['2026-08-10'];

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done, $activity);

    // The second, faster 5km run never enters a tempo's one-effort grade.
    expect($payload['ran_pace_sec_per_km'])->toBe(300)
        ->and($payload['actual_km'])->toBe(23.0)
        ->and($payload['credited_km'])->toBe(18.0);
});

/**
 * An Easy day sums what the whole day added up to — the same rule
 * `SessionMatcher::creditedKm()` grades it with — so its ran pace divides
 * the combined elapsed time by the combined distance rather than either run's
 * own pace.
 */
it("dayPayload computes an Easy day's ran pace from the whole day, not one run", function (): void {
    $user = User::factory()->create();
    $session = PlannedSession::factory()->for($user)->make([
        'date' => '2026-08-11',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Easy,
    ]);

    $morning = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($morning)->create([
        'start_date_local' => Carbon::parse('2026-08-11 07:00:00'),
        'distance' => 6_000.0,
        'moving_time' => 1_800,
        'elapsed_time' => 1_800,
    ]);
    $evening = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($evening)->create([
        'start_date_local' => Carbon::parse('2026-08-11 18:00:00'),
        'distance' => 4_000.0,
        'moving_time' => 1_600,
        'elapsed_time' => 1_600,
    ]);

    $activity = app(SessionMatcher::class)->activityByDate($user, Carbon::parse('2026-08-11'), Carbon::parse('2026-08-11'))['2026-08-11'];

    $payload = PlanRenderer::dayPayload($session, Carbon::parse('2026-08-11'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Done, $activity);

    // 3,400s over the combined 10km — neither run's own pace (300 or 400 sec/km) on its own.
    expect($payload['ran_pace_sec_per_km'])->toBe(340);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array{km: float, runs: list<array{id: int, km: float, seconds: int|null, started_at: string, avg_hr: int|null}>}|null  $activity
 * @return array<string, mixed>
 */
function resultNotePayload(Carbon $today, array $attributes, PlannedSessionStatus $status = PlannedSessionStatus::Overreached, ?array $activity = null): array
{
    return PlanRenderer::dayPayload(
        PlannedSession::factory()->create([
            'session_type' => SessionType::Easy,
            'phase' => PlanPhase::Build,
            'date' => $today->copy()->subDay(),
            'intent_verdict' => IntentVerdict::TooHard,
            ...$attributes,
        ]),
        $today,
        null,
        [],
        null,
        1,
        20.0,
        1.0,
        INF,
        RENDERER_PACES,
        $status,
        $activity,
    );
}

it('dayPayload reads an overreached day as ran hot only when intent, not distance, overreached it', function (): void {
    $today = Carbon::parse('2026-08-10');
    $pace = ['basis' => 'pace', 'pace_sec' => 407, 'ceiling_pace_sec' => 408];

    expect(resultNotePayload($today, ['compliance_score' => 103, 'intent_evidence' => $pace])['ran_hot'])->toBeTrue()
        ->and(resultNotePayload($today, ['compliance_score' => 140, 'intent_evidence' => $pace])['ran_hot'])->toBeFalse()
        ->and(resultNotePayload($today, ['compliance_score' => 103, 'intent_verdict' => IntentVerdict::Hit])['ran_hot'])->toBeFalse();
});

it('dayPayload explains a run against the advice shown in the grading\'s own words', function (array $attributes, PlannedSessionStatus $status, ?string $expected): void {
    expect(resultNotePayload(Carbon::parse('2026-08-10'), $attributes, $status)['result_note'])->toBe($expected);
})->with([
    'unplanned hard effort on an easy day' => [
        ['compliance_score' => 103, 'intent_evidence' => ['basis' => 'pace', 'pace_sec' => 380, 'ceiling_pace_sec' => 408, 'stimulus_family' => 'hard']],
        PlannedSessionStatus::Overreached,
        'an unplanned hard effort, harder than the easy effort the day asked for; averaged 6:20/km, quicker than the easy limit of 6:48/km.',
    ],
    'eased tempo completed anyway' => [
        ['compliance_score' => 100, 'intent_evidence' => ['eased_from' => 'tempo', 'original_completed' => 'controlled', 'concern' => 'mild', 'stimulus_family' => 'threshold', 'stimulus_minutes' => 20, 'stimulus_source' => 'laps']],
        PlannedSessionStatus::Done,
        'tempo completed, though it exceeded the recovery advice shown; about 20 minutes of threshold effort were measured from laps.',
    ],
    'strong concern' => [
        ['compliance_score' => 100, 'intent_evidence' => ['eased_from' => 'tempo', 'original_completed' => 'controlled', 'concern' => 'strong']],
        PlannedSessionStatus::Done,
        'the hard session went ahead against advice to rest or go easy after reported pain, illness or severe fatigue.',
    ],
    'unknown effort' => [
        ['compliance_score' => 100, 'intent_verdict' => IntentVerdict::Unknown, 'intent_evidence' => []],
        PlannedSessionStatus::Done,
        "this run's data can't tell how the effort went, so the day counts its distance only.",
    ],
    'easy day over the heart-rate cap' => [
        ['compliance_score' => 103, 'intent_evidence' => ['basis' => 'heart_rate', 'hr_cap_bpm' => 150, 'over_cap_minutes' => 12.0, 'over_cap_limit_minutes' => 10.0, 'egregious' => 0]],
        PlannedSessionStatus::Overreached,
        'it ran harder than the easy effort the day asked for. two easy days like it in one week cost the following week a quality session.',
    ],
    'easy day far over the heart-rate cap' => [
        ['compliance_score' => 103, 'intent_evidence' => ['basis' => 'heart_rate', 'hr_cap_bpm' => 150, 'over_cap_minutes' => 35.0, 'over_cap_limit_minutes' => 10.0, 'egregious' => 1]],
        PlannedSessionStatus::Overreached,
        'it ran harder than the easy effort the day asked for. it went far enough over to cost the following week a quality session on its own.',
    ],
    'marathon-pace long run over the heart-rate cap' => [
        ['session_type' => SessionType::Long, 'prescribed_hard_minutes' => 20, 'prescribed_pace_band' => PaceBand::Marathon, 'compliance_score' => 103, 'intent_evidence' => ['basis' => 'heart_rate', 'hr_cap_bpm' => 150, 'over_cap_minutes' => 35.0, 'over_cap_limit_minutes' => 10.0, 'egregious' => 1]],
        PlannedSessionStatus::Overreached,
        'it ran harder than the easy effort the day asked for.',
    ],
    'a plain hit' => [
        ['compliance_score' => 100, 'intent_verdict' => IntentVerdict::Hit, 'intent_evidence' => []],
        PlannedSessionStatus::Done,
        null,
    ],
    'not run yet' => [
        ['intent_verdict' => null],
        PlannedSessionStatus::Planned,
        null,
    ],
]);

it('dayPayload quotes the card\'s elapsed pace in the result note, naming the hill-adjusted one only when it differs', function (): void {
    $today = Carbon::parse('2026-08-10');
    $render = fn (int $elapsedTime): mixed => resultNotePayload(
        $today,
        ['compliance_score' => 103, 'intent_evidence' => ['basis' => 'pace', 'pace_sec' => 380, 'ceiling_pace_sec' => 408]],
        PlannedSessionStatus::Overreached,
        ['km' => 8.0, 'runs' => [['id' => 1, 'km' => 8.0, 'seconds' => $elapsedTime, 'started_at' => '06:00', 'avg_hr' => null]]],
    )['result_note'];

    expect($render(3_056))->toBe('it ran harder than the easy effort the day asked for; averaged 6:22/km, quicker than the easy limit of 6:48/km.')
        ->and($render(3_200))->toBe('it ran harder than the easy effort the day asked for; averaged 6:40/km; effort-adjusted for hills that is 6:20/km, quicker than the easy limit of 6:48/km.');
});

it('dayPayload paces a tempo day eased to easy over every run the judge graded, not the best one', function (): void {
    $payload = resultNotePayload(
        Carbon::parse('2026-08-10'),
        ['session_type' => SessionType::Tempo, 'compliance_score' => 103, 'intent_evidence' => ['basis' => 'pace', 'pace_sec' => 384, 'ceiling_pace_sec' => 408, 'effective_type' => 'easy']],
        PlannedSessionStatus::Overreached,
        ['km' => 10.0, 'runs' => [
            ['id' => 1, 'km' => 8.0, 'seconds' => 2_880, 'started_at' => '06:00', 'avg_hr' => null],
            ['id' => 2, 'km' => 2.0, 'seconds' => 960, 'started_at' => '17:00', 'avg_hr' => null],
        ]],
    );

    expect($payload['ran_pace_sec_per_km'])->toBe(384)
        ->and($payload['credited_km'])->toBe(10.0)
        ->and($payload['result_note'])->toBe('it ran harder than the easy effort the day asked for; averaged 6:24/km, quicker than the easy limit of 6:48/km.');
});

it('dayPayload answers a judged tempo in its blocks, and keeps the block figures off the result note', function (): void {
    $payload = resultNotePayload(
        Carbon::parse('2026-08-10'),
        ['session_type' => SessionType::Tempo, 'compliance_score' => 100, 'intent_evidence' => [
            'block_minutes' => 20, 'target_pace_sec' => 363, 'blocks_prescribed' => 2, 'blocks_at_pace' => 2,
            'block_paces' => '329,350', 'block_targets' => '363,363', 'block_pace_sec' => 339, 'basis' => 'pace', 'control' => 'excessive',
        ]],
        PlannedSessionStatus::Overreached,
        ['km' => 7.3, 'runs' => [['id' => 1, 'km' => 7.3, 'seconds' => 2_825, 'started_at' => '06:00', 'avg_hr' => 158]]],
    );

    expect($payload['ran_label'])->toBe('2 × 10 min at 5:39/km')
        ->and($payload['result_note'])->toBe('the first block ran well past the effort it asked for; the second held near target.');
});

it('dayPayload answers an easy day in heart rate beside its pace, and nothing on a day not yet run', function (): void {
    $today = Carbon::parse('2026-08-10');
    $run = ['km' => 8.0, 'runs' => [['id' => 1, 'km' => 8.0, 'seconds' => 3_296, 'started_at' => '06:00', 'avg_hr' => 141]]];

    expect(resultNotePayload($today, ['compliance_score' => 100, 'intent_verdict' => IntentVerdict::Hit, 'intent_evidence' => ['basis' => 'pace', 'pace_sec' => 412, 'ceiling_pace_sec' => 408]], PlannedSessionStatus::Done, $run)['ran_label'])
        ->toBe('avg 141 bpm · 6:52/km')
        ->and(resultNotePayload($today, ['intent_verdict' => null], PlannedSessionStatus::Planned)['ran_label'])->toBeNull();
});

it('dayPayload names the tilt that lengthened a long run, and none once the cap swallows it', function (): void {
    $session = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'fall_off_tilt' => FallOffTilt::Endurance,
    ]);
    $payload = fn (float $capKm): array => PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), null, [], 10_000.0, 1, 20.0, 1.0, $capKm, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload(INF)['fall_off_tilt'])->toBe('endurance')
        ->and($payload(INF)['asked_km'])->toBe(22.0)
        ->and($payload(20.0)['fall_off_tilt'])->toBeNull()
        ->and($payload(20.0)['asked_km'])->toBe(20.0);
});

it('dayPayload names the tilt behind a quality day only while that day is shown as written', function (): void {
    $tempo = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Threshold,
        'fall_off_tilt' => FallOffTilt::Endurance,
    ]);
    $keptEasy = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 0,
        'fall_off_tilt' => FallOffTilt::Speed,
    ]);
    $untilted = PlannedSession::factory()->make(['date' => '2026-08-12', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Tempo]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 10_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload($tempo)['fall_off_tilt'])->toBe('endurance')
        ->and($payload($keptEasy)['fall_off_tilt'])->toBeNull()
        ->and($payload($untilted)['fall_off_tilt'])->toBeNull();
});

it('sizes a past tilted long run from its own row, so a later regrade reads the same km', function (): void {
    $week = collect([
        PlannedSession::factory()->make(['date' => '2026-08-04', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy, 'volume_multiplier' => 1.0]),
        PlannedSession::factory()->make(['date' => '2026-08-09', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Long, 'volume_multiplier' => 1.0, 'fall_off_tilt' => FallOffTilt::Endurance]),
    ]);

    expect(PlanRenderer::plannedKmByDate($week, 20.0, INF, false))->toBe([
        '2026-08-04' => SegmentGenerator::coreKmFor(SessionType::Easy, 1, 20.0, 1.0, INF),
        '2026-08-09' => 22.0,
    ]);
});

it('dayPayload names the race a goal-pace session rehearses, at the goal pace, only while it is shown as written', function (): void {
    $context = ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 300, 'kind' => '10k', 'band' => 'on_track'];
    $goalPace = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => $context,
    ]);
    $keptEasy = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 0,
        'prescription_race_context' => $context,
    ]);
    $supportedMarathon = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Tempo,
        'prescribed_hard_minutes' => 20,
        'prescribed_pace_band' => PaceBand::Marathon,
        'prescribed_pace_sec_per_km' => 320,
        'prescription_race_context' => ['distance_m' => 42_195, 'goal_pace_sec_per_km' => 300, 'kind' => 'marathon'],
    ]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 10_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
    $work = array_values(array_filter(arrayOf($payload($goalPace)['segments']), static fn (mixed $segment): bool => data_get($segment, 'pace_label') !== 'easy'));

    expect($payload($goalPace)['goal_pace'])->toBe('10k')
        ->and(array_unique(array_column($work, 'key')))->toBe(['interval'])
        ->and(array_unique(array_column($work, 'pace_sec_per_km')))->toBe([300])
        ->and($payload($keptEasy)['goal_pace'])->toBeNull()
        ->and($payload($supportedMarathon)['goal_pace'])->toBeNull()
        ->and(PlanRenderer::goalPaceKindOf($goalPace, SessionType::Easy))->toBeNull();
});

it('dayPayload marks stepping-stone work that closes at an ambitious goal\'s pace, and hands narration that goal pace', function (): void {
    $session = fn (string $band, ?int $finalPace): PlannedSession => PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 306,
        'prescription_race_context' => array_filter(['distance_m' => 10_000, 'goal_pace_sec_per_km' => 306, 'kind' => '10k', 'band' => $band, 'final_pace_sec_per_km' => $finalPace]),
    ]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 10_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload($session('ambitious', 296))['closes_at_goal_pace'])->toBeTrue()
        ->and($payload($session('ambitious', 296))['stepping_stone'])->toBeTrue()
        ->and($payload($session('unsupported', null))['closes_at_goal_pace'])->toBeFalse()
        ->and($payload($session('on_track', null))['closes_at_goal_pace'])->toBeFalse()
        ->and(PlanRenderer::goalPaceForNarration($session('ambitious', 296), SessionType::Interval))->toBe(['stepping_stone' => '10k', 'closing_goal_pace_formatted' => '4:56'])
        ->and(PlanRenderer::goalPaceForNarration($session('unsupported', null), SessionType::Interval))->toBe(['stepping_stone' => '10k']);
});

it('dayPayload names a fast-finish long run by the race and source of its fast block\'s pace, only while it is shown as written', function (): void {
    $session = fn (int $hardMinutes, string $source = 'supported'): PlannedSession => PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Long,
        'prescribed_hard_minutes' => $hardMinutes,
        'prescribed_pace_band' => $hardMinutes > 0 ? PaceBand::Threshold : null,
        'prescribed_pace_sec_per_km' => $hardMinutes > 0 ? 290 : null,
        'prescription_race_context' => $hardMinutes > 0 ? ['kind' => 'fast_finish', 'race_kind' => '5k', 'distance_m' => 5_000, 'pace_kind' => '10k', 'pace_source' => $source] : null,
    ]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 5_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload($session(20))['fast_finish'])->toBe(['pace_kind' => '10k', 'pace_source' => 'supported'])
        ->and($payload($session(20))['goal_pace'])->toBeNull()
        ->and($payload($session(20, 'goal'))['fast_finish'])->toBe(['pace_kind' => '10k', 'pace_source' => 'goal'])
        ->and($payload($session(0))['fast_finish'])->toBeNull()
        ->and(PlanRenderer::fastFinishOf($session(20), SessionType::Easy))->toBeNull()
        ->and(PlanRenderer::fastFinishForNarration($session(20), SessionType::Long))->toBe(['fast_finish' => ['pace_kind' => '10k', 'pace_source' => 'supported', 'minutes' => 20, 'pace_formatted' => '4:50']])
        ->and(PlanRenderer::fastFinishForNarration($session(0), SessionType::Long))->toBe([]);
});

it('dayPayload names the pace a marathon race long\'s work runs at, only while it is shown as written', function (): void {
    $session = fn (array $context, ?int $pace = 330, int $hardMinutes = 40): PlannedSession => PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Long,
        'prescribed_hard_minutes' => $hardMinutes,
        'prescribed_pace_band' => $hardMinutes > 0 ? PaceBand::Marathon : null,
        'prescribed_pace_sec_per_km' => $hardMinutes > 0 ? $pace : null,
        'prescription_race_context' => ['distance_m' => 42_195, 'goal_pace_sec_per_km' => 330, 'kind' => 'marathon', ...$context],
    ]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 42_195.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload($session(['band' => 'on_track']))['race_long'])->toBe(['pace_kind' => 'marathon', 'pace_source' => 'goal'])
        ->and($payload($session(['band' => 'unsupported']))['race_long'])->toBe(['pace_kind' => 'marathon', 'pace_source' => 'stepping_stone'])
        ->and($payload($session([]))['race_long'])->toBe(['pace_kind' => 'marathon', 'pace_source' => 'goal'])
        ->and($payload($session([], 345))['race_long'])->toBe(['pace_kind' => 'marathon', 'pace_source' => 'supported'])
        ->and($payload($session([], null))['race_long'])->toBe(['pace_kind' => 'marathon', 'pace_source' => 'goal'])
        ->and($payload($session([], 330, 0))['race_long'])->toBeNull()
        ->and($payload($session(['band' => 'unsupported']))['goal_pace'])->toBeNull()
        ->and(PlanRenderer::raceLongOf($session(['band' => 'on_track']), SessionType::Easy))->toBeNull()
        ->and(PlanRenderer::raceLongForNarration($session(['band' => 'unsupported']), SessionType::Long))->toBe(['race_long' => ['pace_kind' => 'marathon', 'pace_source' => 'stepping_stone', 'minutes' => 40, 'pace_formatted' => '5:30']])
        ->and(PlanRenderer::raceLongForNarration($session([], 330, 0), SessionType::Long))->toBe([]);
});

it('dayPayload names a time trial, sized as the trial alone at the aim, only while it is shown as written', function (): void {
    $trial = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0],
    ]);
    $payload = PlanRenderer::dayPayload($trial, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect($payload['time_trial'])->toBe(['distance_m' => 5_000, 'aim_time_sec' => 1_500])
        ->and($payload['goal_pace'])->toBeNull()
        ->and($payload['distance_km'])->toBe(5.0)
        ->and(array_column(arrayOf($payload['segments']), 'key'))->toBe(['main'])
        ->and(PlanRenderer::timeTrialOf($trial, SessionType::Easy))->toBeNull()
        ->and(PlanRenderer::timeTrialForNarration(['distance_m' => 10_000, 'aim_time_sec' => 3_125]))->toBe(['distance_km' => 10.0, 'aim_time' => '52:05']);
});

it('dayPayload names a baseline trial with no aim, with no pacing, and narrates it with no aim', function (): void {
    $trial = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Base,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 30,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => null,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 0],
    ]);
    $payload = PlanRenderer::dayPayload($trial, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, null, PlannedSessionStatus::Planned);

    expect($payload['time_trial'])->toBe(['distance_m' => 5_000, 'aim_time_sec' => null])
        ->and($payload['pacing'])->toBeNull()
        ->and($payload['distance_km'])->toBe(5.0)
        ->and($payload['purpose'])->toBe('a first all-out 5K, so the plan learns your fitness and sets your paces from it.')
        ->and(PlanRenderer::dayPayload($trial->forceFill(['prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'retry' => 1]]), Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, null, PlannedSessionStatus::Planned)['purpose'])
        ->toBe('another go at your baseline 5K, so the plan can set your paces from it.')
        ->and(PlanRenderer::timeTrialForNarration(['distance_m' => 5_000, 'aim_time_sec' => null]))->toBe(['distance_km' => 5.0, 'aim_time' => null]);
});

it('dayPayload paces a time trial over its km at its own position, or the default', function (?int $stored, int $position): void {
    $trial = PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0],
        'pacing_position' => $stored,
    ]);
    $payload = PlanRenderer::dayPayload($trial, Carbon::parse('2026-08-10'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);

    expect(data_get($payload, 'pacing.position'))->toBe($position)
        ->and(array_column(arrayOf(data_get($payload, 'pacing.splits')), 'time_sec'))->toBe(array_map(fn (PlannedSplit $split): int => $split->timeSec, PacingStrategy::splits(5_000, 1_500, $position)))
        ->and(PlanRenderer::pacingOf($trial, SessionType::Easy, Carbon::parse('2026-08-10'), null, null, null))->toBeNull();
})->with([
    'set by the athlete' => [4, 4],
    'left alone' => [null, PacingStrategy::DEFAULT_POSITION],
]);

it('dayPayload paces race day over the goal time at the race\'s position, and no other day', function (): void {
    $raceDay = PlannedSession::factory()->make([
        'date' => '2026-12-20',
        'phase' => PlanPhase::Taper,
        'session_type' => SessionType::Race,
        'race_distance_m' => 21_097,
        'prescribed_hard_minutes' => 0,
    ]);
    $payload = PlanRenderer::dayPayload($raceDay, Carbon::parse('2026-12-20'), null, [], 21_097.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, raceGoalTimeSec: 7_200, racePacingPosition: -3);
    $splits = arrayOf(data_get($payload, 'pacing.splits'));

    expect(data_get($payload, 'pacing.position'))->toBe(-3)
        ->and($splits)->toHaveCount(22)
        ->and(array_sum(array_column($splits, 'time_sec')))->toBe(7_200)
        ->and(data_get($payload, 'segments.0.pace_sec_per_km'))->toBe(341)
        ->and(PlanRenderer::pacingOf($raceDay, SessionType::Race, Carbon::parse('2026-12-20'), 21_097.0, null, -3))->toBeNull()
        ->and(PlanRenderer::pacingOf(PlannedSession::factory()->make(['session_type' => SessionType::Easy]), SessionType::Easy, Carbon::parse('2026-12-20'), 21_097.0, 7_200, -3))->toBeNull();
});

it('pacingForNarration names the strategy by its direction, the spread as a magnitude and every km pace', function (int $position, string $strategy, ?float $spread, string $first, string $last): void {
    $pacing = ['position' => $position, 'splits' => PlanRenderer::splitsByPosition(10_000, 3_660)[$position]];
    $narrated = PlanRenderer::pacingForNarration($pacing);

    expect($narrated['strategy'])->toBe($strategy)
        ->and($narrated['first_km_pace'])->toBe($first)
        ->and($narrated['last_km_pace'])->toBe($last)
        ->and($narrated['km_paces'])->toHaveCount(10)
        ->and($narrated['km_paces'][0])->toBe($first)
        ->and($narrated['km_paces'][9])->toBe($last)
        ->and(array_filter($narrated['km_paces'], static fn (string $pace): bool => ! preg_match('/^\d:\d{2}$/', $pace)))->toBe([])
        ->and(array_key_exists('spread_pct', $narrated))->toBe($spread !== null)
        ->and($narrated['spread_pct'] ?? null)->toBe($spread);
})->with([
    'negative' => [-1, 'negative split', 0.5, '6:08', '6:04'],
    'even' => [0, 'even', null, '6:06', '6:06'],
    'positive' => [3, 'positive split', 1.5, '6:01', '6:11'],
]);

it('dayPayload lets a time trial take a new position only while it is planned today or later, with every position\'s splits', function (string $date, PlannedSessionStatus $status, bool $editable): void {
    $trial = PlannedSession::factory()->make([
        'date' => $date,
        'phase' => PlanPhase::Build,
        'session_type' => SessionType::Interval,
        'status' => $status,
        'prescribed_hard_minutes' => 25,
        'prescribed_pace_band' => PaceBand::Interval,
        'prescribed_pace_sec_per_km' => 300,
        'prescription_race_context' => ['kind' => 'time_trial', 'distance_m' => 5_000, 'aim_time_sec' => 1_500, 'retry' => 0],
    ]);
    $pacing = arrayOf(PlanRenderer::dayPayload($trial, Carbon::parse('2026-08-12'), null, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, $status)['pacing']);

    expect($pacing['editable'])->toBe($editable)
        ->and(array_keys(arrayOf($pacing['by_position'])))->toBe(range(-6, 6))
        ->and(data_get($pacing, 'by_position.3'))->toBe(array_map(fn (PlannedSplit $split): array => $split->toArray(), PacingStrategy::splits(5_000, 1_500, 3)))
        ->and(data_get($pacing, 'by_position.-1'))->toBe($pacing['splits']);
})->with([
    'today' => ['2026-08-12', PlannedSessionStatus::Planned, true],
    'ahead' => ['2026-08-14', PlannedSessionStatus::Planned, true],
    'passed' => ['2026-08-11', PlannedSessionStatus::Planned, false],
    'run' => ['2026-08-12', PlannedSessionStatus::Done, false],
]);

it('dayPayload gives race day its splits alone, with no slider', function (): void {
    $raceDay = PlannedSession::factory()->make([
        'date' => '2026-12-20',
        'phase' => PlanPhase::Taper,
        'session_type' => SessionType::Race,
        'race_distance_m' => 10_000,
        'prescribed_hard_minutes' => 0,
    ]);

    expect(array_keys(arrayOf(PlanRenderer::dayPayload($raceDay, Carbon::parse('2026-12-19'), null, [], 10_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned, raceGoalTimeSec: 3_000)['pacing'])))
        ->toBe(['position', 'splits']);
});

it('dayPayload marks goal-pace work at an unsupported goal\'s stepping-stone pace, and only that', function (): void {
    $session = fn (string $band): PlannedSession => PlannedSession::factory()->make([
        'date' => '2026-08-12',
        'phase' => PlanPhase::Peak,
        'session_type' => SessionType::Interval,
        'prescribed_hard_minutes' => 16,
        'prescribed_pace_band' => PaceBand::Threshold,
        'prescribed_pace_sec_per_km' => 291,
        'prescription_race_context' => ['distance_m' => 10_000, 'goal_pace_sec_per_km' => 291, 'kind' => '10k', 'band' => $band],
    ]);
    $payload = fn (PlannedSession $s): array => PlanRenderer::dayPayload($s, Carbon::parse('2026-08-10'), null, [], 10_000.0, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
    $steppingStone = $payload($session('unsupported'));
    $work = array_values(array_filter(arrayOf($steppingStone['segments']), static fn (mixed $segment): bool => data_get($segment, 'pace_label') !== 'easy'));

    expect($steppingStone['goal_pace'])->toBe('10k')
        ->and($steppingStone['stepping_stone'])->toBeTrue()
        ->and(array_unique(array_column($work, 'pace_sec_per_km')))->toBe([291])
        ->and($payload($session('on_track'))['stepping_stone'])->toBeFalse()
        ->and(PlanRenderer::goalPaceForNarration($session('unsupported'), SessionType::Interval))->toBe(['stepping_stone' => '10k'])
        ->and(PlanRenderer::goalPaceForNarration($session('on_track'), SessionType::Interval))->toBe(['goal_pace' => '10k'])
        ->and(PlanRenderer::goalPaceForNarration($session('unsupported'), SessionType::Easy))->toBe([]);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array{session_type: SessionType, segments: list<SessionSegment>, core_km: float, note: string}|null  $clamp
 * @return array<string, mixed>
 */
function explainedDay(array $attributes, ?array $clamp = null): array
{
    $session = PlannedSession::factory()->make(['date' => '2026-08-10', 'phase' => PlanPhase::Build, 'session_type' => SessionType::Easy, ...$attributes]);

    return PlanRenderer::dayPayload($session, Carbon::parse('2026-08-10'), $clamp, [], null, 1, 20.0, 1.0, INF, RENDERER_PACES, PlannedSessionStatus::Planned);
}

const RENDERER_TEMPO = ['session_type' => SessionType::Tempo, 'prescribed_hard_minutes' => 12, 'prescribed_pace_band' => PaceBand::Threshold, 'prescribed_pace_sec_per_km' => 270];

it('gives the reason\'s line while the session shown still bears it out', function (array $attributes, ?string $why): void {
    expect(explainedDay($attributes)['prescription_why'])->toBe($why);
})->with([
    'work cut to fit' => [[...RENDERER_TEMPO, 'prescription_reason' => PrescriptionReason::DayDistance], 'a shorter set. your recent runs are too short for the full one.'],
    'kept easy' => [['prescription_reason' => PrescriptionReason::UnmeasuredHardRun], "kept easy. a hard run this week couldn't be measured, so the plan leaves room for it."],
    'a work reason on an easy day' => [['prescription_reason' => PrescriptionReason::Progressed], null],
    'a kept-easy reason beside work' => [[...RENDERER_TEMPO, 'prescription_reason' => PrescriptionReason::HardDaySpacing], null],
    'the budget row says it' => [['prescription_reason' => PrescriptionReason::BudgetSpent, 'prescription_budget' => ['cap_minutes' => 60, 'left_minutes' => 4, 'needed_minutes' => 20]], null],
    'no reason' => [[], null],
]);

it('gives no reason for the dose on a day eased to something else', function (): void {
    $segments = SegmentGenerator::generate(SessionType::Easy, PlanPhase::Build, null, 1, 20.0, 1.0, INF, RENDERER_PACES);
    $clamp = ['session_type' => SessionType::Easy, 'segments' => $segments, 'core_km' => 8.0, 'note' => 'Clamped for low readiness.'];

    $payload = explainedDay([...RENDERER_TEMPO, 'prescription_reason' => PrescriptionReason::DayDistance], $clamp);

    expect($payload['eased_from'])->not->toBeNull()
        ->and($payload['prescription_why'])->toBeNull();
});

it('names the two-hard-day count on the day it made easy, and on no other', function (PrescriptionReason $reason, ?string $why): void {
    expect(explainedDay(['prescription_reason' => $reason])['hard_day_why'])->toBe($why);
})->with([
    'session' => [PrescriptionReason::HardDaysFull, 'this week already has two hard days, so this one is easy.'],
    'fast finish' => [PrescriptionReason::NoFastFinishHardDays, 'this week already has two hard days, so this one is easy.'],
    'spacing' => [PrescriptionReason::HardDaySpacing, null],
]);

it('reads what the hard-minute budget took off a day', function (array $attributes, ?array $change): void {
    expect(explainedDay(['prescription_budget' => ['cap_minutes' => 60, 'left_minutes' => 12, 'needed_minutes' => 20], ...$attributes])['budget_change'])->toBe($change);
})->with([
    'untouched' => [['prescription_budget' => null], null],
    'trimmed' => [[...RENDERER_TEMPO, 'prescription_reason' => PrescriptionReason::EasyTimeReserve], ['label' => 'work', 'from' => '20 min', 'to' => '12 min', 'why' => "48 of this week's 60 hard min are spent or booked, which leaves 12 for this one."]],
    'turned easy' => [['prescription_reason' => PrescriptionReason::BudgetSpent], ['label' => 'work', 'from' => '20 hard min', 'to' => 'easy', 'why' => "48 of this week's 60 hard min are spent or booked, so this one stays easy."]],
    'fast finish dropped' => [['session_type' => SessionType::Long, 'prescription_reason' => PrescriptionReason::NoFastFinishBudget], ['label' => 'finish', 'from' => '20 min', 'to' => 'easy', 'why' => "48 of this week's 60 hard min are spent or booked. the 20-min fast finish doesn't fit."]],
    'trimmed, then shown with no work' => [['prescription_reason' => PrescriptionReason::EasyTimeReserve], null],
]);
