<?php

declare(strict_types=1);

use App\Enums\PlannedSessionStatus;
use App\Enums\SessionType;
use App\Models\PlannedSession;
use App\Services\Run\Plan\SessionEditRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

const EDIT_RULES_TODAY = '2026-08-12';

/** @param  array<string, mixed>  $extra */
function editRulesRow(string $date, SessionType $type, array $extra = []): PlannedSession
{
    return new PlannedSession()->forceFill([
        'user_id' => 1,
        'date' => $date,
        'session_type' => $type,
        'status' => PlannedSessionStatus::Planned,
        'skipped' => false,
        ...$extra,
    ]);
}

/**
 * Mon 10 Easy · Tue 11 Easy · Wed 12 (today) Easy · Thu 13 Rest · Fri 14 Easy · Sat 15 Rest · Sun 16 Long,
 * with Sun 9 and Mon 17 either side.
 *
 * @param  array<string, SessionType>  $overrides
 * @return Collection<int, PlannedSession>
 */
function editRulesWeek(array $overrides = []): Collection
{
    $types = [
        '2026-08-09' => SessionType::Rest,
        '2026-08-10' => SessionType::Easy,
        '2026-08-11' => SessionType::Easy,
        '2026-08-12' => SessionType::Easy,
        '2026-08-13' => SessionType::Rest,
        '2026-08-14' => SessionType::Easy,
        '2026-08-15' => SessionType::Rest,
        '2026-08-16' => SessionType::Long,
        '2026-08-17' => SessionType::Easy,
        ...$overrides,
    ];

    return collect($types)->map(fn (SessionType $type, string $date): PlannedSession => editRulesRow($date, $type))->values();
}

/** @param  Collection<int, PlannedSession>  $rows */
function editRulesDay(Collection $rows, string $date): PlannedSession
{
    return nonNull($rows->first(fn (PlannedSession $row): bool => $row->date->toDateString() === $date));
}

beforeEach(fn () => Carbon::setTestNow(EDIT_RULES_TODAY.' 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('loads the day either side of the Monday-to-Sunday week', function (): void {
    [$from, $to] = SessionEditRules::window(Carbon::parse('2026-08-14'));

    expect($from->toDateString())->toBe('2026-08-09')
        ->and($to->toDateString())->toBe('2026-08-17');
});

it('gives an unrun today move, skip and restore like a day still ahead', function (): void {
    $rows = editRulesWeek();
    $today = editRulesDay($rows, '2026-08-12');

    expect(SessionEditRules::rulesFor($today, PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => true, 'skip' => true, 'restore' => false]);

    $today->skipped = true;
    expect(SessionEditRules::rulesFor($today, PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => true, 'skip' => false, 'restore' => true]);
});

it('gives a today a run has credited no action at all', function (PlannedSessionStatus $status): void {
    $rows = editRulesWeek();

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-12'), $status, $rows, ['2026-08-12'], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => false, 'restore' => false]);
})->with([PlannedSessionStatus::Done, PlannedSessionStatus::Partial, PlannedSessionStatus::Overreached]);

it('gives an unrun past day of this week move only', function (PlannedSessionStatus $status): void {
    $rows = editRulesWeek();

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-11'), $status, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => true, 'skip' => false, 'restore' => false]);
})->with([PlannedSessionStatus::Planned, PlannedSessionStatus::Missed]);

it('keeps a credited or excused past day final', function (PlannedSessionStatus $status, bool $skipped): void {
    $rows = editRulesWeek();
    $day = editRulesDay($rows, '2026-08-11');
    $day->skipped = $skipped;

    expect(SessionEditRules::rulesFor($day, $status, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => false, 'restore' => false]);
})->with([
    'done' => [PlannedSessionStatus::Done, false],
    'partial' => [PlannedSessionStatus::Partial, false],
    'overreached' => [PlannedSessionStatus::Overreached, false],
    'skip' => [PlannedSessionStatus::Skip, true],
    'skipped, not yet scored' => [PlannedSessionStatus::Planned, true],
]);

it('never moves a day from last week', function (): void {
    $rows = editRulesWeek(['2026-08-09' => SessionType::Easy]);

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-09'), PlannedSessionStatus::Missed, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => false, 'restore' => false]);
});

