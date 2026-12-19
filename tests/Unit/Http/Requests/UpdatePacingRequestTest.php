<?php

declare(strict_types=1);

use App\Http\Requests\UpdatePacingRequest;
use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

it('authorizes only the athlete who owns the race or the trial day', function (string $kind): void {
    $owner = User::factory()->create();
    $uri = $kind === 'race'
        ? '/race/'.RaceGoal::factory()->for($owner)->create()->id.'/pacing'
        : '/plan/sessions/'.PlannedSession::factory()->for($owner)->create()->id.'/pacing';
    $request = UpdatePacingRequest::create($uri, 'PATCH');
    $request->setRouteResolver(fn () => Route::getRoutes()->match($request));

    $request->setUserResolver(fn () => $owner);
    $ownerAllowed = $request->authorize();
    $request->setUserResolver(fn () => User::factory()->create());
    $strangerAllowed = $request->authorize();
    $request->setUserResolver(fn () => null);

    expect($ownerAllowed)->toBeTrue()
        ->and($strangerAllowed)->toBeFalse()
        ->and($request->authorize())->toBeFalse();
})->with(['race', 'trial']);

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
