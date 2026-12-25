<?php

declare(strict_types=1);

use App\Console\SchedulerChain;
use App\Jobs\Strava\RetryOrphanedStravaGrantReleasesJob;
use App\Models\TelegramLinkTokenUse;
use App\Models\TelegramUpdateReceipt;
use App\Services\Ops\MaintainerAlerter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::alwaysOnOneServer();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Push a maintainer Telegram alert when an AI-critical scheduled command fails,
// once per incident with one line when it next succeeds, so a broken command
// surfaces instead of silently taking down background narration/recovery. Only
// fires for commands that run; a scheduler that runs nothing has the heartbeat.
$alertOnFailure = static fn (Event $event, string $command): Event => $event
    ->onFailure(static fn () => app(MaintainerAlerter::class)->schedulerFailed($command))
    ->onSuccess(static fn () => app(MaintainerAlerter::class)->schedulerRecovered($command));

// Every minute: stamp a liveness timestamp on the durable Redis so the scheduler
// container's healthcheck (`schedule:heartbeat --check`) can tell a live
// schedule:work from a dead or wedged one. Deliberately no withoutOverlapping
// (the write is one idempotent SETEX) and no $alertOnFailure: while Redis is
// down this would fail every 60s, and the alerter's own cooldown is
// Redis-backed.
Schedule::command('schedule:heartbeat')->everyMinute()->evenInMaintenanceMode();

// 00:01: daily kickoff for active users (last 7 days) — one briefing_mascot_voice
// row each. Idempotent: a same-day re-run dispatches only still-missing types,
// never re-bills. withoutOverlapping/onOneServer rationale:
// docs/architecture/scheduler.md.
$alertOnFailure(Schedule::command('ai:daily-briefing')->dailyAt('00:01')->withoutOverlapping(30), 'ai:daily-briefing');

// 00:13: keep the seeded demo account fresh — one modest synthetic run (~5/week)
// plus a rule-based refresh of today's briefing/greeting/trend so the demo never
// renders an empty block once the date rolls. Zero LLM tokens
// (withoutDispatching + rule-based fill), so the demo-billing exclusion holds.
// Time chosen for Monday spacing — see docs/architecture/scheduler.md.
Schedule::command('demo:daily-refresh')->dailyAt('00:13')->withoutOverlapping(10);

// Monday 00:16: narrate last week's recap once per user, on final data. The
// per-ingest cascade only stages the row Pending (weekly cadence) — this is
// the single scheduled LLM call that fills it. The recap reads the week's own
// snapshot and plan, never the streak, so it does not wait on streak:settle;
// ai:self-heal may already have narrated it at 00:00.
$alertOnFailure(Schedule::command('ai:weekly-recap')->weeklyOn(1, '00:16')->withoutOverlapping(30), 'ai:weekly-recap');

// Monday 00:21: refresh the Profile-page persona summary + Temari voice once a
// week, just after the recap (00:16). These two have no per-run cadence, so
// this is their only auto-refresh; persona self-throttles per ISO week and
// the voice is invalidated weekly. Demo excluded. Mid-week freshness stays on
// "Reread". The voice quotes the settled weekly streak, so an athlete whose
// streak:settle has not finished keeps the row Pending and ai:self-heal
// narrates it once they are settled (AnalysisDispatcher::dispatchRow).
Schedule::command('ai:weekly-profile')->weeklyOn(1, '00:21')->withoutOverlapping(20);

// 00:04 daily, ahead of plan:regenerate (Monday 00:26): retire a race the
// athlete has already run. Retried at :04 every hour until it succeeds that
// day, so a deploy or a failure at 00:04 delays it by an hour, not a day.
$alertOnFailure(Schedule::command('plan:close-finished-races')->hourlyAt(4)->withoutOverlapping(10)
    ->when(static fn (): bool => ! SchedulerChain::isDoneToday(SchedulerChain::PLAN_CLOSE_FINISHED_RACES)), 'plan:close-finished-races')
    ->onSuccess(static fn () => SchedulerChain::markDoneToday(SchedulerChain::PLAN_CLOSE_FINISHED_RACES));

