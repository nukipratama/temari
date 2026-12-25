<?php

declare(strict_types=1);

use App\Jobs\Strava\RetryOrphanedStravaGrantReleasesJob;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

uses()->group('structure');

/**
 * The demo account is excluded from every kickoff billing scheduler, with no
 * exception. See docs/decisions/demo-user-billing-exclusion.md.
 *
 * Exclusion is applied per command, not globally, so a newly scheduled command
 * is included by default and nothing notices. This is the tripwire: every
 * scheduled command has to be classified below, and one that is neither known
 * to exclude the demo user nor listed as unable to bill fails the gate.
 *
 * The behavioural proof for each entry in BILLING lives with the command's own
 * test (see the "skips/excludes the demo user" cases in tests/Feature/Console).
 *
 * A command that delegates its user selection to an action lists that file
 * alongside its own, so the source scan still reaches the exclusion.
 */

/**
 * Spends money or Strava budget per user. Must filter the demo account out of
 * its own user selection.
 *
 * @var array<string, string>
 */
const BILLING = [
    'ai:daily-briefing' => 'User::notDemo() on the active-user scan',
    'ai:weekly-recap' => 'User::notDemo() on the active-user scan KickoffWeeklyRecaps, the action the command delegates to, draws from',
    'ai:weekly-profile' => 'User::notDemo() on the profile scan, via the shared RecentlyActiveUsers action',
    'ai:catch-up' => 'creates rows only, off the RecentlyActiveUsers scan (User::notDemo()) that KickoffWeeklyRecaps draws from too',
    'ai:trend-read' => 'User::notDemo() on the active-user scan',
    'strava:sync' => 'notDemo() on the connection scan',
    'strava:sync-zones' => 'notDemo() on the connection scan',
    'strava:ingest' => 'whereHas(user, is_demo = false) on the stub drain',
    'strava:hydrate-backlog' => 'where(is_demo, false) on the user scan, and DetailHydrator refuses a demo run again per activity',
    'streak:remind' => 'where(is_demo, false) inside the command',
    'race:remind' => 'notDemo() on the race scan inside the command',
    'race:ask-outcome' => 'notDemo() on the race scan inside the command',
    'plan:settle-time-trials' => 'notDemo() on the trial scan inside the command',
    'plan:lock-next-week' => 'notDemo() on the user scan inside the command',
    'fitness:notify-improvement' => 'notDemo() on the user scan inside the command',
    'ai:self-heal' => 'every sweep in SelfHealer draws from RecentlyActiveUsers, which applies User::notDemo()',
    'intervals-icu:sync' => 'notDemo() on the user scan; calls intervals.icu per athlete',
];

/**
 * Cannot bill on the demo account's behalf, with the reason it cannot. A blanket
 * notDemo() here would be cargo cult, so each one states why it is safe.
 *
 * @var array<string, string>
 */
const NON_BILLING = [
    RetryOrphanedStravaGrantReleasesJob::class => 'releases orphaned Strava grants by athlete id, no LLM call and no per-user read budget',
    'schedule:heartbeat' => 'writes one Redis timestamp, touches no user',
    'schedule:monday-check' => 'reads settlement cursors and the scheduler-chain flags and pushes one maintainer alert, no LLM and no Strava call',
    'schedule:check-late' => 'reads the heartbeat table and the scheduler-chain flags and pushes maintainer alerts, no LLM and no Strava call',
    'horizon:snapshot' => "stores Horizon's queue and job metrics in Redis, no LLM and no Strava call",
    'demo:daily-refresh' => 'the demo account is the point; rule-based fill, zero LLM tokens',
    'queue:prune-failed' => 'deletes rows, touches no user',
    'analytics:prune' => 'deletes rows, touches no user',
    'model:prune' => 'deletes expired Telegram dedupe and token-use rows, touches no user',
    'notifications:recover-deliveries' => 'updates delivery state only, makes no provider or LLM calls',
    'notifications:release-held' => 'queues sends already triggered and held in quiet hours, no LLM and no Strava call',
    'notifications:prune-push-subscriptions' => 'deletes unseen push subscriptions, makes no provider or LLM calls',
    'geo:backfill-locations' => 'free Nominatim lookup, no LLM and no Strava call',
    'weather:correct-forecast' => 'free Open-Meteo lookup, no LLM and no Strava call',
    'weather:refresh-forecasts' => 'free Open-Meteo lookup, no LLM and no Strava call; notDemo() on the scan',
    'weather:backfill' => 'free Open-Meteo lookup, no LLM and no Strava call',
    'streak:settle' => 'reads weekly snapshots and writes rest-token rows, no LLM and no Strava call',
    'trend:snapshot-daily' => 'free local computation (VdotEstimator + StreamSummary), no LLM and no Strava call',
    'plan:close-finished-races' => 'stamps completed_at on race goals whose day has passed, no LLM and no Strava call',
    'ai:spend-digest' => 'reads today\'s ai_token_usages rows and pushes one maintainer summary, no LLM and no Strava call',
    'exceptions:digest' => 'reads cached exception fingerprints and pushes one maintainer summary, touches no user',
    'briefing:morning-push' => 'sends a briefing ai:daily-briefing already generated and never generates one, no LLM and no Strava call; the demo identity has no outbound channel anyway',
    'plan:score-compliance' => 'scores settled sessions and reconciles the plan, no LLM and no Strava call',
    'plan:prepare-forecasts' => 'works out and caches the season forecast, no LLM and no Strava call',
    'plan:regenerate' => 'rewrites plans and starts the regenerate cooldown, no LLM and no Strava call',
];

