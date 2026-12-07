<?php

declare(strict_types=1);

use App\Enums\Badge;
use App\Enums\IntentVerdict;
use App\Enums\PlannedSessionStatus;
use App\Enums\Rarity;
use App\Enums\SessionType;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\PlannedSession;
use App\Models\RunCard;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisType;
use App\Services\AI\Narrators\NarrationContent;
use App\Services\AI\Narrators\OutcomeLabels;
use App\Services\AI\RuleBased\RuleBasedRunInsights;
use App\Services\AI\RuleBased\RuleBasedNarrationFiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

function fillerRow(AnalysisType $type, int $subjectId, ?string $discriminator = null): Analysis
{
    $row = new Analysis();
    $row->analysis_type = $type;
    $row->subject_id = $subjectId;
    $row->discriminator = $discriminator;

    return $row;
}

/** @param  list<string>  $badges */
function seededCard(Rarity $rarity, string $move, array $badges = [], float $distance = 8000.0, int $id = 1): RunCard
{
    $activity = new Activity()->setRelation('detail', new ActivityDetail()->forceFill(['distance' => $distance]));

    return new RunCard()
        ->forceFill(['id' => $id, 'rarity' => $rarity, 'special_move' => $move, 'badges' => $badges])
        ->setRelation('activity', $activity);
}

function expectCasedByLength(string $text): void
{
    $sentences = preg_split('/(?<=[.!?])\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    assert(is_array($sentences));
    expect($sentences)->not->toBeEmpty();

    foreach ($sentences as $sentence) {
        $first = mb_substr(ltrim($sentence, '*'), 0, 1);
        if (in_array($first, ['"', '\''], true)) {
            continue;
        }

        if (count($sentences) === 1) {
            expect($first)->not->toMatch('/\p{Lu}/u');
        } else {
            expect($first)->not->toMatch('/\p{Ll}/u');
        }
    }
}

function expectHeadlineThenBody(string $text): void
{
    $paragraphs = explode("\n\n", $text);
    $headline = array_shift($paragraphs);

    expectCasedByLength($headline);
    expectCasedByLength(implode(' ', $paragraphs));
}

function monthlyRunForFiller(User $user, string $date, float $distance): void
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse($date),
        'distance' => $distance,
    ]);
}

it('weaves the card context (move or distance) into the flavor', function (): void {
    $card = seededCard(Rarity::Epic, 'Threshold Hold', [], 10_010.0);

    $flavor = app(RuleBasedNarrationFiller::class)->cardFlavorFor($card);

    // Every template carries either the move name or the formatted distance.
    expect($flavor)
        ->toBeString()
        ->and(str_contains($flavor, 'Threshold Hold') || str_contains($flavor, '10.0'))
        ->toBeTrue();
});

it('is deterministic for the same card', function (): void {
    $card = seededCard(Rarity::Rare, 'Steady Tempo');
    $filler = app(RuleBasedNarrationFiller::class);

    $first = $filler->cardFlavorFor($card);
    $second = $filler->cardFlavorFor($card);

    expect($first)->toBe($second);
});

it('varies the flavor across rarities', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);
    $flavors = collect(Rarity::cases())
        ->map(fn (Rarity $r): RunCard => seededCard($r, $r->value . ' Move'))
        ->map(fn (RunCard $c): string => $filler->cardFlavorFor($c));

    // Distinct pools per rarity + distinct moves → no two cards read the same.
    expect($flavors->unique()->count())->toBe(5);
});

it('appends a badge coda when the card carries a known badge', function (): void {
    $card = seededCard(Rarity::Uncommon, 'Closing Kick', [Badge::NegativeSplit->value]);

    $flavor = app(RuleBasedNarrationFiller::class)->cardFlavorFor($card);

    expect($flavor)->toContain('Second half');
});

it('appends the headwind badge coda', function (): void {
    $card = seededCard(Rarity::Uncommon, 'Wind Breaker', [Badge::Headwind->value]);

    $flavor = app(RuleBasedNarrationFiller::class)->cardFlavorFor($card);

    expect($flavor)->toContain('Headwind the whole way.');
});

it('writes every one-sentence fallback in lowercase and every longer one in sentence case', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    for ($id = 0; $id < 8; $id++) {
        expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::ProfileVoice, $id)));
        expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::WeeklyRecap, 999_000 + $id)));
        expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $id)));
        expectHeadlineThenBody($filler->fillFor(fillerRow(AnalysisType::TrendRead, $id)));
        expectHeadlineThenBody($filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, $id)));
    }

    expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::CardFlavor, 999_999)));
    expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::PostRunSpeech, 999_999)));
});

it('cases a ran week by its sentence count across every template and closer', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    foreach (['fresh', 'optimal', 'fatigued', 'overreaching', null] as $status) {
        for ($i = 0; $i < 6; $i++) {
            $snapshot = WeeklySnapshot::factory()->create(['distance_km' => 20.0 + $i, 'runs' => 1 + $i, 'form_status' => $status]);

            expectCasedByLength($filler->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id)));
        }
    }
});

