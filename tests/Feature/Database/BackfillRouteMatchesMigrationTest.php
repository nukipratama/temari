<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\Geo\PolylineEncoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('pairs the runs each athlete already has on one route', function (): void {
    $user = User::factory()->create();
    [$first, $second] = array_map(static function (string $date) use ($user): Activity {
        $activity = Activity::factory()->for($user)->analyzed()->create();
        ActivityDetail::factory()->for($activity)->create([
            'start_date_local' => $date.' 06:00:00',
            'distance' => 2_200,
            'summary_polyline' => new PolylineEncoder()->encode([[-6.0, 106.0], [-6.0, 106.01], [-6.0, 106.0]]),
        ]);

        return $activity;
    }, ['2026-03-01', '2026-04-01']);

    (require base_path('database/migrations/2026_12_22_100100_backfill_route_matches.php'))->up();

    $matches = DB::table('route_matches')->get();
    expect($matches)->toHaveCount(1)
        ->and($matches->value('activity_id'))->toBe($second->id)
        ->and($matches->value('earlier_activity_id'))->toBe($first->id);
});
