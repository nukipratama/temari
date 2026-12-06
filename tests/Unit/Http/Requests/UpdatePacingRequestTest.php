<?php

declare(strict_types=1);

use App\Http\Requests\UpdatePacingRequest;
use Illuminate\Support\Facades\Validator;

it('takes a slider position within the 3% cap', function (array $payload, bool $passes): void {
    expect(Validator::make($payload, new UpdatePacingRequest()->rules())->passes())->toBe($passes);
})->with([
    'slowest start' => [['position' => -6], true],
    'even' => [['position' => 0], true],
    'fastest start' => [['position' => 6], true],
    'past the cap' => [['position' => 7], false],
    'before the cap' => [['position' => -7], false],
    'half a step' => [['position' => 1.5], false],
    'missing' => [[], false],
]);

it('says the spread is capped', function (): void {
    expect(new UpdatePacingRequest()->messages())->toBe(['position.between' => 'Pacing can spread the target at most 3% either way.']);
});
