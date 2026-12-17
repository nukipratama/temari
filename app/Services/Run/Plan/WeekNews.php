<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\PlannedSessionStatus;
use App\Models\PlannedSession;
use App\Models\User;
use Illuminate\Support\Carbon;

/** What the plan tells the athlete about the open week: a step in its volume, a time trial still ahead, or both. */
final readonly class WeekNews
{
    public function __construct(private WeekSizeExplainer $weekSize)
    {
    }

    /** @return array{title: string, body: string, volume_step: bool}|null null in a week with neither */
    public function for(User $user, Carbon $today): ?array
    {
        $step = $this->weekSize->stepFor($user, $today);
        $trial = $this->trialAhead($user, $today);

        return match (true) {
            $step !== null => [
                'title' => ucfirst(rtrim($step['line'], '.')),
                'body' => $step['why'].($trial === null ? '' : " {$trial['title']}{$trial['in_place_of']}."),
                'volume_step' => true,
            ],
            $trial !== null => ['title' => $trial['title'], 'body' => $trial['why'], 'volume_step' => false],
            default => null,
        };
    }

    /** @return array{title: string, in_place_of: string, why: string}|null */
    private function trialAhead(User $user, Carbon $today): ?array
    {
        $sessions = PlannedSession::query()
            ->where('user_id', $user->id)
            ->whereBetween('date', [$today->toDateString(), $today->copy()->endOfWeek(Carbon::SUNDAY)->toDateString()])
            ->where('status', PlannedSessionStatus::Planned)
            ->where('skipped', false)
            ->orderBy('date')
            ->get();

        foreach ($sessions as $session) {
            $trial = TimeTrial::of($session);
            if ($trial instanceof TimeTrial) {
                $replaces = $session->prescription_reason?->trialReplaces();

                return [
                    'title' => "{$session->date->format('l')} is a {$trial->label()}",
                    'in_place_of' => $replaces === null ? '' : ", in place of {$replaces}",
                    'why' => trim(SessionPurpose::ofTrial($trial->aimTimeSec, $trial->retry).' '.$session->prescription_reason?->line()),
                ];
            }
        }

        return null;
    }
}
