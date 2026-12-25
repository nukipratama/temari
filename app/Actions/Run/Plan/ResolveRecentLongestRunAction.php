<?php

declare(strict_types=1);

namespace App\Actions\Run\Plan;

use App\Models\ActivityDetail;
use Illuminate\Support\Carbon;

/**
 * The longest run in the `$days` before `$asOf`'s day. A run on `$asOf` itself
 * is left out, so the session it ran never resizes itself.
 */
class ResolveRecentLongestRunAction
{
    /** @var array<string, float|null> */
    private array $memo = [];

    /** @var array<int, list<array{date: string, distance_m: float}>> */
    private array $remembered = [];

    /**
     * Serves every later read from these runs instead of the database.
     *
     * @param  list<array{date: string, distance_m: float}>  $runs
     */
    public function remember(int $userId, array $runs): void
    {
        $this->memo = [];
        $this->remembered[$userId] = $runs;
    }

    public function __invoke(int $userId, Carbon $asOf, int $days): ?float
    {
        $key = $userId.'|'.$asOf->toDateString().'|'.$days;

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        if (isset($this->remembered[$userId])) {
            $from = $asOf->copy()->subDays($days)->toDateString();
            $before = $asOf->toDateString();
            $distances = array_column(array_filter($this->remembered[$userId], static fn (array $run): bool => $run['date'] >= $from && $run['date'] < $before), 'distance_m');

            return $this->memo[$key] = $distances === [] ? null : max($distances);
        }

        $distanceM = ActivityDetail::query()
            ->forUser($userId)
            ->where('start_date_local', '>=', $asOf->copy()->subDays($days)->startOfDay())
            ->where('start_date_local', '<', $asOf->copy()->startOfDay())
            ->max('distance');
        assert($distanceM === null || is_numeric($distanceM));

        return $this->memo[$key] = $distanceM === null ? null : (float) $distanceM;
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
