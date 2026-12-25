<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlanRegenerationReason;
use App\Actions\AI\RenarrateAfterMakeUp;
use App\Enums\PlanOverrideKind;
use App\Http\Requests\UpdatePlannedSessionRequest;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\AI\AnalysisService;
use App\Services\Run\Plan\MakeUpService;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\PlanRegenerateCooldown;
use App\Services\Run\Plan\PlanRegenerationService;
use App\Services\Run\Plan\PlanPageAssembler;
use App\Services\Run\Plan\SessionEditRules;
use App\Services\Run\Plan\SessionMatcher;
use App\Support\TrainingDisclaimer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Serves the Plan tab. Every prop comes from {@see PlanPageAssembler}; this
 * controller only decides which of them Inertia defers.
 */
class PlanController extends Controller
{
    public function index(Request $request, PlanPageAssembler $plan): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = Carbon::today();

        // Two requests serve this page: the initial render, then Inertia's
        // partial for the deferred race props — and the whole action runs again on
        // the second one. Every prop is a closure so the partial resolves only
        // what it asked for.
        return Inertia::render('Plan', [
            'race' => fn (): ?array => $plan->race($user),
            'raceCard' => fn (): ?array => $plan->raceCard($user, $today),
            'raceSupportedTimeSec' => Inertia::defer(fn (): ?int => $plan->raceSupportedTimeSec($user, $today), 'race'),
            'raceOutcomeCandidate' => Inertia::defer(fn (): ?array => $plan->raceOutcomeCandidate($user, $today), 'race'),
            'sessionsPerWeek' => fn (): int => $plan->sessionsPerWeek($user, $today),
            'weeks' => fn (): array => $plan->weeks($user, $today),
            'pastWeek' => Inertia::optional(fn (): ?array => $plan->pastWeek($user, $today, $request->string('week')->toString())),
            'season' => fn (): ?array => $plan->season($user, $today),
            'seasonSummary' => fn (): array => $plan->seasonSummary($user, $today),
            'forecast' => Inertia::defer(fn (): array => $plan->forecast($user, $today), 'forecast'),
            'longestRun' => Inertia::defer(fn (): ?array => $plan->longestRun($user, $today), 'forecast'),
            'seasonAdherencePct' => fn (): ?int => $plan->seasonAdherencePct($user, $today),
            'adaptation' => fn (): ?array => $plan->adaptation($user, $today),
            'nextWeek' => fn (): ?array => $plan->nextWeek($user, $today),
            'weekSize' => fn (): ?array => $plan->weekSize($user, $today),
            'disclaimerLine' => TrainingDisclaimer::SHORT,
            'regenerateCooldownSeconds' => fn (): ?int => $plan->regenerateCooldownSeconds($user),
        ]);
    }

    public function recommendation(Request $request, PlanPageAssembler $plan, string $date): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $plan->recommendationToken($user, Carbon::today(), $date);
        abort_if($token === null, 404);

        return response()->json(['token' => $token]);
    }

    public function regenerate(Request $request, PlanRegenerateCooldown $cooldown, PlanRegenerationService $regeneration): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($cooldown->remaining($user) !== null) {
            return back()->with('info', "Temari's still catching up on the last replan. Give it a little longer.");
        }

        if (! $regeneration->regenerateForRequest($user, PlanRegenerationReason::Manual)) {
            return back()->with('info', 'The plan is updating right now. Temari will replan it as soon as the current update finishes.');
        }

        return back()->with('success', "Temari's replanned the weeks ahead against where you are now.");
    }

    /**
     * Move (date), skip or restore (excuse the day before it passes), or
     * pin/unpin, each only where {@see SessionEditRules} allows it. Any
     * explicit edit fixes the day (pins it) so the next regeneration doesn't
     * silently overwrite it, unless the caller passes `pinned: false` to hand
     * control back to the periodizer.
     *
     * A move is a **swap** with the day it lands on, rest or training, not a
     * re-date: the periodizer materializes all seven days of every week.
     */
    public function update(
        UpdatePlannedSessionRequest $request,
        PlannedSession $plannedSession,
        Periodizer $periodizer,
        SessionMatcher $sessionMatcher,
        MakeUpService $makeUps,
        RenarrateAfterMakeUp $renarrateAfterMakeUp,
        AnalysisService $analysisService,
    ): RedirectResponse {
        $this->authorizeOwner($request, $plannedSession);

        /** @var User $user */
        $user = $request->user();
        /** @var array{date?: string, skipped?: bool|int|string, pinned?: bool|int|string} $attributes */
        $attributes = $request->validated();
        if (! array_key_exists('pinned', $attributes)) {
            $attributes['pinned'] = true;
        }

        $today = Carbon::today();

        try {
            [$session, $occupant, $makeUpTarget] = $periodizer->withRegenerationLock(
                $user,
                fn (): array => DB::transaction(function () use ($user, $plannedSession, $attributes, $today, $sessionMatcher, $makeUps): array {
                    $session = PlannedSession::query()
                        ->where('user_id', $user->id)
                        ->where('date', $plannedSession->date->toDateString())
                        ->lockForUpdate()
                        ->first();

                    if ($session === null || $session->id !== $plannedSession->id) {
                        abort(409, 'This plan changed while you were editing. Reload and try again.');
                    }

                    if (array_key_exists('skipped', $attributes) && ! SessionEditRules::canToggleSkip($session, $session->status, $today)) {
                        throw ValidationException::withMessages(['skipped' => 'only an unrun day from today on can be skipped or restored.']);
                    }

                    $occupant = null;
                    $makeUpTarget = null;
                    if (isset($attributes['date'])) {
                        [$occupant, $madeUp] = $this->moveTarget($user, $session, Carbon::parse($attributes['date']), $today, $sessionMatcher);
                        $this->swapSessions($session, $occupant);
                        $this->carryOverride($user, $session, $occupant, $today);
                        unset($attributes['date']);
                        $makeUpTarget = $madeUp ? $occupant : null;
                    }

                    $session->update($attributes);
                    if ($makeUpTarget !== null) {
                        $makeUps->apply($user, $session, $makeUpTarget, $today);
                    }

                    return [$session, $occupant, $makeUpTarget];
                }, Periodizer::DEADLOCK_ATTEMPTS),
                Periodizer::REQUEST_LOCK_WAIT_SECONDS,
            );
        } catch (LockTimeoutException) {
            return back()->with('info', 'The plan is updating right now. Reload and try your edit again.');
        }

        if ($makeUpTarget !== null) {
            $makeUps->notify($user, $session->date, $makeUpTarget->date);
            $renarrateAfterMakeUp($user, $session->date, $makeUpTarget->date, $today);

            return back();
        }

        $movedOntoOrOffToday = $occupant !== null && ($session->date->isSameDay($today) || $occupant->date->isSameDay($today));
        $restoredToday = $session->date->isSameDay($today) && $session->wasChanged('skipped') && ! $session->skipped;

        if ($movedOntoOrOffToday) {
            $analysisService->rebriefAfterPlanEdit($user, $today->toDateString());
        } elseif ($restoredToday) {
            $analysisService->requestBriefing($user, $today->toDateString(), delaySeconds: AnalysisService::PLAN_EDIT_DELAY_SECONDS);
        }

        return back();
    }

    /**
     * @return array{PlannedSession, bool} the day the session lands on, and whether the move is a make-up
     */
    private function moveTarget(User $user, PlannedSession $session, Carbon $toDate, Carbon $today, SessionMatcher $sessionMatcher): array
    {
        [$from, $to] = SessionEditRules::window($session->date);
        $rows = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->lockForUpdate()
            ->get();
        $ranDates = array_map(strval(...), array_keys($sessionMatcher->activityByDate($user, $from, $to)));
        $target = $rows->first(static fn (PlannedSession $row): bool => $row->date->isSameDay($toDate));

        if ($target === null
            || ! SessionEditRules::canMoveFrom($session, $session->status, $today)
            || ! in_array($target->date->toDateString(), SessionEditRules::moveTargets($session, $rows, $ranDates, $today), true)) {
            throw ValidationException::withMessages(['date' => "this session can't move to that day."]);
        }

        return [$target, SessionEditRules::isMakeUp($session, $target, $ranDates, $today)];
    }

    /**
     * Trades what the two days prescribe while each keeps its own calendar
     * slot, and pins both so the next regeneration honours the choice.
     */
    private function swapSessions(PlannedSession $from, PlannedSession $to): void
    {
        $fromWorkout = $from->only(PlannedSession::WORKOUT_TRANSFER_FIELDS);
        $toWorkout = $to->only(PlannedSession::WORKOUT_TRANSFER_FIELDS);

        $dayReset = ['clamped_km' => null, 'eased_pace_sec_per_km' => null, 'readiness_assessment' => null, 'race_moved_ran_km' => null];

        $to->update([...$fromWorkout, ...$dayReset, 'pinned' => true]);
        $from->update([...$toWorkout, ...$dayReset, 'pinned' => true]);
    }

    /**
     * Moves an open override to the day its session lands on, or clears it for
     * a readiness ease.
     */
    private function carryOverride(User $user, PlannedSession $from, PlannedSession $to, Carbon $today): void
    {
        $week = PlanAdaptation::query()
            ->where('user_id', $user->id)
            ->where('week_start', $from->date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->lockForUpdate()
            ->first();
        $overrideDate = $week?->override_date;
        if ($week === null || $overrideDate === null || $overrideDate->lt($today)) {
            return;
        }

        $landsOn = match (true) {
            $overrideDate->isSameDay($from->date) => $to->date,
            $overrideDate->isSameDay($to->date) => $from->date,
            default => null,
        };
        if ($landsOn === null) {
            return;
        }

        $week->update($week->override_kind === PlanOverrideKind::ReadinessEase
            ? ['override_kind' => null, 'override_date' => null, 'overridden_at' => null]
            : ['override_date' => $landsOn->toDateString()]);
    }

    private function authorizeOwner(Request $request, PlannedSession $plannedSession): void
    {
        /** @var User $user */
        $user = $request->user();
        if ($plannedSession->user_id !== $user->id) {
            abort(404);
        }
    }
}
