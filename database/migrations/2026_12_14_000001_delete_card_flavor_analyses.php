<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The card flavor line (`card_flavor`) is no longer shown or generated, so its
 * stored rows and the runner flags on them go. A flag on a narration is a
 * `narration` feedback row keyed by the analysis id, with no foreign key, so it
 * is deleted first; the rows' versions and notification deliveries cascade.
 * The cost history in `ai_token_usages` on the analytics connection is kept.
 *
 * down() is a documented no-op: the deleted narration text cannot be restored.
 */
return new class () extends Migration {
    /** @contract-migration */
    public function up(): void
    {
        $cardFlavors = DB::table('ai_analyses')->where('analysis_type', 'card_flavor')->select('id');

        DB::table('feedback')
            ->where('subject_type', 'narration')
            ->whereIn('subject_id', $cardFlavors)
            ->delete();

        DB::table('ai_analyses')->where('analysis_type', 'card_flavor')->delete();
    }

    public function down(): void
    {
    }
};
