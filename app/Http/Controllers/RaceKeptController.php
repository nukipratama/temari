<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RaceGoal;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Records that the athlete keeps their target or race date after the app offered another. Changes no plan.
 */
class RaceKeptController extends Controller
{
    public function store(Request $request, int $race): RedirectResponse
    {
        /** @var array{kept: 'target'|'date'} $validated */
        $validated = $request->validate(['kept' => ['required', 'in:target,date']]);
        /** @var User $user */
        $user = $request->user();

        RaceGoal::query()->where('user_id', $user->id)->active()->findOrFail($race)
            ->update([$validated['kept'].'_kept_at' => Carbon::now()]);

        return back();
    }
}
