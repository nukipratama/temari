<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\RunCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('deletes every card flavor with its versions and narration flags, and keeps everything else', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->create();
    $card = RunCard::factory()->create(['activity_id' => $activity->id]);
    $flavor = DB::table('ai_analyses')->insertGetId([
        'subject_type' => RunCard::class,
        'subject_id' => $card->id,
        'analysis_type' => 'card_flavor',
        'status' => 'done',
        'content' => 'a stored flavor line.',
    ]);
    $speech = DB::table('ai_analyses')->insertGetId([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => 'post_run_speech',
        'status' => 'done',
        'content' => 'a stored speech.',
    ]);
    DB::table('analysis_versions')->insert(['analysis_id' => $flavor, 'content' => 'an older flavor line.']);
    DB::table('feedback')->insert([
        ['user_id' => $user->id, 'subject_type' => 'narration', 'subject_id' => $flavor, 'reason' => 'facts_wrong'],
        ['user_id' => $user->id, 'subject_type' => 'narration', 'subject_id' => $speech, 'reason' => 'facts_wrong'],
        ['user_id' => $user->id, 'subject_type' => 'plan_day', 'subject_id' => $flavor, 'reason' => 'facts_wrong'],
    ]);

    $migration = require base_path('database/migrations/2026_12_14_000001_delete_card_flavor_analyses.php');
    $migration->up();
    $migration->up();

    expect(DB::table('ai_analyses')->pluck('id')->all())->toBe([$speech])
        ->and(DB::table('analysis_versions')->count())->toBe(0)
        ->and(DB::table('feedback')->orderBy('id')->get(['subject_type', 'subject_id'])->map(fn (object $row): array => [$row->subject_type, $row->subject_id])->all())
        ->toBe([['narration', $speech], ['plan_day', $flavor]]);
});
