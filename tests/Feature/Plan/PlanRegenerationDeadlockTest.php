<?php

declare(strict_types=1);

use App\Enums\PlanOverrideKind;
use App\Enums\SessionType;
use App\Models\PlanAdaptation;
use App\Models\PlannedSession;
use App\Models\User;
use App\Services\Run\Plan\Periodizer;
use App\Services\Run\Plan\QualityOverrideService;
use App\Services\Run\Plan\RestClampRecorder;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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

it('still clears today\'s ease when the override\'s first commit deadlocks', function (): void {
    $user = User::factory()->create();
    seedDemandingRunYesterday($user);
    $session = PlannedSession::factory()->for($user)->create(['date' => '2026-09-22', 'session_type' => SessionType::Interval]);
    $week = PlanAdaptation::factory()->for($user)->create(['week_start' => '2026-09-21']);
    app(RestClampRecorder::class)->record($user, Carbon::today());
    expect($session->refresh()->clamped_km)->not->toBeNull();
    $deadlocks = 0;
    Event::listen(TransactionCommitting::class, static function () use ($session, &$deadlocks): void {
        if ($deadlocks === 0 && PlannedSession::query()->whereKey($session->id)->value('clamped_km') === null) {
            $deadlocks++;
            DB::connection()->getPdo()->rollBack();
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    try {
        app(QualityOverrideService::class)->take($user, $session, Carbon::today());

        expect($deadlocks)->toBe(1)
            ->and($week->refresh()->override_kind)->toBe(PlanOverrideKind::ReadinessEase)
            ->and($session->refresh()->clamped_km)->toBeNull();
    } finally {
        DB::purge();
        DB::table('users')->where('id', $user->id)->delete();
    }
});
