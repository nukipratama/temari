<?php

declare(strict_types=1);

use App\Models\RunnerProfile;
use App\Support\SharedPropCacheKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('belongs to a user', function (): void {
    $user = User::factory()->create();
    $profile = RunnerProfile::factory()->for($user)->create();

    expect($profile->user)->toBeInstanceOf(User::class)
        ->and($profile->user->is($user))->toBeTrue();
});

it('casts hr_zones to an array', function (): void {
    $profile = RunnerProfile::factory()->make(['user_id' => 1]);

    expect($profile->hr_zones)->toBeArray()
        ->and($profile->hr_zones['Z1'])->toBe(['lo' => 116, 'hi' => 138]);
});

it('bumps hr_zones_changed_at when max_hr changes', function (): void {
    $profile = RunnerProfile::factory()->create(['hr_zones_changed_at' => null]);

    expect($profile->hr_zones_changed_at)->not->toBeNull();

    $profile->update(['hr_zones_changed_at' => null, 'max_hr' => 185]);

    expect($profile->refresh()->hr_zones_changed_at)->toBeInstanceOf(Carbon::class);
});

it('bumps hr_zones_changed_at when hr_zones changes', function (): void {
    $profile = RunnerProfile::factory()->create();
    $profile->forceFill(['hr_zones_changed_at' => null])->saveQuietly();

    $profile->update(['hr_zones' => [
        'Z1' => ['lo' => 110, 'hi' => 130],
        'Z2' => ['lo' => 130, 'hi' => 150],
        'Z3' => ['lo' => 150, 'hi' => 165],
        'Z4' => ['lo' => 165, 'hi' => 175],
        'Z5' => ['lo' => 175, 'hi' => 999],
    ]]);

    expect($profile->refresh()->hr_zones_changed_at)->toBeInstanceOf(Carbon::class);
});

it('leaves hr_zones_changed_at untouched when only optimal_cadence_spm changes', function (): void {
    $profile = RunnerProfile::factory()->create();
    $profile->forceFill(['hr_zones_changed_at' => null])->saveQuietly();

    expect(nonNull($profile->fresh())->hr_zones_changed_at)->toBeNull();

    $profile->update(['optimal_cadence_spm' => 175]);

    expect($profile->refresh()->hr_zones_changed_at)->toBeNull()
        ->and($profile->refresh()->optimal_cadence_spm)->toBe(175);
});

it('forgets the shared hr-zones-changed-at cache prop on every save', function (): void {
    $profile = RunnerProfile::factory()->create();
    $cacheKey = SharedPropCacheKey::HrZonesChangedAt->key($profile->user_id);
    Cache::put($cacheKey, 'stale-value');

    $profile->update(['optimal_cadence_spm' => 175]);

    expect(Cache::has($cacheKey))->toBeFalse();
});

it('forgets a shared hr-zones-changed-at cache prop stored before the save commits', function (): void {
    $profile = RunnerProfile::factory()->create();
    $cacheKey = SharedPropCacheKey::HrZonesChangedAt->key($profile->user_id);

    DB::transaction(function () use ($profile, $cacheKey): void {
        $profile->update(['max_hr' => 185]);
        Cache::put($cacheKey, 'read before the commit');
    });

    expect(Cache::has($cacheKey))->toBeFalse();
});

it('treats a synced or hand-set source as the athlete stating their own zones', function (
    string $source,
    bool $explicit,
): void {
    $profile = RunnerProfile::factory()->make(['source' => $source]);

    expect($profile->hasExplicitZones())->toBe($explicit);
})->with([
    'strava is explicit' => ['strava', true],
    'manual is explicit' => ['manual', true],
    'observed is the reconciler talking to itself' => ['observed', false],
    'default is nobody talking' => ['default', false],
]);

/** @return array<string, array{lo: int, hi: int}> */
function stravaSyncedZones(): array
{
    return [
        'Z1' => ['lo' => 100, 'hi' => 125],
        'Z2' => ['lo' => 125, 'hi' => 145],
        'Z3' => ['lo' => 145, 'hi' => 165],
        'Z4' => ['lo' => 165, 'hi' => 180],
        'Z5' => ['lo' => 180, 'hi' => 999],
    ];
}

it('writes changed Strava zones as a strava-sourced profile', function (): void {
    $user = User::factory()->create();

    expect(RunnerProfile::applyStravaZones($user->id, stravaSyncedZones()))->toBeTrue();

    $profile = RunnerProfile::query()->where('user_id', $user->id)->sole();
    expect($profile->source)->toBe('strava')
        ->and($profile->hr_zones)->toEqual(stravaSyncedZones())
        ->and($profile->strava_zones_synced_at)->not->toBeNull();
});

it('keeps a manual profile unless the sync is forced', function (bool $force, string $source): void {
    $user = User::factory()->create();
    RunnerProfile::factory()->for($user)->create(['source' => 'manual']);

    expect(RunnerProfile::applyStravaZones($user->id, stravaSyncedZones(), $force))->toBe($force)
        ->and(RunnerProfile::query()->where('user_id', $user->id)->value('source'))->toBe($source);
})->with([
    'scheduled' => [false, 'manual'],
    'forced' => [true, 'strava'],
]);

it('reports no change when the zones already match', function (): void {
    $user = User::factory()->create();
    RunnerProfile::factory()->for($user)->create(['source' => 'strava', 'hr_zones' => stravaSyncedZones()]);
    $other = User::factory()->create();

    expect(RunnerProfile::applyStravaZones($user->id, stravaSyncedZones()))->toBeFalse()
        ->and(RunnerProfile::applyStravaZones($other->id, $other->hrProfile()['hr_zones']))->toBeFalse()
        ->and(RunnerProfile::query()->where('user_id', $other->id)->exists())->toBeFalse();
});

it('does not create a profile for a deleted user', function (): void {
    expect(RunnerProfile::applyStravaZones(999_999, stravaSyncedZones()))->toBeFalse()
        ->and(RunnerProfile::query()->where('user_id', 999_999)->exists())->toBeFalse();
});

it('flips a manual profile to strava on a forced sync with identical zones, reporting no change', function (): void {
    $user = User::factory()->create();
    RunnerProfile::factory()->for($user)->create(['source' => 'manual', 'hr_zones' => stravaSyncedZones()]);

    expect(RunnerProfile::applyStravaZones($user->id, stravaSyncedZones(), force: true))->toBeFalse();

    $profile = RunnerProfile::query()->where('user_id', $user->id)->sole();
    expect($profile->source)->toBe('strava')
        ->and($profile->strava_zones_synced_at)->not->toBeNull();
});

it('caps easy running at the top of zone 2 only for zones the athlete synced, set or reached', function (string $source, ?int $expected): void {
    $profile = RunnerProfile::factory()->make(['user_id' => 1, 'source' => $source]);

    expect($profile->easyHrCapBpm())->toBe($expected);
})->with([
    'strava' => ['strava', 154],
    'manual' => ['manual', 154],
    'observed' => ['observed', 154],
    'default' => ['default', null],
]);
