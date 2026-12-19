<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\AI\Analysis;
use App\Models\AI\TokenUsage;
use App\Models\IntervalsIcuConnection;
use App\Models\PlanAdaptation;
use App\Models\RunCard;
use App\Models\Season;
use App\Models\StravaConnection;
use App\Enums\StravaGrantEventType;
use App\Models\StravaGrantToken;
use App\Models\User;
use App\Models\WeeklySnapshot;
use App\Services\AI\AnalysisType;
use App\Services\Strava\StravaGrantLedger;
use App\Services\User\UserEraser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake([
        'https://www.strava.com/oauth/token' => Http::response([
            'access_token' => 'fresh-access',
            'refresh_token' => 'fresh-refresh',
            'expires_at' => Carbon::now()->addHours(6)->timestamp,
        ]),
        'https://www.strava.com/oauth/deauthorize' => Http::response(['access_token' => 'revoked-token']),
    ]);
});

function mirrorGrant(StravaConnection $connection): void
{
    app(StravaGrantLedger::class)->recordGrant(
        $connection->strava_athlete_id,
        $connection->user_id,
        $connection->credential_version,
        $connection->refresh_token,
        StravaGrantEventType::Granted,
    );
}

/**
 * One ai_analyses row for every subject shape the table carries, so a change to
 * the subject list cannot silently start leaking one of them.
 */
function analysesForEverySubjectShape(User $user): void
{
    $activity = Activity::factory()->for($user)->analyzed()->create();
    $card = RunCard::factory()->create(['activity_id' => $activity->id]);
    $snapshot = WeeklySnapshot::factory()->for($user)->create();
    $season = Season::factory()->for($user)->create();
    $adaptation = PlanAdaptation::factory()->for($user)->create();

    foreach ([
        [Activity::class, $activity->id, AnalysisType::PostRunSpeech],
        [RunCard::class, $card->id, AnalysisType::BriefingMascotVoice],
        [WeeklySnapshot::class, $snapshot->id, AnalysisType::WeeklyRecap],
        [AnalysisType::BRIEFING_SUBJECT_TYPE, $user->id, AnalysisType::BriefingMascotVoice],
        ['daily_greeting_user_day', $user->id, AnalysisType::BriefingMascotVoice],
        ['trend_caption_user_day', $user->id, AnalysisType::BriefingMascotVoice],
        ['persona_summary_user', $user->id, AnalysisType::BriefingMascotVoice],
        [AnalysisType::PROFILE_VOICE_SUBJECT_TYPE, $user->id, AnalysisType::ProfileVoice],
        [AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE, $user->id, AnalysisType::MonthlyRecap],
        [AnalysisType::TREND_READ_SUBJECT_TYPE, $user->id, AnalysisType::TrendRead],
        [AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE, $user->id, AnalysisType::PlanClampVoice],
        [Season::class, $season->id, AnalysisType::BriefingMascotVoice],
        [PlanAdaptation::class, $adaptation->id, AnalysisType::BriefingMascotVoice],
    ] as [$subjectType, $subjectId, $type]) {
        Analysis::factory()->done('x')->create([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'analysis_type' => $type,
            'discriminator' => match ($type) {
                AnalysisType::MonthlyRecap => '2026-05',
                AnalysisType::TrendRead => 'arc',
                default => null,
            },
        ]);
    }
}

