<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function insertClampVoiceMigrationRow(int $userId, string $type, string $status, string $day): int
{
    return DB::table('ai_analyses')->insertGetId([
        'subject_type' => 'plan_clamp_voice_user_day',
        'subject_id' => $userId,
        'analysis_type' => $type,
        'discriminator' => $day,
        'status' => $status,
        'content' => $status === 'done' ? 'a stored clamp line.' : null,
    ]);
}

it('deletes unfinished clamp lines with their versions, deliveries and flags, and keeps everything else', function (): void {
    $user = User::factory()->create();
    $unfinished = [];
    foreach (['pending', 'queued', 'processing', 'failed'] as $index => $status) {
        $unfinished[] = insertClampVoiceMigrationRow($user->id, 'plan_clamp_voice', $status, '2026-12-0'.($index + 1));
    }
    $doneClamp = insertClampVoiceMigrationRow($user->id, 'plan_clamp_voice', 'done', '2026-12-05');
    $pendingBriefing = insertClampVoiceMigrationRow($user->id, 'briefing_mascot_voice', 'pending', '2026-12-06');

    foreach ([$unfinished[3], $doneClamp, $pendingBriefing] as $analysisId) {
        DB::table('analysis_versions')->insert(['analysis_id' => $analysisId, 'content' => 'an older line.']);
        DB::table('notification_deliveries')->insert(['analysis_id' => $analysisId, 'channel' => 'telegram', 'created_at' => now()]);
    }
    DB::table('feedback')->insert([
        ['user_id' => $user->id, 'subject_type' => 'narration', 'subject_id' => $unfinished[0], 'reason' => 'facts_wrong'],
        ['user_id' => $user->id, 'subject_type' => 'narration', 'subject_id' => $doneClamp, 'reason' => 'facts_wrong'],
        ['user_id' => $user->id, 'subject_type' => 'plan_day', 'subject_id' => $unfinished[0], 'reason' => 'facts_wrong'],
    ]);
    DB::connection('analytics')->table('ai_token_usages')->insert([
        'user_id' => $user->id,
        'analysis_id' => $unfinished[3],
        'kind' => 'plan_clamp_voice',
        'prompt_tokens' => 10,
        'completion_tokens' => 5,
        'total_tokens' => 15,
    ]);

    $migration = require base_path('database/migrations/2026_12_07_000000_delete_unfinished_plan_clamp_voice_analyses.php');
    $migration->up();
    $migration->up();

    expect(DB::table('ai_analyses')->orderBy('id')->pluck('id')->all())->toBe([$doneClamp, $pendingBriefing])
        ->and(DB::table('analysis_versions')->orderBy('analysis_id')->pluck('analysis_id')->all())->toBe([$doneClamp, $pendingBriefing])
        ->and(DB::table('notification_deliveries')->orderBy('analysis_id')->pluck('analysis_id')->all())->toBe([$doneClamp, $pendingBriefing])
        ->and(DB::table('feedback')->orderBy('id')->get(['subject_type', 'subject_id'])->map(fn (object $row): array => [$row->subject_type, $row->subject_id])->all())
        ->toBe([['narration', $doneClamp], ['plan_day', $unfinished[0]]])
        ->and(DB::connection('analytics')->table('ai_token_usages')->pluck('analysis_id')->all())->toBe([$unfinished[3]]);
});

it('deletes every unfinished clamp line when there are more than one chunk of them', function (): void {
    $user = User::factory()->create();
    DB::table('ai_analyses')->insert(array_map(fn (int $day): array => [
        'subject_type' => 'plan_clamp_voice_user_day',
        'subject_id' => $user->id,
        'analysis_type' => 'plan_clamp_voice',
        'discriminator' => 'day-'.$day,
        'status' => 'pending',
    ], range(1, 501)));

    $migration = require base_path('database/migrations/2026_12_07_000000_delete_unfinished_plan_clamp_voice_analyses.php');
    $migration->up();

    expect(DB::table('ai_analyses')->count())->toBe(0);
});
