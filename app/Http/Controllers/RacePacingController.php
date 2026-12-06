<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\RaceOutcome;
use App\Http\Requests\UpdatePacingRequest;
use App\Models\RaceGoal;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Sets a race's pacing strategy, open through race day until its result is recorded.
 */
class RacePacingController extends Controller
{
    public function update(UpdatePacingRequest $request, int $race): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $raceGoal = RaceGoal::query()->where('user_id', $user->id)->findOrFail($race);

        if ($raceGoal->completed_at !== null || ! in_array($raceGoal->outcome, [null, RaceOutcome::Pending], true) || $raceGoal->race_date->lt(Carbon::today())) {
            throw ValidationException::withMessages(['position' => 'This race is over, so its pacing is fixed.']);
        }

        $raceGoal->update(['pacing_position' => $request->integer('position')]);

        return back();
    }
}
