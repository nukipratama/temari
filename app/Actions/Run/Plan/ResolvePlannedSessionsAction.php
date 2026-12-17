<?php

declare(strict_types=1);

namespace App\Actions\Run\Plan;

use App\Models\PlannedSession;
use Illuminate\Database\Eloquent\Collection;

/**
 * The athlete's planned sessions across a date range, read once per request.
 *
 * Bound `scoped()` in AppServiceProvider. A request whose range falls inside one
 * already read is served from the wider window.
 *
 * {@see PlannedSession::booted()} drops the memo on any write; a caller that
 * deletes rows in bulk must call {@see self::forget()} itself, since a mass
 * `delete()` fires no model events.
 */
class ResolvePlannedSessionsAction
{
    /** @var array<int, list<array{from: string, to: string, dates: list<string>, rows: Collection<int, PlannedSession>}>> */
    private array $memo = [];

    /** @return Collection<int, PlannedSession> */
    public function __invoke(int $userId, string $from, string $to): Collection
    {
        foreach ($this->memo[$userId] ?? [] as $window) {
            if ($window['from'] <= $from && $window['to'] >= $to) {
                $wanted = array_filter($window['dates'], static fn (string $date): bool => $date >= $from && $date <= $to);

                return new Collection(array_values(array_intersect_key($window['rows']->all(), $wanted)));
            }
        }

        $rows = PlannedSession::query()
            ->where('user_id', $userId)
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')
            ->get();

        $this->memo[$userId][] = self::window($from, $to, $rows);

        return $rows;
    }

    /**
     * Serves every later read inside the range from these rows instead of the database.
     *
     * @param  Collection<int, PlannedSession>  $rows
     */
    public function remember(int $userId, string $from, string $to, Collection $rows): void
    {
        $this->memo[$userId] = [self::window($from, $to, $rows)];
    }

    /**
     * @param  Collection<int, PlannedSession>  $rows
     * @return array{from: string, to: string, dates: list<string>, rows: Collection<int, PlannedSession>}
     */
    private static function window(string $from, string $to, Collection $rows): array
    {
        $rows = $rows->values();

        return ['from' => $from, 'to' => $to, 'dates' => array_map(static fn (PlannedSession $row): string => $row->date->toDateString(), array_values($rows->all())), 'rows' => $rows];
    }

    public function forget(int $userId): void
    {
        unset($this->memo[$userId]);
    }
}