it('cases the post-run speech by its sentence count across a long feed', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    for ($i = 1; $i <= 60; $i++) {
        $detail = new ActivityDetail()->forceFill(['distance' => 3000.0 + ($i * 137.0), 'stream_summary' => [], 'weather_temp_c' => 24, 'weather_rain_detected' => $i % 3 === 0]);

        expectCasedByLength($filler->postRunSpeechFor($detail, $i));
    }
});

it('cases a card flavor by its sentence count, with and without a badge coda', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    foreach (Rarity::cases() as $rarity) {
        for ($id = 1; $id <= 20; $id++) {
            expectCasedByLength($filler->cardFlavorFor(seededCard($rarity, "Move {$id}", [], 4000.0 + ($id * 211.0), $id)));
            expectCasedByLength($filler->cardFlavorFor(seededCard($rarity, "Move {$id}", [Badge::NegativeSplit->value], 4000.0 + ($id * 211.0), $id)));
        }
    }
});

it('falls back to a flat line when the card is missing', function (): void {
    $flavor = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::CardFlavor, 999_999));

    expect($flavor)->toBe('a quiet session, filed anyway.');
});

it('varies the ecosystem briefing voices by seed deterministically', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    $voiceA = $filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, 1));
    $voiceB = $filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, 2));
    $voiceAAgain = $filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, 1));

    expect($voiceA)->toBe($voiceAAgain)
        ->and($voiceA)->not->toBe($voiceB);
});

it('uses a post-run briefing when a detailed run lands against a credited plan row', function (): void {
    $user = User::factory()->create();
    foreach ([5_000, 5_000] as $distance) {
        $activity = Activity::factory()->for($user)->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => Carbon::today(),
            'distance' => $distance,
        ]);
    }
    PlannedSession::factory()->for($user)->create([
        'date' => Carbon::today()->toDateString(),
        'session_type' => SessionType::Tempo,
        'status' => PlannedSessionStatus::Partial,
        'prescribed_km' => 8.0,
        'compliance_score' => 63,
        'distance_score' => 63,
        'intent_verdict' => IntentVerdict::Hit,
    ]);

    $copy = app(RuleBasedNarrationFiller::class)->fillFor(
        fillerRow(AnalysisType::BriefingMascotVoice, $user->id, Carbon::today()->toDateString()),
    );

    expect($copy)
        ->toContain('10.0 km logged, 5.0 km credited against 8.0 km planned')
        ->toContain('distance partial')
        ->toContain('the session did the job it was written for')
        ->and($copy)->not->toContain('intent hit')
        ->toMatch('/recovery/i')
        ->and($copy)->not->toMatch('/easy tempo/i');
});

it("states each month's distance, run count, longest run, and volume band", function (): void {
    $user = User::factory()->create();
    monthlyRunForFiller($user, '2026-04-04 06:00:00', 5000.0);
    monthlyRunForFiller($user, '2026-05-03 06:00:00', 7000.0);
    monthlyRunForFiller($user, '2026-05-17 06:00:00', 12_500.0);
    monthlyRunForFiller($user, '2026-06-07 06:00:00', 10_000.0);
    $filler = app(RuleBasedNarrationFiller::class);

    $april = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-04'));
    $may = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-05'));
    $june = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-06'));

    expect($april)->toContain('5.0 km')
        ->and($april)->toMatch('/\b1 (run|session)\b/')
        ->and($april)->not->toMatch('/\b1 (runs|sessions)\b/')
        ->and($april)->toMatch('/longest/i')
        ->and($may)->toContain('19.5 km')
        ->and($may)->toMatch('/\b2 (runs|sessions)\b/')
        ->and($may)->toContain('12.5 km')
        ->and($may)->toContain('above your usual month')
        ->and($may)->not->toBe($april)
        ->and($june)->toContain('usual month')
        ->and($june)->not->toMatch('/(above|below) your usual month/');
});

it('is deterministic for the same subject and discriminator', function (): void {
    $user = User::factory()->create();
    monthlyRunForFiller($user, '2026-03-08 06:00:00', 8200.0);
    $filler = app(RuleBasedNarrationFiller::class);

    $first = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-03'));
    $second = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-03'));

    expect($first)->toBe($second);
});

it('resolves a shorter month correctly when the clock sits on the 31st', function (): void {
    Carbon::setTestNow('2026-10-31');
    $user = User::factory()->create();
    monthlyRunForFiller($user, '2026-09-01 06:00:00', 5000.0);
    $filler = app(RuleBasedNarrationFiller::class);

    $recap = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-09'));

    expect($recap)->toContain('5.0 km')
        ->and($recap)->toMatch('/\b1 (run|session)\b/');

    Carbon::setTestNow();
});

