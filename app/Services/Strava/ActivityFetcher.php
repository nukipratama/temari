<?php

declare(strict_types=1);

namespace App\Services\Strava;

use App\Enums\StravaReadSource;
use App\Models\Activity;
use App\Models\StravaConnection;
use App\Support\Numeric;
use Carbon\CarbonImmutable;

class ActivityFetcher
{
    private const int PER_PAGE = 200;

    /**
     * Trailing window (days) within which the walk never stops at a known id, so
     * a backdated upload nested among already-synced runs is still discovered.
     */
    private const int DISCOVERY_WINDOW_DAYS = 14;

    public function __construct(private readonly StravaClient $client)
    {
    }

    /**
     * Fetch the activity-summary payloads of runs not yet stored locally, plus how many Strava
     * reads the walk actually spent.
     *
     * Relies on the Strava `/athlete/activities` invariant that results are ordered newest-first,
     * and returns the new summaries sorted oldest-first so the caller can store them
     * chronologically.
     *
     * The walk keeps scanning past a known id while the activity started within the trailing
     * DISCOVERY_WINDOW_DAYS window, because a backdated upload sits at its chronological position
     * among already-synced runs; below the window a known id means the history is fully synced and
     * the walk stops.
     *
     * `$since` stops the walk at the first activity that started on or before it. `$maxPages` stops
     * it after that many full pages and returns `resume_before` (one second past the oldest
     * activity read, null once finished); passing it back as `$before` resumes at that second,
     * skipping runs already held.
     *
     * @return array{summaries: list<array<string, mixed>>, api_calls: int, resume_before: ?int}
     */
    public function fetchNewSummaries(
        StravaConnection $connection,
        StravaReadSource $source,
        ?CarbonImmutable $since = null,
        ?int $before = null,
        ?int $maxPages = null,
    ): array {
        $windowStart = CarbonImmutable::now()->subDays(self::DISCOVERY_WINDOW_DAYS);

        $summaries = [];
        $page = 1;
        $apiCalls = 0;
        $resumeBefore = null;

        while (true) {
            $response = $this->client->get($connection, '/athlete/activities', $source, query: array_filter([
                'per_page' => self::PER_PAGE,
                'page' => $page,
                'before' => $before,
            ], fn (?int $value): bool => $value !== null));
            $apiCalls++;

            /** @var list<array<string, mixed>> $items */
            $items = $response->json() ?? [];
            if ($items === []) {
                break;
            }

            $stop = $this->collectNewSummaries($items, $this->storedIds($connection->user_id, $items), $windowStart, $since, $summaries, stopOnKnown: $before === null);

            if ($stop || count($items) < self::PER_PAGE) {
                break;
            }
            if ($maxPages !== null && $page >= $maxPages) {
                $oldest = $this->oldestStartEpoch($items);
                $resumeBefore = $oldest === null ? null : $oldest + 1;
                break;
            }
            $page++;
        }

        // Strava paginates newest-first; reverse so the caller stores oldest-first.
        usort($summaries, fn (array $a, array $b): int => Numeric::int($a['id']) <=> Numeric::int($b['id']));

        return ['summaries' => $summaries, 'api_calls' => $apiCalls, 'resume_before' => $resumeBefore];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<int, int> the page's runs already stored, keyed by their Strava id
     */
    private function storedIds(int $userId, array $items): array
    {
        return Activity::query()
            ->withStubs()
            ->where('user_id', $userId)
            ->whereIn('strava_external_id', array_map(static fn (array $item): int => Numeric::int($item['id'] ?? 0), $items))
            ->toBase()
            ->pluck('id', 'strava_external_id')
            ->map(static fn (mixed $id): int => Numeric::int($id))
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function oldestStartEpoch(array $items): ?int
    {
        $starts = array_filter(array_map(
            fn (array $item): ?int => is_string($item['start_date'] ?? null) && $item['start_date'] !== ''
                ? CarbonImmutable::parse($item['start_date'])->getTimestamp()
                : null,
            $items,
        ), fn (?int $epoch): bool => $epoch !== null);

        return $starts === [] ? null : min($starts);
    }

    /**
     * Walk one page of activities, appending new run summaries to $summaries.
     * Returns true when the caller should stop paginating (known id below the
     * window, or the $since bound reached).
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, int>  $existingSet
     * @param  list<array<string, mixed>>  $summaries
     */
    private function collectNewSummaries(array $items, array $existingSet, CarbonImmutable $windowStart, ?CarbonImmutable $since, array &$summaries, bool $stopOnKnown): bool
    {
        foreach ($items as $item) {
            $id = Numeric::int($item['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if (isset($existingSet[$id])) {
                // Don't stop inside the trailing window: a backdated upload can
                // still sit below this already-synced run. A resumed backfill
                // never stops on a known run; only Strava running out ends it.
                if (! $stopOnKnown || $this->startedAfter($item, $windowStart)) {
                    continue;
                }

                return true;
            }
            if ($since instanceof CarbonImmutable && $this->startedOnOrBefore($item, $since)) {
                return true;
            }
            if (! $this->isRun($item)) {
                continue;
            }
            $summaries[] = $item;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function startedOnOrBefore(array $item, CarbonImmutable $since): bool
    {
        $start = $item['start_date'] ?? null;
        if (! is_string($start) || $start === '') {
            return false;
        }

        return CarbonImmutable::parse($start)->lessThanOrEqualTo($since);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function startedAfter(array $item, CarbonImmutable $moment): bool
    {
        $start = $item['start_date'] ?? null;
        if (! is_string($start) || $start === '') {
            return false;
        }

        return CarbonImmutable::parse($start)->greaterThan($moment);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isRun(array $item): bool
    {
        return RunSportType::matches($item);
    }
}
