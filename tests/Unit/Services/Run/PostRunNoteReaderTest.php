<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\StoryLine;
use App\Services\Run\PostRunNoteReader;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns the persisted post-run mood per activity, omitting a run without one', function (): void {
    $blazing = Activity::factory()->create();
    StoryLine::factory()->for($blazing)->create(['kind' => StoryLine::KIND_POST_RUN, 'mood' => 'blazing']);
    $gassed = Activity::factory()->create();
    StoryLine::factory()->for($gassed)->create(['kind' => StoryLine::KIND_POST_RUN, 'mood' => 'gassed']);
    $noStoryLine = Activity::factory()->create();
    StoryLine::factory()->dailyGreeting()->create(['user_id' => $noStoryLine->user_id, 'mood' => 'blazing']);

    $moods = new PostRunNoteReader()->moodsFor([$blazing->id, $gassed->id, $noStoryLine->id]);

    expect($moods)->toBe([
        $blazing->id => 'blazing',
        $gassed->id => 'gassed',
    ]);
});

it('returns an empty array for an empty batch', function (): void {
    expect(new PostRunNoteReader()->moodsFor([]))->toBe([]);
});