it('resolves February correctly when the clock sits on January 31st', function (): void {
    Carbon::setTestNow('2026-01-31');
    $user = User::factory()->create();
    monthlyRunForFiller($user, '2026-02-01 06:00:00', 5000.0);
    $filler = app(RuleBasedNarrationFiller::class);

    $recap = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-02'));

    expect($recap)->toContain('5.0 km')
        ->and($recap)->toMatch('/\b1 (run|session)\b/');

    Carbon::setTestNow();
});

it('does not praise a month well below the athlete usual volume', function (): void {
    $user = User::factory()->create();
    monthlyRunForFiller($user, '2026-02-08 06:00:00', 30_000.0);
    monthlyRunForFiller($user, '2026-03-08 06:00:00', 32_000.0);
    monthlyRunForFiller($user, '2026-04-08 06:00:00', 28_000.0);
    monthlyRunForFiller($user, '2026-05-08 06:00:00', 3000.0);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(
        fillerRow(AnalysisType::MonthlyRecap, $user->id, '2026-05'),
    );

    expect($recap)->toContain('below your usual month')
        ->and($recap)->not->toContain('above your usual month')
        ->and($recap)->not->toContain('work actually banks');
});

it('keeps the subject-only seed when the discriminator is null', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    // A null discriminator must leave the seed equal to subject_id so existing
    // non-discriminated determinism (and the first-variant default) is preserved.
    $copy = $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, 0));

    expect($copy)->toBe("No dated runs found for this month. There's nothing honest to recap yet.");
});

it('returns deterministic copy for every subject-free analysis arm', function (AnalysisType $type, string $expected): void {
    $copy = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow($type, 0));

    expect($copy)->toBe($expected);
})->with([
    'briefing mascot voice' => [AnalysisType::BriefingMascotVoice, "easy tempo, 35-45 minutes.\n\nNothing quality has gone into the log since last week and your rhythm's been flat and steady the whole time, so today's the day to break that up. 10 minutes easy to warm up, 15-20 minutes a bit quicker than your usual pace, then cool down. Cadence 175+.\n\nWhat to watch: if HR climbs fast at easy pace, drop it to a 15-25 minute run-walk and stop at the cooldown. Brutal heat is reason enough to run the whole thing easy instead."],
    'weekly recap' => [AnalysisType::WeeklyRecap, "Nothing in the log this week. A gap is a gap, I'm not going to call it anything else."],
    'profile voice' => [AnalysisType::ProfileVoice, "You lean **chill** far more than pushed, and the log backs it up: regular, unhurried, never a big jump. That's a base built the slow way. The open question is when you decide to spend it."],
    'monthly recap' => [AnalysisType::MonthlyRecap, "No dated runs found for this month. There's nothing honest to recap yet."],
    'trend read' => [AnalysisType::TrendRead, "steady is the read.\n\nNothing in this window moved sharply enough to call out on its own. The rhythm held, which is its own kind of answer."],
]);

it('weaves the run distance into the post-run speech', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => 5500.0]);

    $speech = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id));

    expect($speech)->toContain('5.5 km');
});

it('does not cycle the post-run speech in lockstep with consecutive activity ids', function (): void {
    // Regression for the demo feed's most visible defect: with the raw
    // sequential activity id as the pool seed, every 6th run in the History
    // feed rendered the byte-identical line. Consecutive real ids must land
    // on a scattered, not rhythmic, set of phrases.
    $lines = [];
    for ($i = 0; $i < 18; $i++) {
        $activity = Activity::factory()->create();
        ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => 8000.0]);
        $lines[] = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id));
    }

    expect(count(array_unique($lines)))->toBeGreaterThanOrEqual(8);
});

it('renders the same post-run speech every time for one activity', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => 7400.0]);
    $filler = app(RuleBasedNarrationFiller::class);

    $first = $filler->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id));
    $second = $filler->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id));

    expect($first)->toBe($second);
});

it('keeps the post-run speech distinct and inside the narrated register across a long feed scroll', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);
    $details = [];
    for ($i = 0; $i < 300; $i++) {
        $details[$i + 1] = new ActivityDetail()->forceFill([
            'distance' => 3000.0 + ($i * 137.0),
            'stream_summary' => [],
            'weather_temp_c' => 24,
            'weather_rain_detected' => false,
        ]);
    }
    $linesFor = fn (): array => array_map(
        fn (int $activityId): string => $filler->postRunSpeechFor($details[$activityId], $activityId),
        array_keys($details),
    );

    $lines = $linesFor();

    expect(count(array_unique($lines)))->toBeGreaterThanOrEqual(285);
    foreach ($lines as $line) {
        expect($line)->not->toContain('—')
            ->and($line)->not->toMatch('/\bAI\b/')
            ->and($line)->not->toMatch('/\b[A-Z]{3,}\b/')
            ->and($line)->not->toContain('!');
    }

    // The opener and closer slots are salted separately, so the only variation
    // left when the distance is constant is the slot pairing itself.
    foreach ($details as $detail) {
        $detail->distance = 8000.0;
    }

    expect(count(array_unique($linesFor())))->toBeGreaterThanOrEqual(150);
});