it('offers nothing on a rest day', function (): void {
    $rows = editRulesWeek();

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-13'), PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => false, 'restore' => false]);
});

it('offers no move when no target remains', function (): void {
    $rows = editRulesWeek(['2026-08-13' => SessionType::Easy, '2026-08-14' => SessionType::Race, '2026-08-15' => SessionType::Easy]);

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-14'), PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => true, 'restore' => false]);
});

it('targets rest days from today through Sunday, and past rest days only where a run landed', function (): void {
    $rows = editRulesWeek(['2026-08-10' => SessionType::Rest, '2026-08-11' => SessionType::Rest, '2026-08-12' => SessionType::Rest]);
    $source = editRulesDay($rows, '2026-08-14');

    expect(SessionEditRules::moveTargets($source, $rows, ['2026-08-10'], Carbon::today()))
        ->toBe(['2026-08-10', '2026-08-12', '2026-08-13', '2026-08-15', '2026-08-16']);
});

it('moves a past session only onto rest days of its own week', function (): void {
    $rows = editRulesWeek();
    $source = editRulesDay($rows, '2026-08-11');

    expect(SessionEditRules::moveTargets($source, $rows, ['2026-08-09'], Carbon::today()))
        ->toBe(['2026-08-13', '2026-08-15']);
});

it('offers a day beside another hard day to a hard session, warning which day it sits beside', function (SessionType $neighbour): void {
    $rows = editRulesWeek([
        '2026-08-11' => SessionType::Tempo,
        '2026-08-14' => $neighbour,
        '2026-08-16' => SessionType::Easy,
    ]);

    $rules = SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-11'), PlannedSessionStatus::Missed, $rows, [], Carbon::today());

    expect($rules['move_targets'])->toBe(['2026-08-13', '2026-08-15'])
        ->and($rules['move_warnings'])->toBe([
            '2026-08-13' => ['beside' => '2026-08-14', 'session_type' => $neighbour->value],
            '2026-08-15' => ['beside' => '2026-08-14', 'session_type' => $neighbour->value],
        ]);
})->with([SessionType::Long, SessionType::Interval, SessionType::Tempo, SessionType::Race]);

it('lets a hard session land beside easy days, and beside the day it leaves', function (): void {
    $rows = editRulesWeek([
        '2026-08-12' => SessionType::Tempo,
        '2026-08-16' => SessionType::Easy,
    ]);

    $rules = SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-12'), PlannedSessionStatus::Planned, $rows, [], Carbon::today());

    expect($rules['move_targets'])->toBe(['2026-08-13', '2026-08-14', '2026-08-15', '2026-08-16'])
        ->and($rules['move_warnings'])->toBe([]);
});

it('reads a hard neighbour across the week boundary', function (): void {
    $rows = editRulesWeek([
        '2026-08-09' => SessionType::Long,
        '2026-08-10' => SessionType::Rest,
        '2026-08-12' => SessionType::Interval,
        '2026-08-13' => SessionType::Easy,
        '2026-08-15' => SessionType::Easy,
        '2026-08-16' => SessionType::Rest,
        '2026-08-17' => SessionType::Tempo,
    ]);

    $rules = SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-12'), PlannedSessionStatus::Planned, $rows, ['2026-08-10'], Carbon::today());

    expect($rules['move_targets'])->toBe(['2026-08-10', '2026-08-13', '2026-08-14', '2026-08-15', '2026-08-16'])
        ->and($rules['move_warnings'])->toBe([
            '2026-08-10' => ['beside' => '2026-08-09', 'session_type' => 'long'],
            '2026-08-16' => ['beside' => '2026-08-17', 'session_type' => 'tempo'],
        ]);
});

it('ignores adjacency for an easy session', function (): void {
    $rows = editRulesWeek(['2026-08-14' => SessionType::Tempo]);

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-12'), PlannedSessionStatus::Planned, $rows, [], Carbon::today()))
        ->toMatchArray(['move_targets' => ['2026-08-13', '2026-08-14', '2026-08-15', '2026-08-16'], 'move_warnings' => []]);
});

