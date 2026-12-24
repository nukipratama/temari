<?php

declare(strict_types=1);

use App\Enums\Mood;
use App\Enums\SessionType;
use App\Actions\Run\Story\RecomputeCardClaimsAction;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\RunCard;
use App\Models\PlannedSession;
use App\Models\StoryLine;
use App\Models\User;
use App\Services\Run\Metrics\PersonalRecords;
use App\Services\Run\Story\Temari;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

function claimedRun(User $user, string $date, int $secPerKm, bool $prSet, Mood $mood): Activity
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $perKm = [];
    for ($k = 1; $k <= 5; $k++) {
        $perKm[] = ['km' => $k, 'pace' => sprintf('%d:%02d', intdiv($secPerKm, 60), $secPerKm % 60), 'elapsed_sec' => $secPerKm, 'distance_m' => 1000];
    }
    ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => Carbon::parse($date),
        'distance' => 5000,
        'stream_summary' => ['per_km' => $perKm],
        'weather_temp_c' => 25,
    ]);
    RunCard::factory()->create(['activity_id' => $activity->id, 'pr_set' => $prSet]);
    StoryLine::factory()->create([
        'user_id' => $user->id,
        'activity_id' => $activity->id,
        'kind' => StoryLine::KIND_POST_RUN,
        'mood' => $mood,
    ]);

    return $activity;
}

it('clears a phantom PR and its frozen mood, and earns the flag for a run that really set one', function (): void {
    $user = User::factory()->create();
    $genuine = claimedRun($user, '2025-11-26 06:00:00', 360, false, Mood::Chill);
    $phantom = claimedRun($user, '2026-09-17 17:39:00', 434, true, Mood::Blazing);

    $result = app(RecomputeCardClaimsAction::class)($user);

    expect($result)->toBe(['cleared' => [$phantom->id], 'earned' => [$genuine->id], 'moods' => 2])
        ->and($phantom->runCard()->value('pr_set'))->toBeFalse()
        ->and($phantom->postRunStoryLine()->value('mood'))->not->toBe(Mood::Blazing)
        ->and($genuine->runCard()->value('pr_set'))->toBeTrue()
        ->and($genuine->postRunStoryLine()->value('mood'))->toBe(Mood::Blazing);
});

it('keeps a PR earned on its day after a later run beats it, and changes nothing on a second pass', function (): void {
    $user = User::factory()->create();
    $earned = claimedRun($user, '2026-01-01 06:00:00', 360, true, Mood::Blazing);
    $better = claimedRun($user, '2026-03-01 06:00:00', 330, true, Mood::Blazing);

    $action = app(RecomputeCardClaimsAction::class);

    expect($action($user))->toBe(['cleared' => [], 'earned' => [], 'moods' => 0])
        ->and($earned->runCard()->value('pr_set'))->toBeTrue()
        ->and($better->runCard()->value('pr_set'))->toBeTrue();
});

it('re-judges claims only while holding the athlete\'s record-walk lock, reporting a wait that runs out', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Exceptions::fake();
    $user = User::factory()->create();
    claimedRun($user, '2025-11-26 06:00:00', 360, true, Mood::Blazing);
    $phantom = claimedRun($user, '2026-09-17 17:39:00', 434, true, Mood::Blazing);
    $held = Cache::lock(PersonalRecords::recordWalkLockKey($user->id), 60);
    $held->get();

    $action = app(RecomputeCardClaimsAction::class);

    expect($action($user))->toBe(['cleared' => [], 'earned' => [], 'moods' => 0])
        ->and($phantom->runCard()->value('pr_set'))->toBeTrue();
    Exceptions::assertReported(LockTimeoutException::class);

    $held->release();

    expect($action($user)['cleared'])->toBe([$phantom->id]);
});

it('gives each run the mood it would get on its own, reading the plan day it landed on', function (): void {
    $user = User::factory()->create();
    $runs = [];
    foreach ([[360, SessionType::Easy], [390, SessionType::Tempo], [400, SessionType::Long], [410, null], [350, SessionType::Interval]] as $i => [$secPerKm, $type]) {
        $date = Carbon::parse('2026-03-01 06:00:00')->addDays($i);
        $runs[] = claimedRun($user, $date->toDateTimeString(), $secPerKm, true, Mood::Chill);
        if ($type !== null) {
            PlannedSession::factory()->for($user)->create(['date' => $date->toDateString(), 'session_type' => $type]);
        }
    }

    app(RecomputeCardClaimsAction::class)($user);
    $moods = array_map(static fn (Activity $run): mixed => $run->postRunStoryLine()->value('mood'), $runs);

    $alone = array_map(static function (Activity $run): Mood {
        $run->refresh();

        return app(Temari::class)->postRunLine($run, nonNull($run->detail))->mood;
    }, $runs);

    expect($moods)->toBe($alone)
        ->and(array_unique($moods, SORT_REGULAR))->not->toHaveCount(1);
});

it('checks a longer history without another query per run', function (): void {
    $queries = static function (User $user): int {
        app(RecomputeCardClaimsAction::class)($user);
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(RecomputeCardClaimsAction::class)($user);

        return count(DB::getQueryLog());
    };
    [$short, $long] = [User::factory()->create(), User::factory()->create()];
    claimedRun($short, '2026-01-01 06:00:00', 360, true, Mood::Blazing);
    foreach (range(1, 9) as $day) {
        claimedRun($long, "2026-01-0{$day} 06:00:00", 360 - $day, true, Mood::Blazing);
    }

    expect($queries($long))->toBe($queries($short));
});
