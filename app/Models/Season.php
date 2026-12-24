<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SeasonPerformance;
use App\Models\AI\Analysis;
use App\Actions\Run\Plan\ResolveSeasonAction;
use Database\Factories\SeasonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * A 12-week (self-scaled) or race-to-race (race-oriented) training arc — the
 * unit the badge board's "this season" counts scope against. Auto-cycled by
 * {@see \App\Services\Run\Plan\SeasonService::ensureCurrent()}, the same
 * "mode switch takes effect at the next call" rule {@see
 * \App\Services\Run\Plan\Periodizer} already follows.
 *
 * `starts_at` is also the arc's own origin: every phase and volume
 * multiplier is counted from the Monday of this date, not from whichever
 * week happens to be current — see
 * `docs/decisions/the-arc-is-anchored-once.md`. `anchor_weekly_volume_km`
 * is the trailing weekly volume as it stood then, frozen so the ramp has
 * something fixed to ramp off, and moved mid-season only by
 * {@see \App\Services\Run\Plan\SeasonService}: down past a sustained
 * collapse, up a return from a break, or up after three steady weeks. Null
 * on a season created before the anchor existed (and on a factory row);
 * {@see \App\Services\Run\Plan\TrainingBaseline} falls back to the live
 * trailing mean there. `anchor_moved_on` is the Monday of the week it last
 * moved or took over from an earlier season, null until either, and
 * `anchor_moved_from_km` the {@see self::levelKm()} it left that week.
 *
 * `volume_floor_km` is a race season's recent actual weekly mean as it stood
 * at creation: the level its block may not prescribe below on average. Null
 * on a self-scaled season. See
 * `docs/decisions/a-race-block-never-prescribes-below-habit.md`.
 *
 * `increases_held` marks a race season opened while the load guard's recent
 * runs were still unscored: its block holds at the floor, with no ramp and no
 * climb to the readiness long run, until a regeneration finds them scored.
 *
 * The `return_*` columns hold a return from a break while it runs: the
 * established level it climbs back to, the break length and the step it is on,
 * frozen at the ramp's start and cleared when it ends. See
 * `docs/decisions/a-return-from-a-break-ramps-back-to-the-established-level.md`.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $race_goal_id
 * @property float|null $anchor_weekly_volume_km
 * @property Carbon|null $anchor_moved_on
 * @property float|null $anchor_moved_from_km
 * @property float|null $volume_floor_km
 * @property bool $increases_held
 * @property float|null $return_level_km
 * @property int|null $return_break_weeks
 * @property int|null $return_step
 * @property Carbon|null $return_step_started_at
 * @property Carbon|null $under_ready_noted_at
 * @property Carbon|null $block_goals_appended_at
 * @property int|null $process_pct
 * @property SeasonPerformance|null $performance_state
 * @property Carbon|null $record_settled_at
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property-read User $user
 * @property-read RaceGoal|null $raceGoal
 */
#[Fillable(['user_id', 'race_goal_id', 'anchor_weekly_volume_km', 'anchor_moved_on', 'anchor_moved_from_km', 'volume_floor_km', 'increases_held', 'return_level_km', 'return_break_weeks', 'return_step', 'return_step_started_at', 'under_ready_noted_at', 'block_goals_appended_at', 'process_pct', 'performance_state', 'record_settled_at', 'starts_at', 'ends_at'])]
class Season extends Model
{
    /** @use HasFactory<SeasonFactory> */
    use HasFactory;

    #[Override]
    protected static function booted(): void
    {
        $bust = function (Season $row): void {
            app(ResolveSeasonAction::class)->forget($row->user_id);
        };

        static::saved($bust);
        static::deleted($bust);
    }

    /** The weekly km its weeks are sized from: the anchor, or a race season's volume floor where that is higher. */
    public function levelKm(): float
    {
        return max((float) $this->anchor_weekly_volume_km, (float) $this->volume_floor_km);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<RaceGoal, $this>
     */
    public function raceGoal(): BelongsTo
    {
        return $this->belongsTo(RaceGoal::class);
    }

    /**
     * @return HasMany<SeasonGoal, $this>
     */
    public function goals(): HasMany
    {
        return $this->hasMany(SeasonGoal::class)->orderBy('id');
    }

    /**
     * @return MorphMany<Analysis, $this>
     */
    public function analyses(): MorphMany
    {
        return $this->morphMany(Analysis::class, 'subject');
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'race_goal_id' => 'integer',
            'anchor_weekly_volume_km' => 'float',
            'anchor_moved_on' => 'date:Y-m-d',
            'anchor_moved_from_km' => 'float',
            'volume_floor_km' => 'float',
            'increases_held' => 'boolean',
            'return_level_km' => 'float',
            'return_break_weeks' => 'integer',
            'return_step' => 'integer',
            'return_step_started_at' => 'date:Y-m-d',
            'under_ready_noted_at' => 'datetime',
            'block_goals_appended_at' => 'datetime',
            'process_pct' => 'integer',
            'performance_state' => SeasonPerformance::class,
            'record_settled_at' => 'datetime',
            'starts_at' => 'date:Y-m-d',
            'ends_at' => 'date:Y-m-d',
        ];
    }
}