it('moves a day still ahead within its own week, from today on', function (): void {
    $rows = collect([
        editRulesRow('2026-08-16', SessionType::Long),
        editRulesRow('2026-08-17', SessionType::Rest),
        editRulesRow('2026-08-18', SessionType::Tempo),
        editRulesRow('2026-08-19', SessionType::Rest),
        editRulesRow('2026-08-20', SessionType::Easy),
        editRulesRow('2026-08-21', SessionType::Rest),
        editRulesRow('2026-08-22', SessionType::Long),
        editRulesRow('2026-08-23', SessionType::Rest),
        editRulesRow('2026-08-24', SessionType::Rest),
    ]);

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-18'), PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => true, 'skip' => true, 'restore' => false])
        ->and(SessionEditRules::moveTargets(editRulesDay($rows, '2026-08-18'), $rows, [], Carbon::today()))
        ->toBe(['2026-08-17', '2026-08-19', '2026-08-20', '2026-08-21', '2026-08-22', '2026-08-23']);
});

it('returns a day\'s move targets beside its actions, scanning the rows once', function (): void {
    $rows = new class (editRulesWeek()->all()) extends Collection {
        public int $maps = 0;

        public function mapWithKeys(callable $callback): static
        {
            $this->maps++;

            return parent::mapWithKeys($callback);
        }
    };

    $rules = SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-12'), PlannedSessionStatus::Planned, $rows, [], Carbon::today());

    expect($rules)->toBe([
        'actions' => ['move' => true, 'skip' => true, 'restore' => false],
        'move_targets' => ['2026-08-13', '2026-08-14', '2026-08-15', '2026-08-16'],
        'move_warnings' => [],
    ])
        ->and($rows->maps)->toBe(1);
});

it('returns no move targets, and scans nothing, for a day that cannot move', function (): void {
    $rows = editRulesWeek();

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-13'), PlannedSessionStatus::Planned, $rows, [], Carbon::today()))
        ->toBe([
            'actions' => ['move' => false, 'skip' => false, 'restore' => false],
            'move_targets' => [],
            'move_warnings' => [],
        ]);
});

it('swaps only with an unrun training day from today on that is not a race or a make-up', function (): void {
    $rows = editRulesWeek(['2026-08-13' => SessionType::Race, '2026-08-15' => SessionType::Easy]);
    editRulesDay($rows, '2026-08-14')->made_up_from_id = 7;

    expect(SessionEditRules::moveTargets(editRulesDay($rows, '2026-08-12'), $rows, ['2026-08-15'], Carbon::today()))
        ->toBe(['2026-08-16']);
});

it('never swaps a session a run already landed on, nor a race', function (SessionType $type, array $ranDates): void {
    $rows = editRulesWeek(['2026-08-12' => $type]);

    expect(SessionEditRules::moveTargets(editRulesDay($rows, '2026-08-12'), $rows, array_values(array_filter($ranDates, is_string(...))), Carbon::today()))
        ->toBe(['2026-08-13', '2026-08-15']);
})->with([
    'a run landed today' => [SessionType::Easy, ['2026-08-12']],
    'a race' => [SessionType::Race, []],
]);

it('warns when the session swapped in lands beside a hard day', function (): void {
    $rows = editRulesWeek(['2026-08-13' => SessionType::Tempo]);

    expect(SessionEditRules::rulesFor(editRulesDay($rows, '2026-08-14'), PlannedSessionStatus::Planned, $rows, [], Carbon::today())['move_warnings'])
        ->toBe(['2026-08-16' => ['beside' => '2026-08-13', 'session_type' => 'tempo']]);
});

