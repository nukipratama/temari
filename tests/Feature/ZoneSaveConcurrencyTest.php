<?php

declare(strict_types=1);

use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\Run\Metrics\HeartRateZones;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(DatabaseTruncation::class);

it('stores every value the athlete submitted while another connection raises the max heart rate', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $zones = HeartRateZones::derive(190, 50);
    RunnerProfile::factory()->for($user)->create(['source' => 'observed', 'max_hr' => 190, 'resting_hr' => 50, 'hr_zones' => $zones]);

    $other = DB::connection('analytics');
    $other->statement('set session innodb_lock_wait_timeout = 1');
    $tries = 0;
    $waited = false;
    DB::listen(static function (QueryExecuted $query) use ($other, $user, &$tries, &$waited): void {
        if ($query->connectionName === 'mysql' && $tries === 0 && str_starts_with($query->sql, 'select * from `runner_profiles`')) {
            $tries++;
            try {
                $other->table('runner_profiles')->where('user_id', $user->id)
                    ->update(['max_hr' => 205, 'hr_zones' => json_encode(HeartRateZones::derive(205, 50))]);
            } catch (QueryException) {
                $waited = true;
            }
        }
    });

    try {
        $this->actingAs($user)
            ->patch(route('settings.zones.update'), ['max_hr' => 190, 'resting_hr' => 50, 'zones' => array_values($zones)])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $stored = RunnerProfile::query()->where('user_id', $user->id)->sole();
        expect($tries)->toBe(1)
            ->and($stored->source)->toBe('manual')
            ->and($stored->max_hr)->toBe(190)
            ->and($stored->hr_zones)->toEqual($zones)
            ->and($waited)->toBeTrue();
    } finally {
        $other->statement('set session innodb_lock_wait_timeout = default');
        DB::table('users')->where('id', $user->id)->delete();
    }
});
