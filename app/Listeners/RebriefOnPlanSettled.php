<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PlanSettled;
use App\Models\User;
use App\Services\AI\AnalysisOrigin;
use App\Services\AI\AnalysisService;
use App\Services\AI\BriefingFingerprint;
use App\Services\AI\NarrationOrigin;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\DebounceFor;
use Illuminate\Support\Carbon;

/** Narrates today's briefing again when the session or km it was written against has moved. */
#[DebounceFor(60)]
final readonly class RebriefOnPlanSettled implements ShouldQueue
{
    public function __construct(
        private AnalysisService $analysis,
        private BriefingFingerprint $fingerprint,
    ) {
    }

    public function debounceId(PlanSettled $event): string
    {
        return (string) $event->userId;
    }

    public function handle(PlanSettled $event): void
    {
        app(NarrationOrigin::class)->set(AnalysisOrigin::Ingest);

        $today = Carbon::today();
        $user = User::query()->notDemo()->find($event->userId);
        if ($user !== null && $this->fingerprint->changed($user, $today)) {
            $this->analysis->rebriefAfterPlanEdit($user, $today->toDateString());
        }
    }
}