it('puts a weekend long run on Saturday in one swap, warning only for the rest day beside the tempo', function (): void {
    Carbon::setTestNow('2026-11-13 08:00:00');
    $rows = collect([
        '2026-11-08' => SessionType::Rest,
        '2026-11-09' => SessionType::Easy,
        '2026-11-10' => SessionType::Rest,
        '2026-11-11' => SessionType::Easy,
        '2026-11-12' => SessionType::Tempo,
        '2026-11-13' => SessionType::Rest,
        '2026-11-14' => SessionType::Easy,
        '2026-11-15' => SessionType::Long,
        '2026-11-16' => SessionType::Easy,
    ])->map(fn (SessionType $type, string $date): PlannedSession => editRulesRow($date, $type))->values();

    $rules = SessionEditRules::rulesFor(editRulesDay($rows, '2026-11-15'), PlannedSessionStatus::Planned, $rows, ['2026-11-12'], Carbon::today());

    expect($rules['move_targets'])->toBe(['2026-11-13', '2026-11-14'])
        ->and($rules['move_warnings'])->toBe(['2026-11-13' => ['beside' => '2026-11-12', 'session_type' => 'tempo']]);
});

it('never targets a day a make-up already emptied', function (): void {
    $rows = editRulesWeek();
    editRulesDay($rows, '2026-08-13')->made_up_on = Carbon::parse('2026-08-15');

    expect(SessionEditRules::moveTargets(editRulesDay($rows, '2026-08-11'), $rows, ['2026-08-13'], Carbon::today()))
        ->toBe(['2026-08-15']);
});

it('keeps a made-up session where it was linked', function (): void {
    $rows = editRulesWeek();
    $madeUp = editRulesDay($rows, '2026-08-11');
    $madeUp->made_up_from_id = 7;

    expect(SessionEditRules::rulesFor($madeUp, PlannedSessionStatus::Missed, $rows, [], Carbon::today())['actions']['move'])->toBeFalse();
});

it('gives a make-up linked onto today no skip or restore', function (bool $skipped): void {
    $rows = editRulesWeek();
    $madeUp = editRulesDay($rows, '2026-08-12');
    $madeUp->made_up_from_id = 7;
    $madeUp->skipped = $skipped;

    expect(SessionEditRules::rulesFor($madeUp, PlannedSessionStatus::Planned, $rows, [], Carbon::today())['actions'])
        ->toBe(['move' => false, 'skip' => false, 'restore' => false]);
})->with([false, true]);

it('reads a move from a past day, or onto a day a run landed on, as a make-up', function (string $source, string $target, array $ranDates, bool $makeUp): void {
    $rows = editRulesWeek(['2026-08-10' => SessionType::Rest]);

    expect(SessionEditRules::isMakeUp(editRulesDay($rows, $source), editRulesDay($rows, $target), array_values(array_map(static fn (mixed $date): string => is_string($date) ? $date : throw new InvalidArgumentException('Ran date is not a string.'), $ranDates)), Carbon::today()))
        ->toBe($makeUp);
})->with([
    'past source onto a later rest day' => ['2026-08-11', '2026-08-13', [], true],
    'today onto a rest day a run landed on' => ['2026-08-12', '2026-08-10', ['2026-08-10'], true],
    'today onto a rest day still ahead' => ['2026-08-12', '2026-08-13', [], false],
    'ahead onto a rest day still ahead' => ['2026-08-14', '2026-08-15', [], false],
]);

it("names yesterday's missed session while it still has a day to move to", function (): void {
    $rows = editRulesWeek();

    expect(SessionEditRules::movableYesterday($rows, ['2026-08-11' => PlannedSessionStatus::Missed], [], Carbon::today()))
        ->toBe('2026-08-11');
});

it('names no missed session to move', function (array $types, PlannedSessionStatus $status, string $today): void {
    /** @var array<string, SessionType> $types */
    expect(SessionEditRules::movableYesterday(editRulesWeek($types), ['2026-08-11' => $status, '2026-08-09' => $status], [], Carbon::parse($today)))
        ->toBeNull();
})->with([
    'yesterday was run' => [[], PlannedSessionStatus::Done, EDIT_RULES_TODAY],
    'yesterday was short' => [[], PlannedSessionStatus::Partial, EDIT_RULES_TODAY],
    'missed two days ago' => [[], PlannedSessionStatus::Missed, '2026-08-13'],
    'last week, seen on Monday' => [['2026-08-09' => SessionType::Easy], PlannedSessionStatus::Missed, '2026-08-10'],
    'no rest day left' => [['2026-08-13' => SessionType::Easy, '2026-08-15' => SessionType::Easy], PlannedSessionStatus::Missed, EDIT_RULES_TODAY],
]);