it('keeps the widened common flavor pool inside the narrated register', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);
    $flavors = [];
    for ($i = 0; $i < 40; $i++) {
        $flavors[] = $filler->cardFlavorFor(seededCard(Rarity::Common, "Move {$i}", [], 4000.0 + ($i * 211.0), $i + 1));
    }

    foreach ($flavors as $flavor) {
        expect($flavor)->not->toContain('—')
            ->and($flavor)->not->toMatch('/\bAI\b/')
            ->and($flavor)->not->toMatch('/\b[A-Z]{3,}\b/');
    }

    expect(count(array_unique($flavors)))->toBeGreaterThanOrEqual(30);
});

it('falls back to a flat post-run speech when the activity detail is missing', function (): void {
    $speech = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, 999_999));

    expect($speech)->toBe("Done. That one's in the log.");
});

it('carries the run-insight claims read off the run itself beside the post-run speech', function (): void {
    $activity = Activity::factory()->create();
    $detail = ActivityDetail::factory()->create([
        'activity_id' => $activity->id,
        'average_cadence' => 85.0,
        'average_heartrate' => 150.0,
        'distance' => 5000.0,
        'stream_summary' => ['drift_metric_version' => 2, 'steady_effort_decoupling_pct' => 6.5],
    ]);

    $expected = RuleBasedRunInsights::claims($detail->refresh());
    $speech = nonNull(NarrationContent::fromStored(app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id))));

    expect($expected)->not->toBe([])
        ->and($speech->title)->toBeNull()
        ->and($speech->body)->toBe(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($detail, $activity->id))
        ->and($speech->claims)->toBe($expected);
});

it('fills no run insight, the retired type', function (): void {
    expect(fn (): string => app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::RunInsight, 1)))
        ->toThrow(LogicException::class, 'RunInsight is retired');
});

it('fills no plan clamp voice row, since the line is served on read', function (): void {
    expect(fn (): string => app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PlanClampVoice, 1)))
        ->toThrow(LogicException::class, 'PlanClampVoice is served on read');
});

it('weaves the snapshot real numbers into the weekly recap', function (): void {
    $snapshot = WeeklySnapshot::factory()->create([
        'distance_km' => 24.6,
        'runs' => 4,
        'form_status' => 'fatigued',
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->toContain('24.6')
        ->and($recap)->toMatch('/\b4 (runs|sessions|times)\b/')
        ->and($recap)->toContain('illness, poor sleep or under-fuelling')
        ->and($recap)->not->toContain('how you feel');
});

function scoredRunForFiller(User $user, string $date): void
{
    $activity = Activity::factory()->for($user)->create();
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse($date),
        'trimp_edwards' => 80.0,
    ]);
}

it('surfaces a scored week past the form-known date that is missing its form_status', function (): void {
    $log = Log::spy();
    $user = User::factory()->create();
    scoredRunForFiller($user, '2026-06-01 07:00:00');

    $snapshot = WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => '2026-08-09',
        'distance_km' => 44.7,
        'runs' => 5,
        'weekly_trimp' => 310.0,
        'form_status' => null,
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->toContain('No usual week yet to compare it with.');
    $log->shouldHaveReceived('warning')
        ->with('narrator.recap.form_status_missing', Mockery::on(
            fn (array $context): bool => $context['snapshot_id'] === $snapshot->id && $context['runs'] === 5,
        ))
        ->once();
});