// 00:09 daily: judge every user's Planned rows that just became past —
// status/compliance_score/ran_anyway written once, never re-touched. Idempotent
// by construction (only ever selects still-Planned rows). Must run before
// plan:regenerate (Monday 00:26), which reads last week's average score.
// Retried at :09 every hour until it succeeds that day.
$alertOnFailure(Schedule::command('plan:score-compliance')->hourlyAt(9)->withoutOverlapping(20)
    ->when(static fn (): bool => ! SchedulerChain::isDoneToday(SchedulerChain::PLAN_SCORE_COMPLIANCE)), 'plan:score-compliance')
    ->onSuccess(static fn () => SchedulerChain::markDoneToday(SchedulerChain::PLAN_SCORE_COMPLIANCE));

// Monday 00:26: queue one job per user that regenerates their plan today-forward
// against their current fitness/race state. Past weeks and pinned rows are never touched.
// On-demand regeneration is also available from the Plan page. Chained after
// plan:close-finished-races (00:04) and plan:score-compliance (00:09): the
// ->when() below refuses to start until both have marked themselves done for
// today. Retried at :26 every Monday hour until one run succeeds and no user's
// job gives up, then held for the rest of the ISO week; see the Monday window in
// docs/architecture/scheduler.md.
//
// The periodizer is deterministic and free, and this command is LLM-free.
$alertOnFailure(Schedule::command('plan:regenerate')->mondays()->hourlyAt(26)->withoutOverlapping(45)
    ->when(static fn (): bool => SchedulerChain::prerequisitesMet(SchedulerChain::PLAN_REGENERATE)
        && ! SchedulerChain::isDoneThisWeek(SchedulerChain::PLAN_REGENERATE)), 'plan:regenerate')
    ->onSuccess(static fn () => SchedulerChain::markDoneThisWeek(SchedulerChain::PLAN_REGENERATE));

// Monday 06:00: one maintainer alert if a Monday entry above or streak:settle
// still has not succeeded six hours after the week closed. The entries keep
// retrying hourly regardless; individual gate skips are not alerted.
Schedule::command('schedule:monday-check')->weeklyOn(1, '06:00')->withoutOverlapping(10);

// 1st of the month 00:10: HR zones change rarely, so a monthly sweep is enough
// (also piggybacks the per-connect SyncZonesJob dispatch). Skips manual-source
// profiles and connections lacking `profile:read_all`. No numeric derivation
// behind "rarely" — see docs/architecture/scheduler.md.
Schedule::command('strava:sync-zones')->monthlyOn(1, '00:10')->withoutOverlapping(55);

// Trends tab's "Temari's read": the closed weeks toward the race, or six weeks
// against the six before. Daily, but it re-narrates only once a week closes or
// the race changes (TrendReadFingerprint). Never generated live per page view.
$alertOnFailure(Schedule::command('ai:trend-read arc')->dailyAt('06:00')->withoutOverlapping(20), 'ai:trend-read arc');

// Reconcile the seven closed days, never the open current day. Activity ingest
// repairs the affected date immediately; this is the rest-day and missed-event backstop.
$alertOnFailure(Schedule::command('trend:snapshot-daily')->dailyAt('03:45')->withoutOverlapping(55), 'trend:snapshot-daily');

// 03:52 daily: work out the forecast Plan and Race open with, for the day just begun. After
// the nightly entries that change what it reads: the race close, the compliance pass, Monday's
// regeneration and the weather corrections. Free and LLM-free; a miss is worked out on the first view.
Schedule::command('plan:prepare-forecasts')->dailyAt('03:52')->withoutOverlapping(10);

