<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Run\Ingest\StreamAnalysis;
use App\Support\SharedPropCacheKey;
use Database\Factories\RunnerProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * @property int $id
 * @property int $user_id
 * @property string $source
 * @property int $max_hr
 * @property int $resting_hr
 * @property array<string, array{lo:int, hi:int}> $hr_zones
 * @property int $optimal_cadence_spm
 * @property Carbon|null $hr_zones_changed_at
 * @property Carbon|null $strava_zones_synced_at
 * @property-read User $user
 */
#[Fillable([
    'user_id',
    'source',
    'max_hr',
    'resting_hr',
    'hr_zones',
    'optimal_cadence_spm',
    'hr_zones_changed_at',
    'strava_zones_synced_at',
])]
class RunnerProfile extends Model
{
    /** @use HasFactory<RunnerProfileFactory> */
    use HasFactory;

    #[Override]
    protected static function booted(): void
    {
        static::saving(function (RunnerProfile $profile): void {
            if ($profile->isDirty(['max_hr', 'resting_hr', 'hr_zones'])) {
                $profile->hr_zones_changed_at = Carbon::now();
            }
        });

        // Keep the shared `hrZonesChangedAt` Inertia prop in step with the
        // stored marker.
        static::saved(function (RunnerProfile $profile): void {
            DB::afterCommit(fn () => SharedPropCacheKey::HrZonesChangedAt->forget($profile->user_id));
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Sources that state where the bands came from. The observed-max-HR
     * reconciler in {@see \App\Services\Run\Ingest\ActivityPipeline} re-derives
     * zones from a percentage model and must leave these alone: a Strava sync or
     * a hand edit is the athlete telling us their bands, and Strava's own zones
     * routinely look nothing like the formula's.
     *
     * @var list<string>
     */
    private const array EXPLICIT_ZONE_SOURCES = ['strava', 'manual'];

    public function hasExplicitZones(): bool
    {
        return in_array($this->source, self::EXPLICIT_ZONE_SOURCES, strict: true);
    }

    /** @var list<string> */
    private const array EASY_CAP_ZONE_SOURCES = ['strava', 'manual', 'observed'];

    /**
     * The heart rate easy and long runs are capped at, the top of zone 2, or
     * null when the zones are still the config default and pace stays the target.
     */
    public function easyHrCapBpm(): ?int
    {
        $cap = $this->hr_zones[StreamAnalysis::EASY_CAP_ZONE]['lo'] ?? null;

        return in_array($this->source, self::EASY_CAP_ZONE_SOURCES, strict: true) && is_int($cap) ? $cap : null;
    }

    /**
     * The one write path for Strava-synced zones. It re-reads the user and profile
     * under row locks, so a manual save or account deletion that landed during
     * the Strava fetch wins.
     *
     * @param  array<string, array{lo:int, hi:int}>  $zones
     * @return bool Whether the stored zones changed.
     */
    public static function applyStravaZones(int $userId, array $zones, bool $force = false): bool
    {
        return DB::transaction(function () use ($userId, $zones, $force): bool {
            if (! User::query()->whereKey($userId)->lockForUpdate()->exists()) {
                return false;
            }

            $profile = static::query()->where('user_id', $userId)->lockForUpdate()->first();

            if (! $force && $profile?->source === 'manual') {
                return false;
            }

            // MySQL's JSON column reorders object keys, so compare key/value pairs, not order.
            $changed = $zones != ($profile->hr_zones ?? config('runner.hr_zones'));

            if (! $force && ! $changed) {
                return false;
            }

            static::query()->updateOrCreate(
                ['user_id' => $userId],
                [
                    'hr_zones' => $zones,
                    'source' => 'strava',
                    'strava_zones_synced_at' => Carbon::now(),
                ],
            );

            return $changed;
        });
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'max_hr' => 'integer',
            'resting_hr' => 'integer',
            'hr_zones' => 'array',
            'optimal_cadence_spm' => 'integer',
            'hr_zones_changed_at' => 'datetime',
            'strava_zones_synced_at' => 'datetime',
        ];
    }
}
