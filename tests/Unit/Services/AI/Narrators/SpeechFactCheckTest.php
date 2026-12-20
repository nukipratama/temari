<?php

declare(strict_types=1);

use App\Enums\IntentVerdict;
use App\Services\AI\Narrators\SpeechFactCheck;

/** @return array<string, mixed> */
function speechFacts(): array
{
    return [
        'get_run_summary' => ['distance_km' => 7.33, 'pace_sec_per_km' => 386.9, 'pace_formatted' => '6:27', 'elapsed_time_formatted' => '48:20'],
        'get_hr_share' => ['z3_pct' => 60.2],
        'get_planned_sessions' => ['days' => [[
            'distance_km' => 7.3,
            'target_pace_formatted' => '6:03',
            'intent' => 'the hard block ran well past the effort it asked for',
            'intent_detail' => 'best 20-minute stretch averaged 5:35/km, well quicker than the 6:03/km target pace',
        ]]],
    ];
}

it('accepts a speech whose paces, distances and shares all come from the tools, at the precision quoted', function (): void {
    $speech = '7.3 km all told, the block at 5:35/km against a 6:03 target, 60% of it in Z3, done in 48:20.';

    expect(SpeechFactCheck::complaint($speech, speechFacts(), IntentVerdict::TooHard))->toBeNull();
});

it('accepts a quote of a planned km pace and rejects one the plan never set', function (string $speech, bool $accepted): void {
    $facts = ['get_planned_sessions' => ['days' => [['pacing_plan' => [
        'strategy' => 'negative split',
        'spread_pct' => 0.5,
        'first_km_pace' => '6:08',
        'last_km_pace' => '6:04',
        'km_paces' => ['6:08', '6:07', '6:04'],
    ]]]]];

    expect(SpeechFactCheck::complaint($speech, $facts, null) === null)->toBe($accepted);
})->with([
    'the opening km target' => ['the plan opened at 6:08 and the run opened there.', true],
    'a pace the plan never set' => ['the plan opened at 6:15 and the run opened there.', false],
]);

it('rejects a distance, pace or share no tool returned', function (string $speech, string $figure): void {
    expect(SpeechFactCheck::complaint($speech, speechFacts(), null))
        ->toContain($figure)
        ->toContain('no tool returned')
        ->toStartWith('Rewrite the title, body and caption: ');
})->with([
    'derived distance' => ['you went 0.9 km past the plan.', '0.9'],
    'made-up pace' => ['you held 5:50/km through the block.', '5:50'],
    'made-up share' => ['72% of it sat in Z3.', '72'],
]);

it('keeps the sourced figures when one tool value cannot be encoded', function (mixed $unencodable): void {
    $facts = [...speechFacts(), 'get_weather' => ['summary' => $unencodable]];

    expect(SpeechFactCheck::complaint('7.3 km at 6:27, 60% in Z3.', $facts, null))->toBeNull();
})->with([
    'invalid UTF-8' => ["\xB1\x31"],
    'not a number' => [NAN],
]);

it('reads a list of three-digit recoveries as separate figures, not one comma-grouped number', function (): void {
    $facts = [...speechFacts(), 'get_laps' => [
        'rep_paces' => array_fill(0, 10, '4:30'),
        'recovery_sec' => array_fill(0, 10, 120),
    ]];

    expect(SpeechFactCheck::complaint('10 reps at 4:30, 7.3 km all told.', $facts, null))->toBeNull();
});

it('leaves figures other than paces, distances and shares to the prompt', function (): void {
    expect(SpeechFactCheck::complaint('25°C, 12 straight weeks, 3 runs this week.', speechFacts(), null))->toBeNull();
});

it('rejects a speech that turns the verdict around', function (IntentVerdict $verdict, string $speech): void {
    expect(SpeechFactCheck::complaint($speech, speechFacts(), $verdict))
        ->toContain('get_planned_sessions');
})->with([
    'too hard read as easy' => [IntentVerdict::TooHard, 'this one came in easier than written.'],
    'missed read as too hard' => [IntentVerdict::Missed, 'it ran harder than the plan asked.'],
    'hit read as too hard' => [IntentVerdict::Hit, 'you went harder than planned.'],
    'hit read as too easy' => [IntentVerdict::Hit, 'it came in softer than asked.'],
]);