// Hourly self-heal sweep: re-kicks the earliest stalled AI block per user
// (weekly + monthly + per-activity chains, plus card/PR/briefing/profile/trend narration) — for
// cost-ceiling pauses (release at the midnight dailyCost() reset) and transient
// failures. Idempotent (invalidate=false): a no-op on blocks already advancing,
// never re-bills; Failed blocks are bounded by MAX_SELF_HEAL_ATTEMPTS then
// dead-lettered. Early-exits while generation is paused.
$alertOnFailure(Schedule::command('ai:self-heal')->hourly()->withoutOverlapping(55), 'ai:self-heal');

// Hourly catch-up sweep, the creation-side companion to ai:self-heal: recreates
// the kickoff rows a scheduler outage across 00:01 (or across the Monday
// 00:00-00:26 window) never created, since every self-heal family starts from a row that already
// exists. Upsert-only under AnalysisService::withoutDispatching() — an existing
// row of any status is untouched, nothing is queued and nothing is billed, so
// unlike ai:self-heal it deliberately keeps running while generation is paused.
// See docs/decisions/kickoff-catch-up-is-upsert-only.md.
$alertOnFailure(Schedule::command('ai:catch-up')->hourly()->withoutOverlapping(55), 'ai:catch-up');

// 21:00: today's spend per athlete and against both ceilings, pushed to every admin.
$alertOnFailure(Schedule::command('ai:spend-digest')->dailyAt('21:00')->withoutOverlapping(10), 'ai:spend-digest');

// 21:00: exception fingerprints first seen since yesterday's digest; silent on a quiet day.
$alertOnFailure(Schedule::command('exceptions:digest')->dailyAt('21:00')->withoutOverlapping(10), 'exceptions:digest');

// 02:20 daily: prune failed_jobs older than 7 days. Most entries are superseded
// dupes of the same Analysis rows (which are the real source of truth), so the
// table just bloats and reads as an alarming unexplained count during triage.
// 7-day derivation vs. MAX_SELF_HEAL_ATTEMPTS: docs/architecture/scheduler.md.
Schedule::command('queue:prune-failed --hours=168')->dailyAt('02:20')->withoutOverlapping(15);

// 02:25 daily: prune analytics-connection metering and audit tables. 90 days
// keeps enough history for cost/rate-limit triage without unbounded growth.
Schedule::command('analytics:prune')->dailyAt('02:25')->withoutOverlapping(15);

// Telegram webhook and long-poll receipts are retained for seven days; spent
// link-token claims expire with their one-hour tokens.
Schedule::command('model:prune', ['--model' => [TelegramUpdateReceipt::class]])->dailyAt('02:30')->withoutOverlapping(15);
Schedule::command('model:prune', ['--model' => [TelegramLinkTokenUse::class]])->dailyAt('02:31')->withoutOverlapping(15);

// 02:35 daily: drop push subscriptions no installed app has reported in 60 days,
// such as the one a Home-Screen reinstall leaves behind.
Schedule::command('notifications:prune-push-subscriptions')->dailyAt('02:35')->withoutOverlapping(15);

Schedule::command('notifications:recover-deliveries')->everyFiveMinutes()->withoutOverlapping(10);

// Every 5 minutes: queue everything held in a quiet-hours window (22:00-04:00)
// that has ended, oldest first. Running all day rather than once at 04:00 means a
// deploy or outage across 04:00 delays the release by one tick, not a day.
$alertOnFailure(Schedule::command('notifications:release-held')->everyFiveMinutes()->withoutOverlapping(10), 'notifications:release-held');

// Fallback poll behind the Strava webhook, hourly around the clock. It is the one
// scheduled job whose cost scales with user count — see
// docs/decisions/background-hydration-drain.md. At :07 so its inline per-athlete
// poll never holds back the serial :00 tick (docs/architecture/scheduler.md,
// "Tick order"). Bounded withoutOverlapping so a strand self-releases, not 24h.
Schedule::command('strava:sync')->hourlyAt(7)->withoutOverlapping(55);

