<?php

declare(strict_types=1);

use App\Enums\PrescriptionReason;
use App\Models\PlannedSession;

it('has a line in the app\'s voice for every reason the engine can give, never the stored wording', function (PrescriptionReason $reason): void {
    $line = $reason->line();

    expect($line)->toEndWith('.')
        ->and($line)->toBe(lcfirst($line))
        ->and($line)->not->toContain($reason->value)
        ->and($reason->explainsWork())->toBeBool();
})->with(PrescriptionReason::cases());

it('takes no reason the engine makes up as text', function (): void {
    expect(fn () => new PlannedSession()->setAttribute('prescription_reason', 'easy because of a new rule'))->toThrow(TypeError::class);
});

it('reads a reason an older plan stored as none', function (): void {
    expect(new PlannedSession()->setRawAttributes(['prescription_reason' => 'easy volume'])->prescription_reason)->toBeNull()
        ->and(new PlannedSession()->setRawAttributes(['prescription_reason' => PrescriptionReason::DayDistance->value])->prescription_reason)->toBe(PrescriptionReason::DayDistance);
});

it('gives the hard-minute budget\'s own numbers for a day it changed', function (?PrescriptionReason $reason, string $line): void {
    expect(PrescriptionReason::budgetLine($reason, ['cap_minutes' => 60, 'left_minutes' => 12, 'needed_minutes' => 20]))->toBe($line);
})->with([
    'trimmed' => [PrescriptionReason::EasyTimeReserve, "48 of this week's 60 hard min are spent or booked, which leaves 12 for this one."],
    'turned easy' => [PrescriptionReason::BudgetSpent, "48 of this week's 60 hard min are spent or booked, so this one stays easy."],
    'fast finish dropped' => [PrescriptionReason::NoFastFinishBudget, "48 of this week's 60 hard min are spent or booked. the 20-min fast finish doesn't fit."],
]);
