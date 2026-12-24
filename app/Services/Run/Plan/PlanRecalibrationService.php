<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use Throwable;
use App\Jobs\Run\RecalibrateTrainingHistoryJob;
use App\Models\User;
use App\Services\Run\Metrics\WeeklyAggregator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class PlanRecalibrationService
{
    public function __construct(
        private RecalibratedSummaries $summaries,
        private WeeklyAggregator $weeklyAggregator,
        private Periodizer $periodizer,
    ) {
    }

    /**
     * Ordinary recalibration after a zone change or ingest: run metrics, weekly
     * snapshots and the future plan follow the current zones. Past
     * prescriptions and the grades given against shown advice are kept.
     *
     * @return array{activities: int, snapshots: int}
     */
    public function recalibrate(User $user, bool $dryRun = false, int $lockTtlSeconds = 3600): array
    {
        return $this->exclusively($user, $dryRun, $lockTtlSeconds, function (User $user): array {
            $startedAt = Carbon::now();
            $activities = 0;
            while (($computed = $this->summaries->computeNext($user, $startedAt)) > 0) {
                $activities += $computed;
            }

            return ['activities' => $activities, 'snapshots' => $this->settle($user)];
        });
    }

    /**
     * One queued step of the same recalibration: works out the next few runs,
     * or, once none are left, settles them all in one transaction. Until then
     * everything keeps reading the history as it was.
     *
     * @return bool whether another step is needed
     */
    public function advance(User $user, int $lockTtlSeconds): bool
    {
        return (bool) Cache::lock(RecalibrateTrainingHistoryJob::overlapLockKey($user->id), $lockTtlSeconds)
            ->block(30, function () use ($user, $lockTtlSeconds): bool {
                $startedAt = $this->markStarted($user);
                if ($this->summaries->computeNext($user, $startedAt) > 0) {
                    return true;
                }

                return $this->periodizer->withRegenerationLock(
                    $user,
                    fn (): bool => ! $this->settleIfComplete($user, $startedAt),
                    lockTtlSeconds: $lockTtlSeconds,
                );
            });
    }

    private function markStarted(User $user): Carbon
    {
        $startedAt = $user->plan_recalibration_started_at;
        if ($startedAt === null || $user->plan_recalibration_completed_at !== null) {
            $startedAt = Carbon::now();
            $user->forceFill([
                'plan_recalibration_started_at' => $startedAt,
                'plan_recalibration_completed_at' => null,
            ])->saveQuietly();
        }

        return $startedAt;
    }

    private function settleIfComplete(User $user, Carbon $startedAt): bool
    {
        return (bool) PlanRecalibrationDispatch::withoutDispatching(fn (): bool => DB::transaction(function () use ($user, $startedAt): bool {
            $current = $user->fresh() ?? $user;
            if ($this->summaries->outstanding($current, $startedAt)->exists()) {
                return false;
            }

            $this->settle($current);
            $current->forceFill(['plan_recalibration_completed_at' => Carbon::now()])->saveQuietly();

            return true;
        }, attempts: 3));
    }

    private function settle(User $user): int
    {
        $this->summaries->apply($user);
        $snapshots = $this->weeklyAggregator->rebuildFor($user);
        $this->periodizer->regenerateWithinLock($user);

        return $snapshots;
    }

    /**
     * Runs $work for one non-demo user under the recalibration and plan
     * regeneration locks, inside one transaction that a dry run rolls back,
     * with the recalibration progress markers around it.
     *
     * @template T
     *
     * @param  callable(User): T  $work
     * @return T
     */
    public function exclusively(User $user, bool $dryRun, int $lockTtlSeconds, callable $work): mixed
    {
        if ($user->is_demo) {
            throw new InvalidArgumentException('Demo users must be refreshed with demo:seed.');
        }

        $dirty = false;
        $result = Cache::lock(RecalibrateTrainingHistoryJob::overlapLockKey($user->id), $lockTtlSeconds)
            ->block(30, function () use ($user, $dryRun, $lockTtlSeconds, $work, &$dirty): mixed {
                return $this->periodizer->withRegenerationLock($user, function () use ($user, $dryRun, $work, &$dirty): mixed {
                    if (! $dryRun) {
                        $user->forceFill([
                            'plan_recalibration_started_at' => Carbon::now(),
                            'plan_recalibration_completed_at' => null,
                        ])->saveQuietly();
                    }

                    DB::beginTransaction();

                    try {
                        $result = PlanRecalibrationDispatch::withoutDispatching(
                            fn (): mixed => $work($user->fresh() ?? $user),
                        );

                        if ($dryRun) {
                            DB::rollBack();
                        } else {
                            DB::commit();
                            $user->forceFill(['plan_recalibration_completed_at' => Carbon::now()])->saveQuietly();
                            if (Cache::get(RecalibrateTrainingHistoryJob::dirtyMarkerKey($user->id))) {
                                $dirty = true;
                                Cache::forget(RecalibrateTrainingHistoryJob::dirtyMarkerKey($user->id));
                            }
                        }

                        return $result;
                    } catch (Throwable $exception) {
                        if (DB::transactionLevel() > 0) {
                            DB::rollBack();
                        }

                        throw $exception;
                    }
                }, lockTtlSeconds: $lockTtlSeconds);
            });

        $lateDirty = ! $dryRun && Cache::get(RecalibrateTrainingHistoryJob::dirtyMarkerKey($user->id));
        if ($dirty || $lateDirty) {
            RecalibrateTrainingHistoryJob::dispatch($user->id)->delay(5)->afterCommit();
        }

        return $result;
    }
}