// Retry grants whose local connection is gone or revoked until Strava confirms release.
Schedule::job(new RetryOrphanedStravaGrantReleasesJob())->dailyAt('02:40')->withoutOverlapping(30);

// Every 5 minutes: paced drain of pending activity stubs (the Strava rate-limit
// pacer). Its input is strava:sync stubs + detail-fetch retries (webhook activities
// self-dispatch their own ingest); batching keeps a backlog from 429-storming Strava.
// Batch=20 vs. the 15-minute read bucket: docs/architecture/scheduler.md.
Schedule::command('strava:ingest')->everyFiveMinutes()->withoutOverlapping(10);

// Every 15 minutes: drain the summary-only backlog newest-first, so an imported
// history converges on splits, TRIMP, PRs, cards and narration instead of waiting
// for someone to open each run. Sized from the background read headroom, so it
// yields the whole pool to live ingest; a tick only ever takes what the buckets
// allow. Matches the 15-minute read bucket's own decay window. See
// docs/decisions/background-hydration-drain.md.
Schedule::command('strava:hydrate-backlog')->everyFifteenMinutes()->withoutOverlapping(14);

// Hourly catch-up for activity reverse-geocoding: backfills start coords from the
// summary_polyline and re-queues ResolveActivityLocationJob for any GPS run still
// missing location_resolved_at. Primary dispatch is per-ingest; this sweeps up
// transient Nominatim misses and rows ingested before geo-on-ingest landed.
Schedule::command('geo:backfill-locations')->hourly()->withoutOverlapping(55);

// 03:15 daily: correct forecast-sourced weather (rainIsForecast=true) once the
// archive/reanalysis endpoint is reliable for it (a week+ old). Free HTTP, no
// LLM; a miss just leaves the row for the next run to retry. Never touches
// RunCard badges, only the weather_* columns.
Schedule::command('weather:correct-forecast')->dailyAt('03:15')->withoutOverlapping(55);

// 03:30 daily: fetch weather for runs with coords but a null weather_temp_max_c:
// gaps left by a transient Open-Meteo blip during ingest, then rows read at the
// start hour only. Rows older than the forecast window route to the archive
// endpoint automatically. Demo excluded. Free HTTP, no LLM.
Schedule::command('weather:backfill')->dailyAt('03:30')->withoutOverlapping(55);

// Hourly at :50, ahead of the quarter-hour briefing ticks: cache today's hourly
// forecast for each athlete with a run still ahead, so Home and the morning
// briefing never wait on Open-Meteo. Demo excluded (notDemo() on the user scan).
// Free HTTP, no LLM; a miss leaves the last copy, or no weather line.
Schedule::command('weather:refresh-forecasts')->hourlyAt(50)->withoutOverlapping(30);

// Saturday 18:00: nudge a user whose weekly streak is live but has no run yet
// this week, while there's still time to save it before Sunday's week-close
// breaks it. Demo excluded (checked inside the command); the streak_reminders
// claim table makes a same-week re-run a no-op, not a second push.
Schedule::command('streak:remind')->weeklyOn(Carbon::SATURDAY, '18:00')->withoutOverlapping(15);

// Sunday 19:00: tell an athlete whose hot easy days this week cost next week a
// quality session which session it is and whether it can be brought back,
// before Monday's plan:regenerate makes it so. Demo excluded (notDemo() on the
// scan); the inbox dedupe key and a cache claim make a re-run a no-op. No LLM.
Schedule::command('plan:lock-next-week')->weeklyOn(Carbon::SUNDAY, '19:00')->withoutOverlapping(15);

// Hourly: settle every closed week not yet settled — mint a rest token every
// 4th streak week, or spend one to forgive a runless week. Each per-user job
// advances a durable cursor and a run only queues athletes still behind or
// marked dirty, so an hour with nobody behind is one query. The weekly profile
// voice, which quotes the streak, waits per athlete for this. No LLM and no
// Strava call.
$alertOnFailure(Schedule::command('streak:settle')->hourly()->withoutOverlapping(20), 'streak:settle');

