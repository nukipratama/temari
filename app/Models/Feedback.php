<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use App\Enums\FeedbackReason;
use App\Enums\FeedbackSubject;
use Database\Factories\FeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * A runner saying "this is wrong" about one plan day or one narration. Read by
 * the owner in tinker; there is no admin surface and nothing reads it at
 * runtime, so the row only ever needs when it was written.
 *
 * `superseded_at` marks a flag whose narration has since been re-narrated: the
 * text it was about is gone, so it no longer stands against the block, while
 * the reason and note stay readable in devtools.
 *
 * @property int $id
 * @property int $user_id
 * @property FeedbackSubject $subject_type
 * @property int $subject_id
 * @property FeedbackReason|null $reason
 * @property string|null $note
 * @property string|null $build_commit the commit running when it was filed
 * @property Carbon|null $superseded_at
 * @property Carbon|null $created_at
 */
#[Fillable([
    'user_id',
    'subject_type',
    'subject_id',
    'reason',
    'note',
    'build_commit',
    'superseded_at',
])]
#[Table(name: 'feedback')]
class Feedback extends Model
{
    /** @use HasFactory<FeedbackFactory> */
    use HasFactory;

    /** Longest note the column and the form accept. */
    public const int MAX_NOTE_LENGTH = 280;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'subject_type' => FeedbackSubject::class,
            'subject_id' => 'integer',
            'reason' => FeedbackReason::class,
            'superseded_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
