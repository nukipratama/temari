<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Api\AnalysisController;
use App\Http\Controllers\Api\RunQuestionController;
use App\Http\Controllers\Api\NotificationReadAllController;
use App\Http\Controllers\Api\NotificationReadController;
use App\Http\Controllers\Api\RecordStampController;
use App\Http\Controllers\Auth\DemoAuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\StravaAuthController;
use App\Http\Controllers\ClientErrorController;
use App\Http\Controllers\DevtoolsDesignController;
use App\Http\Controllers\DevtoolsFeedbackController;
use App\Http\Controllers\DevtoolsIndexController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\IntervalsIcu\IntervalsIcuConnectionController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\NarrationAthleteController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\NotificationTestController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PlanOverrideController;
use App\Http\Controllers\RecommendationViewController;
use App\Http\Controllers\PerceivedEffortController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RecordsController;
use App\Http\Controllers\RaceController;
use App\Http\Controllers\RaceKeptController;
use App\Http\Controllers\RaceOutcomeController;
use App\Http\Controllers\RacePacingController;
use App\Http\Controllers\RootController;
use App\Http\Controllers\RunController;
use App\Http\Controllers\RunnerZonesController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\Strava\StravaWebhookController;
use App\Http\Controllers\Strava\SyncController;
use App\Http\Controllers\Telegram\TelegramConnectionController;
use App\Http\Controllers\Telegram\TelegramWebhookController;
use App\Http\Controllers\WebPush\PushSubscriptionController;
use App\Http\Controllers\NarrationOverviewController;
use App\Http\Controllers\TimeTrialAnswerController;
use App\Http\Controllers\TrialPacingController;
use App\Http\Controllers\TrainingPreferencesController;
use App\Http\Controllers\TrendsController;
use App\Support\LegalDocuments;
use Illuminate\Support\Facades\Route;

// Strava push subscription. Called by Strava with no session — gated by the
// secret callback token in the path, the shared verify token (handshake) and the
// subscription id (events), so it lives outside the auth middleware group.
Route::get('/strava/webhook/{token}', [StravaWebhookController::class, 'verify'])
    ->middleware('throttle:60,1,strava-webhook')
    ->name('strava.webhook.verify');
// IP rate-limited like the other public POSTs to blunt amplification. 60/min is
// well above Strava's real delivery rate (one event per activity) while still
// throttling a flood.
Route::post('/strava/webhook/{token}', [StravaWebhookController::class, 'handle'])
    ->middleware('throttle:60,1,strava-webhook')
    ->name('strava.webhook.handle');

// Telegram bot webhook. Called by Telegram unauthenticated — gated by the secret
// token echoed in the X-Telegram-Bot-Api-Secret-Token header. IP rate-limited
// like the other public POSTs.
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle'])
    ->middleware('throttle:60,1,telegram-webhook')
    ->name('telegram.webhook.handle');

// Client-side error sink. Unauthenticated so it captures errors on guest pages
// (e.g. /login) too; CSRF-exempt + IP rate-limited (low-risk telemetry).
Route::post('/client-errors', ClientErrorController::class)
    ->middleware('throttle:client-errors')
    ->name('client-errors');

// Public and unauthenticated on purpose: someone deciding whether to connect
// their Strava has to be able to read these before there is an account.
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::permanentRedirect('/ai-use', '/privacy#'.LegalDocuments::NOTES_SECTION_ID)->name('legal.ai-use');
Route::get('/training-disclaimer', [LegalController::class, 'trainingDisclaimer'])->name('legal.training-disclaimer');

Route::get('/', RootController::class)->middleware('onboarded')->name('dashboard');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    // Throttled like the other public POSTs to blunt session-creation spam; it
    // only ever logs in as the shared sandboxed demo user, so the cap is generous.
    Route::post('/auth/demo', [DemoAuthController::class, 'login'])
        ->middleware('throttle:10,1,demo-login')
        ->name('auth.demo');
});

