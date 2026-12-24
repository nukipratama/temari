<?php

declare(strict_types=1);

namespace App\Services\Run;

use Illuminate\Support\Collection;
use App\Models\StoryLine;
use App\Enums\Mood;

/** The mood Temari gave each run after it, from the post-run {@see StoryLine}. */
class PostRunNoteReader
{
    /**
     * Persisted post-run mood per activity, keyed by activity id.
     *
     * @param  array<int, int>  $activityIds
     * @return array<int, string>
     */
    public function moodsFor(array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }

        /** @var Collection<int, Mood> $moods */
        $moods = StoryLine::query()
            ->where('kind', StoryLine::KIND_POST_RUN)
            ->whereIn('activity_id', $activityIds)
            ->pluck('mood', 'activity_id');

        return $moods->map(fn (Mood $mood): string => $mood->value)->all();
    }
}
