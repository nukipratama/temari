<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\AI\Analysis;
use App\Actions\Run\Plan\ResolveTrailingWeeksAction;
use App\Services\Gamification\StreakSettlementService;
use Database\Factories\WeeklySnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Override;
use App\Services\Run\Metrics\TrainingFormStatus;

/**
 * @property int $id
 * @property int $user_id
 * @property Carbon $week_ending
 * @property float|null $distance_km
 * @property int|null $runs
 * @property int|null $elapsed_time_sec
 * @property float|null $weekly_trimp
 * @property float|null $atl_7d
 * @property float|null $ctl_42d
 * @property float|null $form
 * @property TrainingFormStatus|null $form_status
 * @property float|null $avg_decoupling
 * @property float|null $avg_decoupling_v2
 * @property float|null $monotony
 * @property float|null $strain
 * @property-read User $user
 */
#[Fillable([
    'user_id',
    'week_ending',
    'distance_km',
    'runs',
    'elapsed_time_sec',
    'weekly_trimp',
    'atl_7d',
    'ctl_42d',
    'form',
    'form_status',
    'avg_decoupling',
    'avg_decoupling_v2',
    'monotony',
    'strain',
])]
class WeeklySnapshot extends Model
{
    /** @use HasFactory<WeeklySnapshotFactory> */
    use HasFactory;

    #[Override]
    protected static function booted(): void
    {
        $bust = function (WeeklySnapshot $row): void {
            app(ResolveTrailingWeeksAction::class)->forget($row->user_id);
        };
        $markStreakDirty = function (WeeklySnapshot $row): void {
            app(StreakSettlementService::class)->markDirty($row->user_id, $row->week_ending);
        };

        static::saved($bust);
        static::deleted($bust);
        static::saved($markStreakDirty);
        static::deleted($markStreakDirty);
    }

    /** {@see self::$week_ending} as Y-m-d, read without building a Carbon. */
    public function weekEndingDay(): string
    {
        $day = $this->attributes['week_ending'];
        assert(is_string($day));

        return substr($day, 0, 10);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Analysis rows (e.g. the WeeklyRecap narration) whose subject is this
     * snapshot. The Analysis table stores `subject_type`/`subject_id`, so this
     * is a class-name morph. Lets chain queries filter by recap status with a
     * user-scoped correlated subquery instead of plucking global subject ids.
     *
     * @return MorphMany<Analysis, $this>
     */
    public function analyses(): MorphMany
    {
        return $this->morphMany(Analysis::class, 'subject');
    }

    /**
     * Counts the run of weeks (each with runs > 0) that are consecutive,
     * walking back from the most recent `week_ending`. Weeks are consecutive
     * when their `week_ending` dates are exactly 7 days apart; the first gap
     * ends the streak. Non-adjacent weeks (e.g. weeks 1, 5, 9) yield a streak
     * of 1, not 3.
     *
     * A streak only counts as *live* when its most recent running week is the
     * current or the immediately-prior week. If an entire week has closed since
     * the last run, the streak is broken and this returns 0 regardless of how
     * long the historical run was.
     *
     * A week a {@see StreakRestToken} was spent on is bridged rather than
     * counted: it neither breaks the run of weeks nor adds to it, because the
     * user did not run that week.
     */
    public static function consecutiveWeekStreak(int $userId): int
    {
        /** @var list<Carbon> $weekEndings */
        $weekEndings = self::query()
            ->where('user_id', $userId)
            ->where('runs', '>', 0)
            ->orderByDesc('week_ending')
            ->pluck('week_ending')
            ->all();

        if ($weekEndings === []) {
            return 0;
        }

        $forgiven = StreakRestToken::forgivenWeekEndings($userId);

        // Weeks end on Sunday (see WeeklyAggregator). If the newest running week
        // is older than last week's ending, a full week has closed with no run.
        $oldestLiveWeek = Carbon::today()->endOfWeek(Carbon::SUNDAY)->startOfDay()->subDays(7);
        while (isset($forgiven[$oldestLiveWeek->toDateString()])) {
            $oldestLiveWeek->subDays(7);
        }

        if ($weekEndings[0]->copy()->startOfDay()->lt($oldestLiveWeek)) {
            return 0;
        }

        $streak = 1;
        $previous = $weekEndings[0]->copy()->startOfDay();

        foreach (\array_slice($weekEndings, 1) as $weekEnding) {
            $current = $weekEnding->copy()->startOfDay();
            $expected = $previous->copy()->subDays(7);
            while (! $expected->equalTo($current) && isset($forgiven[$expected->toDateString()])) {
                $expected->subDays(7);
            }

            if (! $expected->equalTo($current)) {
                break;
            }

            $streak++;
            $previous = $current;
        }

        return $streak;
    }

    /**
     * The form_status of the user's most recent weekly snapshot, or null when
     * they have none, so the profile / persona narrators tone-match the current
     * load state, the same state this week's recap reads.
     */
    public static function latestFormStatus(int $userId): ?TrainingFormStatus
    {
        $status = self::query()
            ->where('user_id', $userId)
            ->orderByDesc('week_ending')
            ->value('form_status');
        assert($status === null || $status instanceof TrainingFormStatus);

        return $status;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'week_ending' => 'date:Y-m-d',
            'distance_km' => 'float',
            'runs' => 'integer',
            'elapsed_time_sec' => 'integer',
            'weekly_trimp' => 'float',
            'atl_7d' => 'float',
            'ctl_42d' => 'float',
            'form' => 'float',
            'form_status' => TrainingFormStatus::class,
            'avg_decoupling' => 'float',
            'avg_decoupling_v2' => 'float',
            'monotony' => 'float',
            'strain' => 'float',
        ];
    }
}
