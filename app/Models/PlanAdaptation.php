<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AdaptationReason;
use App\Enums\PlanOverrideKind;
use App\Models\AI\Analysis;
use App\Actions\Run\Plan\ResolveWeekAdaptationAction;
use Database\Factories\PlanAdaptationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * What the periodizer decided to do about one week, and why
 * ({@see \App\Services\Run\Plan\PlanAdapter}). Written once per
 * regeneration, keyed `unique(user_id, week_start)`, so the Plan tab can
 * explain a deload that a later readiness recovery would otherwise make
 * look unmotivated. The week's one athlete override (`override_*`) is the
 * only part written outside regeneration, by
 * {@see \App\Services\Run\Plan\QualityOverrideService}.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $week_start
 * @property AdaptationReason $reason
 * @property bool $deload
 * @property int $quality_delta
 * @property int $adherence_pct
 * @property int $stimulus_adherence_pct
 * @property float|null $volume_floor_km
 * @property bool $increases_held
 * @property int|null $hard_cap_minutes
 * @property array{moved_to: string|null, distance_m: int}|null $deferred_time_trial
 * @property array{date: string, time_trial: bool, baseline?: bool, session_type: string}|null $restorable_quality
 * @property array{date: string, time_trial: bool, baseline?: bool, session_type: string}|null $dropped_quality
 * @property array{date: string, time_trial: bool, baseline?: bool, session_type: string}|null $next_week_drop
 * @property PlanOverrideKind|null $override_kind
 * @property Carbon|null $override_date
 * @property Carbon|null $overridden_at
 * @property-read User $user
 */
#[Fillable([
    'user_id',
    'week_start',
    'reason',
    'deload',
    'quality_delta',
    'adherence_pct',
    'stimulus_adherence_pct',
    'volume_floor_km',
    'increases_held',
    'hard_cap_minutes',
    'deferred_time_trial',
    'restorable_quality',
    'dropped_quality',
    'next_week_drop',
    'override_kind',
    'override_date',
    'overridden_at',
])]
class PlanAdaptation extends Model
{
    /** @use HasFactory<PlanAdaptationFactory> */
    use HasFactory;

    #[Override]
    protected static function booted(): void
    {
        $bust = function (PlanAdaptation $row): void {
            app(ResolveWeekAdaptationAction::class)->forget($row->user_id);
        };

        static::saved($bust);
        static::deleted($bust);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return MorphMany<Analysis, $this>
     */
    public function analyses(): MorphMany
    {
        return $this->morphMany(Analysis::class, 'subject');
    }

    public function overrides(PlanOverrideKind $kind, Carbon $date): bool
    {
        return $this->override_kind === $kind && $this->override_date?->isSameDay($date) === true;
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'week_start' => 'date:Y-m-d',
            'reason' => AdaptationReason::class,
            'deload' => 'boolean',
            'quality_delta' => 'integer',
            'adherence_pct' => 'integer',
            'stimulus_adherence_pct' => 'integer',
            'volume_floor_km' => 'float',
            'increases_held' => 'boolean',
            'hard_cap_minutes' => 'integer',
            'deferred_time_trial' => 'array',
            'restorable_quality' => 'array',
            'dropped_quality' => 'array',
            'next_week_drop' => 'array',
            'override_kind' => PlanOverrideKind::class,
            'override_date' => 'date:Y-m-d',
            'overridden_at' => 'datetime',
        ];
    }
}
