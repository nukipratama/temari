<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlannedSessionStatus;
use App\Http\Requests\UpdatePacingRequest;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\TimeTrial;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Sets a time trial's pacing strategy while its day is still ahead or today
 * and unrun, under the plan's regeneration lock so a rewrite cannot drop it.
 */
class TrialPacingController extends Controller
{
    public function update(UpdatePacingRequest $request, int $plannedSession, Periodizer $periodizer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        PlannedSession::query()->where('user_id', $user->id)->findOrFail($plannedSession);

        try {
            $periodizer->withRegenerationLock($user, function () use ($user, $plannedSession, $request): void {
                $session = PlannedSession::query()->where('user_id', $user->id)->find($plannedSession);
                if ($session === null || !TimeTrial::of($session) instanceof TimeTrial
                    || $session->status !== PlannedSessionStatus::Planned || $session->date->lt(Carbon::today())) {
                    throw ValidationException::withMessages(['position' => 'Only a time trial still to run takes a pacing strategy.']);
                }

                $session->update(['pacing_position' => $request->integer('position')]);
            }, Periodizer::REQUEST_LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return back()->with('info', 'The plan is updating right now. Reload and try your edit again.');
        }

        return back();
    }
}