it('does not log for a ran week with no scored run', function (): void {
    $log = Log::spy();

    $snapshot = WeeklySnapshot::factory()->create([
        'distance_km' => 44.7,
        'runs' => 5,
        'weekly_trimp' => null,
        'form_status' => null,
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->toContain('No usual week yet to compare it with.');
    $log->shouldNotHaveReceived('warning');
});

it('does not log for a scored week inside the first 42 days of the athlete\'s load history', function (): void {
    $log = Log::spy();
    $user = User::factory()->create();
    scoredRunForFiller($user, '2026-08-03 07:00:00');

    $snapshot = WeeklySnapshot::factory()->for($user)->create([
        'week_ending' => '2026-09-13',
        'distance_km' => 30.0,
        'runs' => 4,
        'weekly_trimp' => 250.0,
        'form_status' => null,
    ]);

    app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    $log->shouldNotHaveReceived('warning');
});

it('does not log for a normally-resolved form_status', function (): void {
    $log = Log::spy();

    $snapshot = WeeklySnapshot::factory()->create([
        'distance_km' => 24.6,
        'runs' => 4,
        'form_status' => 'optimal',
    ]);

    app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    $log->shouldNotHaveReceived('warning');
});

it('does not praise a week that is well below the athlete\'s usual', function (): void {
    $userId = WeeklySnapshot::factory()->create(['week_ending' => '2026-08-02', 'distance_km' => 30.0])->user_id;
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-09', 'distance_km' => 32.0]);
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-16', 'distance_km' => 28.0]);

    $snapshot = WeeklySnapshot::factory()->create([
        'user_id' => $userId,
        'week_ending' => '2026-08-23',
        'distance_km' => 1.3,
        'runs' => 1,
        'form_status' => 'optimal',
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->not->toContain('Right around your usual week.')
        ->and($recap)->not->toContain('above your usual week')
        ->and($recap)->toContain('not a verdict on it');
});

it('keeps the usual-week line for a week in the athlete\'s usual range', function (): void {
    $userId = WeeklySnapshot::factory()->create(['week_ending' => '2026-08-02', 'distance_km' => 30.0])->user_id;
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-09', 'distance_km' => 32.0]);
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-16', 'distance_km' => 28.0]);

    $snapshot = WeeklySnapshot::factory()->create([
        'user_id' => $userId,
        'week_ending' => '2026-08-23',
        'distance_km' => 29.0,
        'runs' => 4,
        'form_status' => 'optimal',
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->toContain('usual week')
        ->and($recap)->not->toContain('above your usual week')
        ->and($recap)->not->toContain('below your usual week');
});

it('reads a week well above the athlete\'s usual as a big week', function (): void {
    $userId = WeeklySnapshot::factory()->create(['week_ending' => '2026-08-02', 'distance_km' => 20.0])->user_id;
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-09', 'distance_km' => 22.0]);
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-16', 'distance_km' => 18.0]);

    $snapshot = WeeklySnapshot::factory()->create([
        'user_id' => $userId,
        'week_ending' => '2026-08-23',
        'distance_km' => 45.0,
        'runs' => 6,
        'form_status' => 'optimal',
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->not->toContain('Right around your usual week.')
        ->and($recap)->toContain('above your usual week');
});

it('pluralizes run and session for a single-run week', function (): void {
    $snapshot = WeeklySnapshot::factory()->create([
        'distance_km' => 5.0,
        'runs' => 1,
        'form_status' => 'fresh',
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->toMatch('/\b1 (run|session|time)\b/')
        ->and($recap)->not->toMatch('/\b1 (runs|sessions|times)\b/');
});

it('stores no verdict label or markdown in any post-run verdict line', function (IntentVerdict $verdict, SessionType $type, array $evidence): void {
    $user = User::factory()->create();
    ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create([
        'start_date_local' => Carbon::today(),
        'distance' => 8_000,
    ]);
    PlannedSession::factory()->for($user)->create([
        'session_type' => $type,
        'date' => Carbon::today()->toDateString(),
        'status' => PlannedSessionStatus::Done,
        'prescribed_km' => 8.0,
        'intent_verdict' => $verdict,
        'intent_evidence' => $evidence,
    ]);
    $read = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, $user->id, Carbon::today()->toDateString()));

    expect(OutcomeLabels::labelIn($read))->toBeFalse()
        ->and($read)->not->toMatch('/\*|(?<!\w)_|_(?!\w)|`/');
})->with([
    'easy hit' => [IntentVerdict::Hit, SessionType::Easy, ['pace_sec' => 449, 'ceiling_pace_sec' => 408, 'basis' => 'pace']],
    'easy too hard' => [IntentVerdict::TooHard, SessionType::Easy, ['pace_sec' => 380, 'ceiling_pace_sec' => 408, 'basis' => 'pace']],
    'tempo missed' => [IntentVerdict::Missed, SessionType::Tempo, ['block_minutes' => 20.0, 'target_pace_sec' => 300]],
    'interval hit' => [IntentVerdict::Hit, SessionType::Interval, ['reps_prescribed' => 5, 'target_pace_sec' => 270]],
    'unknown' => [IntentVerdict::Unknown, SessionType::Interval, []],
]);

it('adds a real-signal coda to the post-run speech (negative split)', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create([
        'activity_id' => $activity->id,
        'distance' => 8000.0,
        'stream_summary' => ['negative_split' => true],
        'weather_temp_c' => 24,
        'weather_rain_detected' => false,
    ]);

    $speech = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id));

    expect($speech)->toContain('8.0 km')
        ->and($speech)->toContain('Second half actually got faster');
});

it('uses km-less flavor templates when the card has no distance', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => null]);
    $card = RunCard::factory()->create([
        'activity_id' => $activity->id,
        'rarity' => Rarity::Common,
        'special_move' => 'Langkah Tenang',
        'badges' => [],
    ]);

    $flavor = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::CardFlavor, $card->id));

    // No GPS distance, so no rendered "km" number leaks into the copy.
    expect($flavor)->not->toContain('km')
        ->and($flavor)->toContain('Langkah Tenang');
});

it('omits the badge coda when the card carries only unknown badges', function (): void {
    $known = seededCard(Rarity::Rare, 'Known session', [Badge::Speedster->value]);
    $unknown = seededCard(Rarity::Rare, 'Mystery session', ['not_a_real_badge']);
    $filler = app(RuleBasedNarrationFiller::class);

    $withCoda = $filler->cardFlavorFor($known);
    $withoutCoda = $filler->cardFlavorFor($unknown);

    // Known badge appends a coda sentence; unknown badge appends nothing, so the
    // bare-base copy is strictly shorter than its sibling's badge-decorated copy.
    expect($withCoda)->toContain('Sub-5 per km.')
        ->and($withoutCoda)->not->toContain('Sub-5 per km.');
});