// Hourly 18:00-21:00 (Asia/Jakarta, the app timezone), ending before the 22:00
// quiet hours: tell an athlete whose goal race is tomorrow that it is tomorrow.
// Demo excluded (notDemo() on the race scan); an atomic claim that records the
// race date in reminded_for_date makes every later tick for the same date a
// no-op, and a rescheduled race is reminded again for its new date. No LLM —
// the copy is templated.
Schedule::command('race:remind')->cron('0 18-21 * * *')->withoutOverlapping(15);

// Hourly 09:00-21:00 (Asia/Jakarta, the app timezone), ending before the 22:00
// quiet hours: the day after a race, ask the athlete how it went. A passed date
// is not participation, so the race stays pending until they confirm a run,
// enter a time or say they did not run. Demo excluded (notDemo() on the race
// scan); an atomic claim that records the race date in outcome_asked_for_date
// makes every later tick for the same date a no-op, so a missed 09:00 is caught
// up later that day. No LLM — the copy is templated.
Schedule::command('race:ask-outcome')->cron('0 9-21 * * *')->withoutOverlapping(15);

// 09:05 daily: settle each time trial from the last week once its day is over.
// A run that passes the trial's gate becomes Test evidence with no question; a
// run that does not gets one ask (inbox + push, quiet hours apply through the
// shared hold, no reminder). Demo excluded (notDemo() on the scan); a settled
// row is never selected again. No LLM, the copy is templated.
Schedule::command('plan:settle-time-trials')->dailyAt('09:05')->withoutOverlapping(15);

// 10:00 daily: tell each athlete whose supported race time improved by at least
// half a VDOT point since the last note, at most once a week. The first run only
// records each athlete's baseline. It checks athletes with a run analysed since
// their last check; Monday's run also checks anyone not checked in the last 7
// days, so a rise that matured over rest weeks is still noted. A new or cancelled
// race goal checks the athlete at once, outside this schedule. Demo excluded (notDemo() on
// the user scan), quiet hours apply through the shared hold, and the copy is
// templated.
Schedule::command('fitness:notify-improvement')->dailyAt('10:00')->withoutOverlapping(30);

// Every 15 minutes: push today's briefing to each athlete at the quarter hour
// their own run history says they usually start. Sends only — a row that is not
// `done` is skipped rather than generated
// (docs/decisions/the-briefing-arrives-when-you-run.md). Idempotent per athlete
// per day through the shared per-(analysis, channel) delivery claim. Demo
// excluded: the shared identity has no outbound channel.
$alertOnFailure(Schedule::command('briefing:morning-push')->everyFifteenMinutes()->withoutOverlapping(14), 'briefing:morning-push');

// Every 15 minutes: queue one job per athlete with a working intervals.icu
// connection, which sends today's workout, updates it in place when today
// changes, or removes it when today stops being a run. The HTTP calls run on
// the queue, so this tick only reads the connection list. Demo excluded
// (notDemo() on the user scan).
$alertOnFailure(Schedule::command('intervals-icu:sync')->everyFifteenMinutes()->withoutOverlapping(14), 'intervals-icu:sync');

// Every 5 minutes: record Horizon's throughput, runtime and wait per queue and
// job for its Metrics tab, trimmed by horizon.metrics.trim_snapshots.
$alertOnFailure(Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping(4), 'horizon:snapshot');

// Every 5 minutes: page once per incident for each entry that is late (a gated
// entry once a whole day or week passes without a success, any other once its
// heartbeat is stale) and send one line when it is back on time.
$alertOnFailure(Schedule::command('schedule:check-late')->everyFiveMinutes()->withoutOverlapping(4), 'schedule:check-late');
