<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\StravaConnection;
use App\Models\User;
use App\Services\Run\Ingest\ActivityPipeline;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(DatabaseTruncation::class);

it('imports a run whose detail row a sync inserts between the import looking for it and creating it', function (): void {
    Bus::fake();
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create(['access_token' => 'tok', 'token_expires_at' => Carbon::now()->addHours(2)]);
    $activity = Activity::factory()->for($user)->stub()->create(['strava_external_id' => 999]);
    Http::fake([
        'strava.com/api/v3/activities/999' => Http::response([
            'name' => 'Full detail', 'start_date_local' => '2026-05-10 06:30:00', 'distance' => 5000, 'elapsed_time' => 1650,
        ]),
        'strava.com/api/v3/activities/999/streams*' => Http::response([], 404),
    ]);
    $inserted = 0;
    DB::listen(static function (QueryExecuted $query) use ($activity, &$inserted): void {
        if ($query->connectionName === 'mysql' && $inserted === 0 && str_starts_with($query->sql, 'select * from `activity_details` where (`activity_id` = ?)')) {
            $inserted++;
            DB::connection('analytics')->table('activity_details')->insert(['activity_id' => $activity->id, 'name' => 'Summary only', 'distance' => 900]);
        }
    });

    try {
        app(ActivityPipeline::class)->ingest($activity);

        $stored = ActivityDetail::query()->where('activity_id', $activity->id)->sole();
        expect($inserted)->toBe(1)
            ->and($stored->name)->toBe('Full detail')
            ->and($stored->distance)->toBe(5000.0)
            ->and($activity->refresh()->analyzed_at)->not->toBeNull();
        Http::assertSentCount(2);
    } finally {
        DB::table('ai_analyses')->delete();
        DB::table('strava_reads')->delete();
        DB::table('users')->where('id', $user->id)->delete();
    }
});