it('keeps all copy free of em-dashes', function (): void {
    $card = seededCard(Rarity::Legendary, 'Personal Best', [Badge::LongSlowDistance->value], 42_195.0);
    $filler = app(RuleBasedNarrationFiller::class);

    $samples = [
        $filler->cardFlavorFor($card),
        $filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, $card->id)),
    ];

    foreach ($samples as $sample) {
        expect($sample)->not->toContain('—');
    }
});

it('words every stored form status as fresh, steady or heavy with no diagnosis', function (string $status): void {
    $snapshot = WeeklySnapshot::factory()->create([
        'distance_km' => 24.6,
        'runs' => 4,
        'form_status' => $status,
    ]);

    $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

    expect($recap)->not->toMatch('/overreach|fatigue|fitness|injur|sore|readiness/i');
})->with(['fresh', 'optimal', 'fatigued', 'overreaching']);

it('gives overreaching and fatigued weeks the same heavy closer', function (): void {
    $closer = static function (string $status): string {
        $snapshot = WeeklySnapshot::factory()->create(['distance_km' => 24.6, 'runs' => 4, 'form_status' => $status]);
        $recap = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));

        return substr($recap, (int) strpos($recap, 'Your recent running is above'));
    };

    expect($closer('overreaching'))->toBe($closer('fatigued'))
        ->and($closer('fatigued'))->toContain('under-fuelling');
});

it('words each heart-rate badge coda as what the badge measured, the run\'s average against max', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);

    $easy = $filler->cardFlavorFor(seededCard(Rarity::Common, 'All Out', [Badge::EasyMiles->value]));
    $allOut = $filler->cardFlavorFor(seededCard(Rarity::Common, 'Red Line', [Badge::AllOut->value]));

    expect($easy)->toContain('Average heart rate stayed in easy territory.')
        ->and($easy)->not->toContain('never climbed')
        ->and($allOut)->toContain('Average heart rate sat close to your max.')
        ->and($allOut)->not->toContain('HR stayed high');
});

it('says a hot card ran in heat without claiming the worst of the day, in more than one way', function (): void {
    $filler = app(RuleBasedNarrationFiller::class);
    $codas = array_map(
        fn (int $id): string => $filler->cardFlavorFor(seededCard(Rarity::Common, 'Hot Lap', [Badge::HeatTamer->value], id: $id)),
        range(1, 12),
    );

    expect(implode(' ', $codas))->not->toContain('worst heat of the day')
        ->and(count(array_unique(array_map(fn (string $flavor): string => substr($flavor, (int) strrpos(rtrim($flavor, '.'), '.')), $codas))))->toBeGreaterThan(1);
});

it('closes a week with no load balance yet on its volume, never on a steady read it cannot make', function (): void {
    $alone = WeeklySnapshot::factory()->create(['week_ending' => '2026-08-02', 'distance_km' => 20.0, 'runs' => 3, 'form_status' => null]);
    $userId = WeeklySnapshot::factory()->create(['week_ending' => '2026-08-02', 'distance_km' => 20.0])->user_id;
    WeeklySnapshot::factory()->create(['user_id' => $userId, 'week_ending' => '2026-08-09', 'distance_km' => 20.0]);
    $recaps = [];
    foreach (range(0, 7) as $week) {
        $snapshot = WeeklySnapshot::factory()->create([
            'user_id' => $userId,
            'week_ending' => Carbon::parse('2026-08-16')->addWeeks($week)->toDateString(),
            'distance_km' => 20.0,
            'runs' => 3,
            'form_status' => null,
        ]);
        $recaps[] = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $snapshot->id));
    }
    $first = app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::WeeklyRecap, $alone->id));

    expect($first)->toContain('No usual week yet')
        ->and(implode(' ', [$first, ...$recaps]))->not->toContain("That's the read")
        ->and(implode(' ', $recaps))->not->toContain('Steady.')
        ->and(count(array_unique(array_map(fn (string $recap): string => substr($recap, (int) strpos($recap, '. ') + 2), $recaps))))->toBeGreaterThan(2);
});

it('varies the usual-month closer and never claims where the work banks', function (): void {
    $user = User::factory()->create();
    foreach (range(1, 9) as $month) {
        monthlyRunForFiller($user, sprintf('2026-%02d-05 06:00:00', $month), 10_000.0);
    }
    $filler = app(RuleBasedNarrationFiller::class);
    $closers = array_map(
        fn (int $month): string => $filler->fillFor(fillerRow(AnalysisType::MonthlyRecap, $user->id, sprintf('2026-%02d', $month))),
        range(3, 9),
    );

    expect(implode(' ', $closers))->not->toContain('actually banks')
        ->and(count(array_unique(array_map(fn (string $recap): string => substr($recap, (int) strrpos(rtrim($recap, '.'), '.')), $closers))))->toBeGreaterThan(1);
});

