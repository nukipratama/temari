<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\AI\Analysis;
use App\Models\User;
use App\Services\Run\Plan\CurrentWeekKm;
use Illuminate\Support\Carbon;

/**
 * The session and km a day's briefing was written against, as Home shows them
 * beside it, so a plan change can tell whether the stored briefing now quotes
 * an outdated distance.
 */
final readonly class BriefingFingerprint
{
    public function __construct(private CurrentWeekKm $currentWeekKm)
    {
    }

    public function forUser(User $user, Carbon $date): ?string
    {
        $week = $this->currentWeekKm->forUser($user, $date);
        $sessionType = $week['type_by_date'][$date->toDateString()] ?? null;
        $km = $week['km_by_date'][$date->toDateString()] ?? null;

        return $sessionType === null || $km === null ? null : MaterialFingerprint::forBriefing($sessionType, $km);
    }

    /** A briefing narrated before the athlete's history landed is left to {@see \App\Actions\AI\SettleEarlyNarrationAction}. */
    public function changed(User $user, Carbon $date): bool
    {
        $written = Analysis::query()
            ->forSubject(AnalysisType::BRIEFING_SUBJECT_TYPE, $user->id, AnalysisType::BriefingMascotVoice, $date->toDateString())
            ->where('status', AnalysisStatus::Done)
            ->where('served_by', ServedBy::Llm)
            ->whereNull('narrated_early_at')
            ->value('content_fingerprint');

        if ($written === null) {
            return false;
        }

        $shown = $this->forUser($user, $date);

        return $shown !== null && $shown !== $written;
    }
}
