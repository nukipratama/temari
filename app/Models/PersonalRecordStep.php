<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PrCategory;
use Database\Factories\PersonalRecordStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * One run that lowered a personal record on its own date; a category's steps,
 * oldest first, are how that record came down.
 *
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
class PersonalRecordStep extends Model
{
    /** @use HasFactory<PersonalRecordStepFactory> */
    use HasFactory;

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
