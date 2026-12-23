<?php

declare(strict_types=1);

namespace App\Jobs\AI;

use App\Models\AI\Analysis;
use App\Services\AI\BriefingFingerprint;
use App\Services\AI\Narrators\BriefingMascotVoiceNarrator;
use App\Models\User;

/**
 * Row job for the dashboard's daily Temari voice: the
 * single billed call that carries both the day's reading and the session it
 * implies.
 */
class AnalyzeBriefingMascotVoiceJob extends AnalyzeRowJob
{
    private ?string $planFingerprint = null;

    protected function generateContent(Analysis $row): string
    {
        $user = User::query()->findOrFail($row->subject_id);
        $asOf = $this->discriminatorDate($row);
        $this->planFingerprint = app(BriefingFingerprint::class)->forUser($user, $asOf);

        return app(BriefingMascotVoiceNarrator::class)->generate($user, $asOf);
    }

    /** Read before the narrator's call, so a plan change while it runs still counts as one. */
    protected function fingerprintFor(Analysis $row): ?string
    {
        return $this->planFingerprint;
    }
}