it('writes a run too short to read anything into as a short line with no claims, for its story and its card', function (): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => 210.0, 'moving_time' => 120]);
    $filler = app(RuleBasedNarrationFiller::class);

    $speech = nonNull(NarrationContent::fromStored($filler->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id))));
    $card = $filler->cardFlavorFor(seededCard(Rarity::Common, 'Blip', [Badge::EasyMiles->value], distance: 210.0));

    expect($speech->body)->toBe('0.2 km, a quick one. Too short to read anything into.')
        ->and($speech->claims)->toBe([])
        ->and($card)->toBe('a 0.2 km blip, nothing to read into it.');
});

it('writes a short run with no distance without a dangling km', function (?float $distance): void {
    $activity = Activity::factory()->create();
    ActivityDetail::factory()->create(['activity_id' => $activity->id, 'distance' => $distance, 'moving_time' => 120]);

    $speech = nonNull(NarrationContent::fromStored(app(RuleBasedNarrationFiller::class)->fillFor(fillerRow(AnalysisType::PostRunSpeech, $activity->id))));

    $card = seededCard(Rarity::Common, 'Blip');
    $card->activity->setRelation('detail', new ActivityDetail()->forceFill(['distance' => $distance, 'moving_time' => 120]));

    expect($speech->body)->toBe('A quick one. Too short to read anything into.')
        ->and(app(RuleBasedNarrationFiller::class)->cardFlavorFor($card))->toBe('a quick blip, nothing to read into it.');
})->with(['no distance' => [null], 'a zero distance' => [0.0]]);

/** @param  list<int>  $kmSeconds */
function splitRunForFiller(User $user, string $startedAt, array $kmSeconds, ?float $heartRate): ActivityDetail
{
    $perKm = array_map(
        fn (int $seconds, int $index): array => ['km' => $index + 1, 'pace' => sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60), 'distance_m' => 1000, 'elapsed_sec' => $seconds],
        $kmSeconds,
        array_keys($kmSeconds),
    );

    return ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create([
        'start_date_local' => Carbon::parse($startedAt),
        'distance' => count($kmSeconds) * 1000.0,
        'average_heartrate' => $heartRate,
        'stream_summary' => ['per_km' => $perKm, 'negative_split' => false],
        'weather_temp_c' => 18,
        'weather_rain_detected' => false,
    ]);
}

function earlierRunsForFiller(User $user, int $count, float $heartRate): void
{
    for ($i = 1; $i <= $count; $i++) {
        splitRunForFiller($user, Carbon::parse('2026-11-30 06:30:00')->subDays($i)->toDateTimeString(), [450, 450], $heartRate);
    }
}

it('tells a run with splits and HR how its halves and its heart rate compare', function (): void {
    $user = User::factory()->create();
    earlierRunsForFiller($user, 2, 146.0);
    splitRunForFiller($user, '2026-11-20 06:30:00', [450, 450, 450], 152.0);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [448, 450, 454, 456, 458, 463], 152.0);

    $body = app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id);

    expect($body)->toContain('Average HR was 152 bpm, 4 above your 28-day average.')
        ->toContain('The second half ran 8 seconds per km slower than the first.');
    expectCasedByLength($body);
});

it('words a quicker second half, level halves and an HR under or level with the 28-day average', function (array $kmSeconds, float $heartRate, string $split, string $heart): void {
    /** @var list<int> $kmSeconds */
    $user = User::factory()->create();
    earlierRunsForFiller($user, 3, 150.0);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', $kmSeconds, $heartRate);

    expect(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id))
        ->toContain($split)
        ->toContain($heart);
})->with([
    'quicker by one second' => [[451, 450], 145.0, 'The second half ran 1 second per km quicker than the first.', 'Average HR was 145 bpm, 5 under your 28-day average.'],
    'level' => [[450, 452, 452, 450], 150.0, 'Both halves ran at the same pace.', 'Average HR was 150 bpm, level with your 28-day average.'],
]);

it('says nothing about HR until the 28-day average covers three earlier runs', function (): void {
    $user = User::factory()->create();
    earlierRunsForFiller($user, 2, 150.0);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [450, 450], 158.0);

    expect(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id))->not->toContain('HR');
});

it('counts only earlier runs that carried HR toward the three the HR line waits for', function (): void {
    $user = User::factory()->create();
    earlierRunsForFiller($user, 2, 150.0);
    splitRunForFiller($user, '2026-11-20 06:30:00', [450, 450], null);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [450, 450], 158.0);

    expect(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id))->not->toContain('HR');
});

it('leaves out the halves of a negative split, which the claims and coda already tell', function (): void {
    $user = User::factory()->create();
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [460, 455, 440, 430], 150.0);
    $run->update(['stream_summary' => [...$run->stream_summary ?? [], 'negative_split' => true]]);

    expect(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id))->not->toContain('half ran');
});

