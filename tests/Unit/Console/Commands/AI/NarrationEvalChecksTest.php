<?php

declare(strict_types=1);

use App\Console\Commands\AI\NarrationEvalChecks;

/**
 * @param  array<string, mixed>  $evidence
 * @param  array{required?: list<string>, forbidden?: list<string>}  $direction
 * @return array{outcome_labels: ?string, raw_enum: ?string, markdown: ?string, numbers: ?string, direction: ?string}
 */
function evalChecks(string $text, array $evidence = [], array $direction = []): array
{
    return NarrationEvalChecks::run($text, $evidence, $direction);
}

it('passes a clean answer on every check', function (): void {
    $evidence = ['get_planned_sessions' => ['distance_km' => 8.0, 'intent_detail' => 'averaged 7:30/km']];
    $direction = ['required' => ['easy'], 'forbidden' => ['harder than']];

    $results = evalChecks('8 km, easy the whole way at 7:30/km.', $evidence, $direction);

    expect(array_filter($results))->toBe([]);
});

it('fails the direction check on an inverted answer', function (): void {
    $direction = ['forbidden' => ['too hard|harder than|quicker than']];

    $results = evalChecks('ran harder than the easy day asked for.', [], $direction);

    expect($results['direction'])->toContain('harder than')
        ->and(array_filter($results, fn (?string $reason, string $check): bool => $check !== 'direction' && $reason !== null, ARRAY_FILTER_USE_BOTH))->toBe([]);
});

it('fails the direction check when no required wording appears', function (): void {
    $results = evalChecks('a day on the board.', [], ['required' => ['faster|quicker']]);

    expect($results['direction'])->toContain('none of');
});

it('fails the raw enum guard on a leaked enum value', function (): void {
    $results = evalChecks('the session came back too_hard today.');

    expect($results['raw_enum'])->toContain('too_hard');
});

it('allows bold but not backticks, since markdown is part of the voice', function (): void {
    expect(evalChecks('a **solid** day.')['markdown'])->toBeNull()
        ->and(evalChecks('a `solid` day.')['markdown'])->not->toBeNull();
});

it('fails the numbers check on a figure the evidence never held', function (): void {
    $evidence = ['run' => ['distance_km' => 8.0, 'pace_formatted' => '7:30']];

    expect(evalChecks('12.4 km at 7:30.', $evidence)['numbers'])->toContain('12.4')
        ->and(evalChecks('8 km at 7:30.', $evidence)['numbers'])->toBeNull();
});

it('accepts a rounded figure and a quoted string figure in the numbers check', function (): void {
    $evidence = ['run' => ['distance_km' => 7.9, 'intent_detail' => 'only 2 of 5 reps']];

    expect(evalChecks('8 km, only 2 of 5.', $evidence)['numbers'])->toBeNull();
});

it('fails the outcome label check on a verdict label', function (): void {
    expect(evalChecks('the pace sat easy, so it missed the hit mark.')['outcome_labels'])->not->toBeNull();
});

it('leaves markdown out of the outcome label check', function (): void {
    expect(evalChecks('a **solid** day.')['outcome_labels'])->toBeNull();
});

it('accepts a pace or duration derived as the difference of two evidence values', function (): void {
    $evidence = ['run' => ['first_half_pace' => '6:38', 'second_half_pace' => '6:51', 'splits' => ['6:40', '6:41', '6:43']]];

    expect(evalChecks('it faded 0:13 per km, and the splits swung 0:01 then 0:02.', $evidence)['numbers'])->toBeNull();
});

it('accepts a figure rounded to the nearest ten', function (): void {
    expect(evalChecks('cadence sat around 160.', ['run' => ['cadence' => 161]])['numbers'])->toBeNull();
});

it('still fails an invented figure that no difference or rounding explains', function (): void {
    $evidence = ['run' => ['first_half_pace' => '6:38', 'second_half_pace' => '6:51', 'cadence' => 161, 'distance_km' => 8.0]];

    expect(evalChecks('it faded 0:20 per km.', $evidence)['numbers'])->toContain('0:20')
        ->and(evalChecks('cadence sat around 175.', $evidence)['numbers'])->toContain('175')
        ->and(evalChecks('12.4 km today.', $evidence)['numbers'])->toContain('12.4');
});

it('derives differences from paces and durations only, never from plain numbers', function (): void {
    $evidence = ['run' => ['cadence' => [158, 171]]];

    expect(evalChecks('it faded 0:13 per km.', $evidence)['numbers'])->toContain('0:13')
        ->and(evalChecks('cadence climbed 13 steps.', $evidence)['numbers'])->toContain('13');
});
