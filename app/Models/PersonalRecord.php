<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PrCategory;
use App\Actions\Run\Metrics\ResolveDistanceRecordsAction;
use Database\Factories\PersonalRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property int $id
 * @property int $user_id
 * @property PrCategory $category
 * @property float $value_sec
 * @property int|null $activity_id
 * @property Carbon $set_at
 * @property-read User $user
 * @property-read Activity|null $activity
 */
#[Fillable([
    'user_id',
    'category',
    'value_sec',
    'activity_id',
    'set_at',
])]
class PersonalRecord extends Model
{
    /** @use HasFactory<PersonalRecordFactory> */
    use HasFactory;

    #[Override]
    protected static function booted(): void
    {
        $bust = function (PersonalRecord $row): void {
            app(ResolveDistanceRecordsAction::class)->forget($row->user_id);
        };

        static::saved($bust);
        static::deleted($bust);
    }

    /**
     * Records owned by the given user.
     *
     * @param  Builder<PersonalRecord>  $query
     * @return Builder<PersonalRecord>
     */
    #[Scope]
    protected function forUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * The four race distances, each with the athlete's best or null when it is not set yet.
     *
     * @return list<array{category: string, value_sec: float|null, set_at: string|null}>
     */
    public static function raceDistanceBests(int $userId): array
    {
        $categories = [PrCategory::Km5, PrCategory::Km10, PrCategory::HalfMarathon, PrCategory::Marathon];

        $records = self::query()
            ->forUser($userId)
            ->whereIn('category', $categories)
            ->get()
            ->keyBy(fn (self $record): string => $record->category->value);

        return array_map(fn (PrCategory $category): array => [
            'category' => $category->value,
            'value_sec' => $records->get($category->value)?->value_sec,
            'set_at' => $records->get($category->value)?->set_at->toDateString(),
        ], $categories);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Activity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'activity_id' => 'integer',
            'value_sec' => 'float',
            'set_at' => 'datetime:Y-m-d\TH:i:s',
            'category' => PrCategory::class,
        ];
    }
}