function pushEndpointFor(User $user, string $endpoint): void
{
    DB::table('push_subscriptions')->insert([
        'subscribable_type' => $user->getMorphClass(),
        'subscribable_id' => $user->id,
        'endpoint' => $endpoint,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('removes every ai_analyses subject shape the table can hold', function (): void {
    $user = User::factory()->create();
    analysesForEverySubjectShape($user);
    expect(Analysis::query()->count())->toBe(13);

    app(UserEraser::class)->erase($user);

    expect(Analysis::query()->count())->toBe(0)
        ->and(User::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('removes the push endpoints nothing else would', function (): void {
    $user = User::factory()->create();
    pushEndpointFor($user, 'https://push.example.test/a');
    pushEndpointFor($user, 'https://push.example.test/b');

    app(UserEraser::class)->erase($user);

    expect(DB::table('push_subscriptions')->count())->toBe(0);
});

it('counts the orphans it would remove without removing them', function (): void {
    $user = User::factory()->create();
    analysesForEverySubjectShape($user);
    pushEndpointFor($user, 'https://push.example.test/a');

    $counts = app(UserEraser::class)->orphanCounts($user);

    expect($counts)->toBe(['ai_analyses' => 13, 'push_subscriptions' => 1])
        // Read-only: a preview must not delete what it is previewing.
        ->and(Analysis::query()->count())->toBe(13)
        ->and(User::query()->whereKey($user->id)->exists())->toBeTrue();
});

it('reaches a retired-type row the KnownAnalysisTypeScope hides from default queries', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    DB::table('ai_analyses')->insert([
        'subject_type' => Activity::class,
        'subject_id' => $activity->id,
        'analysis_type' => 'run_insight_technical',
        'discriminator' => null,
        'status' => 'done',
        'content' => '{}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(app(UserEraser::class)->orphanCounts($user)['ai_analyses'])->toBe(1);

    app(UserEraser::class)->erase($user);

    expect(DB::table('ai_analyses')->where('subject_id', $activity->id)->count())->toBe(0);
});

it('leaves another user narration and endpoints alone', function (): void {
    $user = User::factory()->create();
    $bystander = User::factory()->create();
    analysesForEverySubjectShape($user);
    analysesForEverySubjectShape($bystander);
    pushEndpointFor($bystander, 'https://push.example.test/bystander');

    app(UserEraser::class)->erase($user);

    expect(Analysis::query()->count())->toBe(13)
        ->and(DB::table('push_subscriptions')->count())->toBe(1)
        ->and(User::query()->whereKey($bystander->id)->exists())->toBeTrue();
});

it('stamps the name and Strava id onto cost history before the account goes', function (): void {
    $user = User::factory()->create(['name' => 'Mantan Pelari']);
    StravaConnection::factory()->for($user)->create(['strava_athlete_id' => 424242]);
    TokenUsage::query()->create([
        'user_id' => $user->id,
        'kind' => 'briefing',
        'prompt_tokens' => 10,
        'completion_tokens' => 5,
        'total_tokens' => 15,
    ]);

    app(UserEraser::class)->erase($user);

    $row = TokenUsage::query()->where('user_id', $user->id)->sole();
    expect($row->user_name)->toBe('Mantan Pelari')
        ->and($row->strava_athlete_id)->toBe(424242);
});

it('stamps a null Strava id for an account that never connected one', function (): void {
    $user = User::factory()->create(['name' => 'Not connected']);
    TokenUsage::query()->create([
        'user_id' => $user->id,
        'kind' => 'briefing',
        'prompt_tokens' => 1,
        'completion_tokens' => 1,
        'total_tokens' => 2,
    ]);

    app(UserEraser::class)->erase($user);

    $row = TokenUsage::query()->where('user_id', $user->id)->sole();
    expect($row->user_name)->toBe('Not connected')
        ->and($row->strava_athlete_id)->toBeNull();
});

it('leaves another user cost history unstamped', function (): void {
    $user = User::factory()->create();
    $bystander = User::factory()->create(['name' => 'Still Running']);
    TokenUsage::query()->create([
        'user_id' => $bystander->id,
        'kind' => 'briefing',
        'prompt_tokens' => 1,
        'completion_tokens' => 1,
        'total_tokens' => 2,
    ]);

    app(UserEraser::class)->erase($user);

    expect(TokenUsage::query()->where('user_id', $bystander->id)->sole()->user_name)->toBeNull();
});

it('refreshes the mirrored token before releasing the deleted account grant', function (): void {
    $user = User::factory()->create();
    $connection = StravaConnection::factory()->for($user)->create([
        'access_token' => 'live-access',
        'refresh_token' => 'live-refresh',
        'token_expires_at' => Carbon::now()->addHours(5),
    ]);
    mirrorGrant($connection);

    app(UserEraser::class)->erase($user);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.strava.com/oauth/deauthorize'
        && $request['access_token'] === 'fresh-access');
    expect(StravaGrantToken::query()->where('strava_athlete_id', $connection->strava_athlete_id)->exists())->toBeFalse();
});

it('deletes the account anyway when Strava refuses the deauthorize', function (): void {
    Http::fake([
        'https://www.strava.com/oauth/token' => Http::response([
            'access_token' => 'fresh-access',
            'refresh_token' => 'fresh-refresh',
            'expires_at' => Carbon::now()->addHours(6)->timestamp,
        ]),
        'https://www.strava.com/oauth/deauthorize' => fn () => throw new ConnectionException('Strava unreachable'),
    ]);

    $user = User::factory()->create();
    $connection = StravaConnection::factory()->for($user)->create([
        'token_expires_at' => Carbon::now()->addHours(5),
    ]);
    mirrorGrant($connection);

    app(UserEraser::class)->erase($user);

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and(StravaGrantToken::query()->where('strava_athlete_id', $connection->strava_athlete_id)->sole()->refresh_token)->toBe('fresh-refresh')
        ->and(StravaGrantToken::query()->where('strava_athlete_id', $connection->strava_athlete_id)->sole()->user_id)->toBe($user->id);
});

it('skips the deauthorize for a connection Strava has already revoked', function (): void {
    $user = User::factory()->create();
    StravaConnection::factory()->for($user)->create([
        'token_expires_at' => Carbon::now()->addHours(5),
        'revoked_at' => Carbon::now()->subDay(),
    ]);

    app(UserEraser::class)->erase($user);

    Http::assertNothingSent();
});

it('sends nothing for an account that never connected Strava', function (): void {
    app(UserEraser::class)->erase(User::factory()->create());

    Http::assertNothingSent();
});

it("removes today's intervals.icu workout before the account goes", function (): void {
    $user = User::factory()->create();
    IntervalsIcuConnection::factory()->for($user)->create(['athlete_id' => 'i42', 'synced_on' => now()->toDateString(), 'event_id' => '501']);
    Http::fake(['intervals.icu/*' => Http::response()]);

    app(UserEraser::class)->erase($user);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://intervals.icu/api/v1/athlete/i42/events/501');
    expect(User::query()->whereKey($user->id)->exists())->toBeFalse();
});

it('erases the account even when intervals.icu cannot remove the workout', function (int $status): void {
    $user = User::factory()->create();
    IntervalsIcuConnection::factory()->for($user)->create(['synced_on' => now()->toDateString(), 'event_id' => '501']);
    Http::fake(['intervals.icu/*' => Http::response('', $status)]);

    app(UserEraser::class)->erase($user);

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and(IntervalsIcuConnection::query()->count())->toBe(0);
})->with([401, 503]);

it('calls nothing on intervals.icu for a user without a working connection', function (): void {
    $withBroken = User::factory()->create();
    IntervalsIcuConnection::factory()->for($withBroken)->broken()->create(['synced_on' => now()->toDateString(), 'event_id' => '501']);
    $without = User::factory()->create();
    Http::fake(['intervals.icu/*' => Http::response()]);

    app(UserEraser::class)->erase($withBroken);
    app(UserEraser::class)->erase($without);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'intervals.icu'));
});