// Strava OAuth is reachable by guests (first connect) AND authenticated users
// (reconnect to grant a newly added scope), so these stay out of the `guest`
// group. Throttled per IP: this is the account-creation path, open to anyone,
// and the callback spends a Strava token exchange before any session exists to
// key a limit by.
Route::middleware('throttle:strava-oauth')->group(function (): void {
    Route::get('/auth/strava/redirect', [StravaAuthController::class, 'redirect'])->name('auth.strava.redirect');
    Route::get('/auth/strava/callback', [StravaAuthController::class, 'callback'])->name('auth.strava.callback');
});

Route::middleware(['auth'])->group(function (): void {
    // Reachable regardless of onboarding status: the wizard itself, and
    // logout (a user stuck mid-wizard must still be able to sign out).
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->middleware(['throttle:10,1,plan-regenerate', 'block-demo-writes'])->name('onboarding.store');

    Route::post('/logout', [StravaAuthController::class, 'logout'])
        ->name('auth.logout');
});

Route::middleware(['auth', 'onboarded'])->group(function (): void {
    // Conditional GET on run detail: the same URL is genuinely revisited (deep
    // links back into a past run) and its payload is the largest still served
    // eagerly. /history carried it too until its run list, calendar grid and
    // recaps moved behind Inertia::defer() — the volatile bytes now arrive in an
    // untagged partial, leaving the alias to guard a 1.3 KB shell.
    // /history absorbs the former /activities (list) and /calendar pages behind
    // ?view=list|calendar (default list) — see HistoryController's docblock.
    Route::get('/history', [HistoryController::class, 'index'])
        ->name('history');
    Route::get('/activities/{activity}', [RunController::class, 'show'])
        ->middleware('inertia-etag')
        ->name('activities.show');
    Route::patch('/activities/{activity}/effort', [PerceivedEffortController::class, 'update'])
        ->middleware(['throttle:30,1,effort', 'block-demo-writes'])
        ->name('activities.effort.update');
    Route::delete('/activities/{activity}/effort', [PerceivedEffortController::class, 'destroy'])
        ->middleware(['throttle:30,1,effort', 'block-demo-writes'])
        ->name('activities.effort.destroy');

    Route::get('/trends', TrendsController::class)->name('trends');

    Route::get('/race', [RaceController::class, 'index'])->name('race');
    Route::post('/race', [RaceController::class, 'store'])->middleware(['throttle:10,1,plan-regenerate', 'block-demo-writes'])->name('race.store');
    Route::delete('/race', [RaceController::class, 'destroy'])->middleware(['throttle:10,1,plan-regenerate', 'block-demo-writes'])->name('race.destroy');
    Route::post('/race/{race}/outcome', [RaceOutcomeController::class, 'store'])
        ->middleware(['throttle:20,1,race-outcome', 'block-demo-writes'])
        ->whereNumber('race')
        ->name('race.outcome.store');
    Route::post('/race/{race}/kept', [RaceKeptController::class, 'store'])
        ->middleware(['throttle:20,1,race-kept', 'block-demo-writes'])
        ->whereNumber('race')
        ->name('race.kept.store');
    Route::patch('/race/{race}/pacing', [RacePacingController::class, 'update'])
        ->middleware(['throttle:20,1,plan-edit', 'block-demo-writes'])
        ->whereNumber('race')
        ->name('race.pacing.update');

    Route::get('/plan', [PlanController::class, 'index'])->name('plan');
    Route::get('/plan/days/{date}/recommendation', [PlanController::class, 'recommendation'])
        ->middleware('throttle:120,1,recommendations-token')
        ->name('plan.days.recommendation');
    Route::post('/plan/recommendations/shown', RecommendationViewController::class)
        ->middleware(['throttle:120,1,recommendations-shown', 'block-demo-writes'])
        ->name('plan.recommendations.shown');
    Route::post('/plan/regenerate', [PlanController::class, 'regenerate'])->middleware(['throttle:10,1,plan-regenerate', 'block-demo-writes'])->name('plan.regenerate');
    Route::patch('/plan/sessions/{plannedSession}', [PlanController::class, 'update'])
        ->middleware(['throttle:20,1,plan-edit', 'block-demo-writes'])
        ->name('plan.sessions.update');
    Route::post('/plan/sessions/{plannedSession}/override', [PlanOverrideController::class, 'store'])
        ->middleware(['throttle:20,1,plan-edit', 'block-demo-writes'])
        ->whereNumber('plannedSession')
        ->name('plan.sessions.override.store');
    Route::delete('/plan/sessions/{plannedSession}/override', [PlanOverrideController::class, 'destroy'])
        ->middleware(['throttle:20,1,plan-edit', 'block-demo-writes'])
        ->whereNumber('plannedSession')
        ->name('plan.sessions.override.destroy');
    Route::patch('/plan/sessions/{plannedSession}/pacing', [TrialPacingController::class, 'update'])
        ->middleware(['throttle:20,1,plan-edit', 'block-demo-writes'])
        ->whereNumber('plannedSession')
        ->name('plan.sessions.pacing.update');
    Route::post('/plan/time-trials/{plannedSession}', TimeTrialAnswerController::class)
        ->middleware(['throttle:20,1,time-trial', 'block-demo-writes'])
        ->whereNumber('plannedSession')
        ->name('plan.time-trials.answer');
    Route::get('/inbox', InboxController::class)->name('inbox');

    // "This is wrong" on a plan day or a narration. The block-demo-writes
    // guard is behaviourally generic (it blocks any demo mutation), so it also
    // keeps the shared sandbox from filling the table with visitor noise.
    Route::post('/feedback', FeedbackController::class)
        ->middleware(['throttle:10,1,feedback', 'block-demo-writes'])
        ->name('feedback.store');

    Route::get('/profile', ProfileController::class)->name('profile');
    Route::get('/records', [RecordsController::class, 'index'])->name('records.index');
    Route::get('/records/{category}', [RecordsController::class, 'show'])->name('records.show');

    // The demo account is read-only: block-demo-writes is on every mutating route a
    // demo session can reach, bar logout, account deletion (refused in its controller),
    // and the analysis trigger and run questions (answered rule-based without billing).
    Route::patch('/profile/notifications', NotificationPreferenceController::class)->middleware('block-demo-writes')->name('notifications.preferences.update');
    Route::delete('/profile/telegram', [TelegramConnectionController::class, 'destroy'])->middleware('block-demo-writes')->name('telegram.disconnect');
    Route::post('/profile/notifications/test', NotificationTestController::class)->middleware(['throttle:6,1,notification-test', 'block-demo-writes'])->name('notifications.test');

    // Browser push subscription, managed via fetch from the installed PWA. Allow-listed
    // by name in EnsureOnboarded so the wizard's last step can subscribe before the
    // `onboarded` gate would otherwise redirect it. The block-demo-writes guard is
    // behaviourally generic (it blocks any demo mutation); the throttle caps abuse of
    // the push send path a subscription feeds.
    Route::post('/profile/push', [PushSubscriptionController::class, 'store'])->middleware(['throttle:6,1,push-subscription', 'block-demo-writes'])->name('push.subscribe');
    Route::delete('/profile/push', [PushSubscriptionController::class, 'destroy'])->middleware(['throttle:6,1,push-subscription', 'block-demo-writes'])->name('push.unsubscribe');
    Route::post('/profile/push/seen', [PushSubscriptionController::class, 'seen'])->middleware(['throttle:6,1,push-seen', 'block-demo-writes'])->name('push.seen');

    Route::get('/settings', SettingsController::class)->name('settings');

    Route::delete('/account', [AccountController::class, 'destroy'])->name('account.destroy');

    Route::patch('/settings/zones', [RunnerZonesController::class, 'update'])->middleware('block-demo-writes')->name('settings.zones.update');
    Route::delete('/settings/zones', [RunnerZonesController::class, 'resetToDefault'])->middleware('block-demo-writes')->name('settings.zones.reset');
    Route::post('/settings/zones/resync-strava', [RunnerZonesController::class, 'resyncFromStrava'])->middleware(['throttle:strava-sync', 'block-demo-writes'])->name('settings.zones.resync');
    Route::patch('/settings/training-preferences', [TrainingPreferencesController::class, 'update'])->middleware(['throttle:10,1,plan-regenerate', 'block-demo-writes'])->name('settings.training-preferences.update');
    Route::post('/settings/intervals-icu', [IntervalsIcuConnectionController::class, 'store'])->middleware(['throttle:6,1,intervals-icu-connect', 'block-demo-writes'])->name('intervals-icu.connect');
    Route::delete('/settings/intervals-icu', [IntervalsIcuConnectionController::class, 'destroy'])->middleware('block-demo-writes')->name('intervals-icu.disconnect');

    Route::post('/strava/sync', SyncController::class)
        ->middleware(['throttle:strava-sync', 'block-demo-writes'])
        ->name('strava.sync');

    Route::post('/api/notifications/{notification}/read', NotificationReadController::class)
        ->whereNumber('notification')
        ->middleware('block-demo-writes')
        ->name('api.notifications.read');

    Route::post('/api/notifications/read-all', NotificationReadAllController::class)
        ->middleware('block-demo-writes')
        ->name('api.notifications.read-all');

    Route::post('/api/record-stamps', RecordStampController::class)
        ->middleware('block-demo-writes')
        ->name('api.record-stamps.store');

    Route::get('/api/analyses/{type}/{subjectId}', [AnalysisController::class, 'show'])
        ->whereNumber('subjectId')
        ->name('api.analyses.show');
    Route::post('/api/analyses/{type}/{subjectId}/trigger', [AnalysisController::class, 'trigger'])
        ->whereNumber('subjectId')
        ->middleware('throttle:analysis-trigger')
        ->name('api.analyses.trigger');

    Route::get('/api/activities/{activity}/questions', [RunQuestionController::class, 'index'])
        ->whereNumber('activity')
        ->name('api.activities.questions.index');
    Route::post('/api/activities/{activity}/questions', [RunQuestionController::class, 'store'])
        ->whereNumber('activity')
        ->middleware('throttle:run-question')
        ->name('api.activities.questions.store');

});

