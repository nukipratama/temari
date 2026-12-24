<?php

declare(strict_types=1);

use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(DatabaseTruncation::class);

beforeEach(fn () => Carbon::setTestNow('2026-09-22 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('writes the whole plan when another athlete\'s regeneration deadlocks with it', function (): void {
    $user = User::factory()->create();
    $deadlocks = 0;
    DB::connection()->beforeExecuting(static function (string $query) use (&$deadlocks): void {
        if (str_starts_with($query, 'insert into `planned_sessions`') && $deadlocks < 2) {
            $deadlocks++;
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    try {
        app(Periodizer::class)->regenerate($user);

        expect($deadlocks)->toBe(2)
            ->and(PlannedSession::query()->where('user_id', $user->id)->exists())->toBeTrue();
    } finally {
        DB::purge();
        DB::table('users')->where('id', $user->id)->delete();
    }
});