/**
 * @return list<string>
 */
function scheduledCommandNames(): array
{
    return array_values(collect(app(Schedule::class)->events())
        ->map(function (Event $event): ?string {
            if ($event instanceof CallbackEvent) {
                return $event->description;
            }

            preg_match('/artisan[\'"]? (?:[\'"])?([a-z0-9:_-]+)/i', (string) $event->command, $matches);

            return $matches[1] ?? null;
        })
        ->filter()
        ->unique()
        ->all());
}

it('classifies every scheduled command as billing or not, so a new one cannot slip past the demo exclusion', function (): void {
    $classified = array_merge(array_keys(BILLING), array_keys(NON_BILLING));
    $unclassified = array_diff(scheduledCommandNames(), $classified);

    expect($unclassified)->toBe(
        [],
        'A newly scheduled command is not classified. If it bills per user (LLM or Strava reads), it must exclude the demo account and be listed in BILLING; otherwise list it in NON_BILLING with the reason it cannot bill. See docs/decisions/demo-user-billing-exclusion.md.',
    );
});

it('keeps every command it calls billing actually scheduled', function (): void {
    $scheduled = scheduledCommandNames();

    foreach (array_keys(BILLING) as $command) {
        expect(in_array($command, $scheduled, true))
            ->toBeTrue("[{$command}] is listed as a billing scheduler but is no longer scheduled");
    }
});

it('reads the demo exclusion straight out of each billing command source', function (string $command, string ...$paths): void {
    $source = collect($paths)->map(fn (string $path): string => (string) file_get_contents(base_path($path)))->implode("\n");

    expect($source)->toMatch('/notDemo\(\)|is_demo.{0,20}false/s', "[{$command}] no longer filters the demo account out of its user selection");
})->with([
    'ai:daily-briefing' => ['ai:daily-briefing', 'app/Console/Commands/AI/DailyBriefingCommand.php', 'app/Actions/AI/RecentlyActiveUsers.php'],
    'ai:weekly-recap' => ['ai:weekly-recap', 'app/Console/Commands/AI/WeeklyRecapCommand.php', 'app/Actions/AI/KickoffWeeklyRecaps.php', 'app/Actions/AI/RecentlyActiveUsers.php'],
    'ai:weekly-profile' => ['ai:weekly-profile', 'app/Console/Commands/AI/WeeklyProfileCommand.php', 'app/Actions/AI/RecentlyActiveUsers.php'],
    'ai:catch-up' => ['ai:catch-up', 'app/Console/Commands/AI/CatchUpCommand.php', 'app/Actions/AI/KickoffCatchUp.php', 'app/Actions/AI/RecentlyActiveUsers.php', 'app/Actions/AI/KickoffWeeklyRecaps.php'],
    'ai:trend-read' => ['ai:trend-read', 'app/Console/Commands/AI/TrendReadCommand.php', 'app/Actions/AI/RecentlyActiveUsers.php'],
    'strava:sync' => ['strava:sync', 'app/Console/Commands/Strava/SyncCommand.php'],
    'strava:sync-zones' => ['strava:sync-zones', 'app/Console/Commands/Strava/SyncZonesCommand.php'],
    'strava:ingest' => ['strava:ingest', 'app/Console/Commands/Strava/IngestCommand.php'],
    'streak:remind' => ['streak:remind', 'app/Console/Commands/Gamification/StreakRemindCommand.php'],
    'race:remind' => ['race:remind', 'app/Console/Commands/Run/RaceRemindCommand.php'],
    'race:ask-outcome' => ['race:ask-outcome', 'app/Console/Commands/Run/RaceOutcomeAskCommand.php'],
    'plan:settle-time-trials' => ['plan:settle-time-trials', 'app/Console/Commands/Run/TimeTrialSettleCommand.php'],
    'plan:lock-next-week' => ['plan:lock-next-week', 'app/Console/Commands/Run/NextWeekLockCommand.php'],
    'fitness:notify-improvement' => ['fitness:notify-improvement', 'app/Console/Commands/Run/FitnessNotifyImprovementCommand.php'],
    'strava:hydrate-backlog' => ['strava:hydrate-backlog', 'app/Console/Commands/Strava/HydrateBacklogCommand.php'],
    'ai:self-heal' => ['ai:self-heal', 'app/Console/Commands/AI/SelfHealCommand.php', 'app/Services/AI/SelfHealer.php', 'app/Actions/AI/RecentlyActiveUsers.php'],
    'intervals-icu:sync' => ['intervals-icu:sync', 'app/Console/Commands/IntervalsIcu/SyncCommand.php'],
]);