// Gated outside the local environment by HTTP Basic Auth against a shared devtools
// password, independent of any Strava session — see EnsureDevtoolsAccess. Throttled like the other
// public POSTs (60/min/IP) so a wrong password can't be broute-forced at
// line speed; generous enough to not trip Pulse's live-polling requests.
Route::middleware(['throttle:60,1,devtools', 'devtools'])->group(function (): void {
    Route::get('/devtools', DevtoolsIndexController::class)->name('devtools.index');
    Route::get('/devtools/design', DevtoolsDesignController::class)->name('devtools.design');
    Route::get('/devtools/feedback', DevtoolsFeedbackController::class)->name('devtools.feedback');
    Route::get('/devtools/narration', [NarrationOverviewController::class, 'show'])->name('devtools.narration');
    Route::post('/devtools/narration/recover', [NarrationOverviewController::class, 'recover'])->name('devtools.narration.recover');

    Route::prefix('/devtools/narration/athletes/{userId}')->whereNumber('userId')->group(function (): void {
        Route::get('/', [NarrationAthleteController::class, 'show'])->name('devtools.narration.athlete');
        Route::post('/retry-failed', [NarrationAthleteController::class, 'retryFailed'])
            ->name('devtools.narration.retry-failed');
        Route::post('/re-arm', [NarrationAthleteController::class, 'reArm'])
            ->name('devtools.narration.athlete.re-arm');
        Route::post('/resync', [NarrationAthleteController::class, 'resync'])
            ->name('devtools.narration.athlete.resync');
        Route::post('/ceiling', [NarrationAthleteController::class, 'setCeiling'])
            ->name('devtools.narration.athlete.ceiling');
        Route::post('/ceiling/clear', [NarrationAthleteController::class, 'clearCeiling'])
            ->name('devtools.narration.athlete.ceiling-clear');
        Route::post('/replay', [NarrationAthleteController::class, 'replay'])
            ->name('devtools.narration.athlete.replay');
    });

    // The old path kept its bookmarks and any linked dashboard; the page moved.
    Route::permanentRedirect('/devtools/ai-usage', '/devtools/narration');
});