it('accepts a speech that tells the verdict the same way round', function (?IntentVerdict $verdict, string $speech): void {
    expect(SpeechFactCheck::complaint($speech, speechFacts(), $verdict))->toBeNull();
})->with([
    'too hard' => [IntentVerdict::TooHard, 'the block ran harder than the day asked.'],
    'missed' => [IntentVerdict::Missed, 'it came in easier than written.'],
    'unjudged day' => [IntentVerdict::Unknown, 'it came in easier than written.'],
    'no plan' => [null, 'harder than planned, maybe.'],
    'not about the plan' => [IntentVerdict::Hit, 'the heat made it harder than it looked.'],
]);

it('accepts the start time a tool returned, quoted without its seconds', function (): void {
    $facts = ['get_run_summary' => ['started_at_local' => '2026-10-15 06:00:00', 'pace_formatted' => '6:37']];

    expect(SpeechFactCheck::complaint('6:37/km at 6:00 a.m., and already warm.', $facts, null))->toBeNull();
});

it('accepts an afternoon start quoted on a 12-hour clock', function (): void {
    $facts = ['get_run_summary' => ['started_at_local' => '2026-10-13 17:30:00']];

    expect(SpeechFactCheck::complaint('out at 5:30 p.m. in 33°C.', $facts, null))->toBeNull()
        ->and(SpeechFactCheck::complaint('out at 17:30 in 33°C.', $facts, null))->toBeNull();
});

/**
 * @param  list<string>  $paces
 * @return array<string, mixed>
 */
function splitFacts(array $paces): array
{
    return ['get_km_splits' => ['per_km' => array_map(
        static fn (string $pace, int $index): array => ['km' => $index + 1, 'pace' => $pace],
        $paces,
        array_keys($paces),
    )]];
}

it('rejects a speech that calls the pacing even over km splits that spread past 4%', function (string $speech): void {
    expect(SpeechFactCheck::complaint($speech, splitFacts(['6:30', '6:45', '7:00']), null))
        ->toContain('pace was not even: km splits ran 6:30 to 7:00')
        ->toStartWith('Rewrite the title, body and caption: ');
})->with([
    'almost perfectly even' => ['The run was almost perfectly even from the first km to the last.'],
    'even pace' => ['An even pace the whole way.'],
    'evenly paced' => ['A run that was evenly paced throughout.'],
    'paced evenly' => ['You paced evenly and it showed.'],
    'even splits' => ['Even splits across the run.'],
    'even split' => ['That was an even split.'],
    'nearly even' => ['Nearly even for the whole stretch.'],
    'dead even' => ['Dead even from start to finish.'],
    'pretty even' => ['Pretty even, all things considered.'],
    'stayed even' => ['The pace stayed even until the end.'],
    'held even' => ['You held even through the middle.'],
    'in the title line' => ["a steady, even pace\n\nThe body says little else."],
]);

it('accepts a speech that calls the pacing even over splits within 4%, or says nothing of the kind', function (string $speech, array $paces): void {
    /** @var list<string> $paces */
    expect(SpeechFactCheck::complaint($speech, splitFacts($paces), null))->toBeNull();
})->with([
    'a 2% spread called an even pace' => ['An even pace, km after km.', ['6:30', '6:34', '6:38']],
    'a spread of exactly 4%' => ['An even pace, km after km.', ['6:15', '6:30']],
    'even though' => ['The first km was slow, even though the road was flat.', ['6:30', '7:00']],
    'the evening' => ['Out in the evening, nearly evening already.', ['6:30', '7:00']],
    'even harder' => ['It felt almost even harder than the splits say.', ['6:30', '7:00']],
    'even more' => ['The last km was pretty even more than the rest.', ['6:30', '7:00']],
    'uneven' => ['An uneven pace, quick then slow.', ['6:30', '7:00']],
    'not even' => ['The pace was not even at all.', ['6:30', '7:00']],
    'not even, with a contraction' => ["That wasn't an even pace.", ['6:30', '7:00']],
    'a fade named plainly' => ['The pace faded from 6:30 to 7:00.', ['6:30', '7:00']],
]);

it('skips the even-pace check on a run with fewer than 2 full km', function (array $facts): void {
    expect(SpeechFactCheck::complaint('An even pace the whole way.', $facts, null))->toBeNull();
})->with([
    'one full km' => [splitFacts(['6:30'])],
    'no per_km rows' => [['get_km_splits' => ['per_km' => null]]],
    'no km splits tool result' => [[]],
    'unreadable paces' => [splitFacts(['6:30', 'n/a'])],
]);