it('skips every fact the run does not carry', function (): void {
    $run = splitRunForFiller(User::factory()->create(), '2026-12-01 06:30:00', [450], null);

    $body = app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id);

    expect($body)->not->toContain('half')
        ->and($body)->not->toContain('HR')
        ->and($body)->not->toContain('asked for');
});

function judgedEasyDayForFiller(User $user, ?IntentVerdict $verdict): void
{
    PlannedSession::factory()->for($user)->create([
        'date' => '2026-12-01',
        'session_type' => SessionType::Easy,
        'status' => PlannedSessionStatus::Done,
        'prescribed_km' => 4.0,
        'intent_verdict' => $verdict,
        'intent_evidence' => $verdict === IntentVerdict::Hit ? ['pace_sec' => 452, 'ceiling_pace_sec' => 408, 'basis' => 'pace'] : [],
    ]);
}

it('never closes a day that missed its plan or ran it too hard by declaring all clear', function (IntentVerdict $verdict, bool $allClearAllowed): void {
    $user = User::factory()->create();
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [450, 450], null);
    judgedEasyDayForFiller($user, $verdict);
    $allClear = [
        'Nothing to fix here, so nothing from me.',
        'No notes.',
        'Nothing here needs untangling.',
        'Ordinary is doing most of the work here.',
        'A run like this is the base, not the highlight.',
        'Not every run needs a story attached.',
        'Consistency is mostly this, repeated.',
        "The ones you don't remember still add up.",
        "That's the kind that stacks quietly.",
    ];
    $filler = app(RuleBasedNarrationFiller::class);

    $bodies = array_map(fn (int $seed): string => $filler->postRunSpeechFor($run, $seed), range(1, 200));
    $closingAllClear = array_filter($bodies, fn (string $body): bool => array_any($allClear, fn (string $closer): bool => str_contains($body, $closer)));

    expect($bodies[0])->toContain('asked for')
        ->and($closingAllClear !== [])->toBe($allClearAllowed)
        ->and($filler->postRunSpeechFor($run, 7))->toBe($bodies[6]);
})->with([
    'too hard' => [IntentVerdict::TooHard, false],
    'missed' => [IntentVerdict::Missed, false],
    'hit' => [IntentVerdict::Hit, true],
]);

it("leads with how the run met the day's plan when the day was judged, then HR, keeping two facts", function (): void {
    $user = User::factory()->create();
    earlierRunsForFiller($user, 3, 150.0);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [448, 450, 454, 456], 154.0);
    judgedEasyDayForFiller($user, IntentVerdict::Hit);

    $body = app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id);

    expect($body)->toContain(' It stayed at the easy effort the day asked for. Average HR was 154 bpm, 4 above your 28-day average. ')
        ->and($body)->not->toContain('half ran')
        ->and($body)->not->toContain('verdict');
});

it('says nothing about the plan when the day was not judged or its data could not tell', function (?IntentVerdict $verdict): void {
    $user = User::factory()->create();
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [450, 450], null);
    judgedEasyDayForFiller($user, $verdict);

    $body = app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id);

    expect($body)->not->toContain('asked for')
        ->and($body)->not->toContain("can't tell");
})->with(['not judged' => [null], 'unknown' => [IntentVerdict::Unknown]]);

it('says nothing about the plan on a day with more than one run, since either could be the judged one', function (): void {
    $user = User::factory()->create();
    splitRunForFiller($user, '2026-12-01 17:30:00', [450, 450], null);
    $run = splitRunForFiller($user, '2026-12-01 06:30:00', [450, 450], null);
    judgedEasyDayForFiller($user, IntentVerdict::Hit);

    expect(app(RuleBasedNarrationFiller::class)->postRunSpeechFor($run, $run->activity_id))->not->toContain('asked for');
});

it('never gives two consecutive days the same briefing variant across 30 days', function (bool $withRuns): void {
    $user = User::factory()->create();
    $filler = app(RuleBasedNarrationFiller::class);
    $variants = [];
    for ($day = 0; $day < 30; $day++) {
        $date = Carbon::parse('2026-11-08')->addDays($day)->toDateString();
        if ($withRuns) {
            ActivityDetail::factory()->for(Activity::factory()->for($user)->create())->create([
                'start_date_local' => Carbon::parse($date.' 06:30:00'),
                'distance' => 5_000,
            ]);
        }
        $briefing = $filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, $user->id, $date));
        $variants[] = $withRuns ? substr($briefing, (int) strpos($briefing, "\n\n")) : $briefing;
    }

    for ($day = 1; $day < 30; $day++) {
        expect($variants[$day])->not->toBe($variants[$day - 1], "day {$day} repeats day ".($day - 1));
    }
    if ($withRuns) {
        expect($filler->postRunBriefing($user, Carbon::parse('2026-11-08')))
            ->toBe($filler->fillFor(fillerRow(AnalysisType::BriefingMascotVoice, $user->id, '2026-11-08')));
    }
})->with(['post-run briefing' => [true], 'no-run briefing' => [false]]);
