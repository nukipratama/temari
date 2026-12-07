<?php

declare(strict_types=1);

use App\Actions\AI\RecentlyActiveUsers;
use App\Jobs\Strava\SyncActivitiesJob;
use App\Models\Activity;
use App\Models\AI\Analysis;
use App\Models\Analytics\DevtoolsAction;
use App\Models\User;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\CeilingOverride;
use App\Services\Devtools\AthleteNarrationReport;
use App\Services\Devtools\ReArmNarrationAction;
use App\Services\Devtools\ReplayNarrationAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'devtools.password' => 'secret',
        'llm.replay_daily_cap' => 0.50,
    ]);
    $this->withHeaders(['Authorization' => 'Basic '.base64_encode('devtools:secret')]);
});

/** @param  array<string, mixed>  $attributes */
function narrationAthlete(array $attributes = []): User
{
    return User::factory()->create($attributes);
}

/** @param  array<string, mixed>  $attributes */
function narrationBlock(User $user, AnalysisType $type = AnalysisType::TrendRead, array $attributes = []): Analysis
{
    return Analysis::factory()->create([
        'subject_type' => 'briefing_user_day',
        'subject_id' => $user->id,
        'analysis_type' => $type,
        // TrendRead's discriminator is a closed set (just 'arc');
        // the factory's default date-shaped value would be hidden by
        // KnownAnalysisTypeScope for this one type.
        ...($type === AnalysisType::TrendRead ? ['discriminator' => 'arc'] : []),
        ...$attributes,
    ]);
}

function athletePath(User $user, string $suffix = ''): string
{
    return "/devtools/narration/athletes/{$user->id}{$suffix}";
}

describe('show', function (): void {
    it('renders the athlete page with the header, narrations and the replay budget', function (): void {
        $user = narrationAthlete();
        narrationBlock($user, AnalysisType::TrendRead, [
            'status' => AnalysisStatus::Done,
            'content' => 'a read of the trend',
        ]);

        $this->get(athletePath($user))
            ->assertSuccessful()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->component('Narration/Athlete')
                    ->where('tab', 'narrations')
                    ->where('header.athlete.id', $user->id)
                    ->where('narrations.0.content', 'a read of the trend')
                    ->where('replayBudget.cap', 0.5)
                    ->where('replayBudget.cap_reached', false)
                    ->has('costByKind')
                    ->has('attention.failed')
                    ->has('audit')
                    ->etc(),
            );
    });

    it('carries the athlete\'s last open and the away flag the scheduler\'s own window decides', function (array $attributes, bool $away): void {
        Carbon::setTestNow('2026-09-30 10:00:00');
        $user = narrationAthlete($attributes);

        $this->get(athletePath($user))
            ->assertSuccessful()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->where('header.athlete.last_seen_at', $user->last_seen_at?->toIso8601String())
                    ->where('header.athlete.away', $away)
                    ->where('header.athlete.away', ! $user->is_demo && ! app(RecentlyActiveUsers::class)->includes($user))
                    ->etc(),
            );
    })->with([
        'active' => [['last_seen_at' => '2026-09-27 08:00:00'], false],
        'away' => [['last_seen_at' => '2026-09-01 08:00:00'], true],
        'never seen' => [['last_seen_at' => null], true],
        'demo' => [['is_demo' => true, 'last_seen_at' => null], false],
    ]);

    it('404s on an athlete that does not exist', function (): void {
        $this->get('/devtools/narration/athletes/999999')->assertNotFound();
    });

    it('challenges a request without the devtools password in production', function (): void {
        $user = narrationAthlete();
        app()->detectEnvironment(fn (): string => 'production');

        $this->withHeaders(['Authorization' => ''])
            ->get(athletePath($user))
            ->assertUnauthorized();
    });

    it('hands the kind and status filters to the narration list', function (): void {
        $user = narrationAthlete();
        $this->mock(AthleteNarrationReport::class, function (MockInterface $report) use ($user): void {
            $report->shouldReceive('narrations')
                ->once()
                ->with($user->id, AnalysisType::TrendRead, AnalysisStatus::Done, null)
                ->andReturn(['rows' => [], 'next_cursor' => null]);
            $report->shouldReceive('header', 'costByKind', 'attention', 'audit')->andReturn([]);
            $report->shouldReceive('activeOverride')->andReturnNull();
        });

        $this->get(athletePath($user, '?kind=trend_read&status=done&tab=cost'))
            ->assertSuccessful()
            ->assertInertia(
                fn (AssertableInertia $page) => $page
                    ->where('tab', 'cost')
                    ->where('filters.kind', 'trend_read')
                    ->where('filters.status', 'done')
                    ->etc(),
            );
    });

    it('rejects an unknown kind, status or tab', function (): void {
        $user = narrationAthlete();

        $this->get(athletePath($user, '?kind=nope'))->assertSessionHasErrors('kind');
        $this->get(athletePath($user, '?status=nope'))->assertSessionHasErrors('status');
        $this->get(athletePath($user, '?tab=nope'))->assertSessionHasErrors('tab');
    });
});

describe('actions', function (): void {
    it('retries every failed block and records the action', function (): void {
        $user = narrationAthlete();
        narrationBlock($user, AnalysisType::TrendRead, ['status' => AnalysisStatus::Failed, 'attempts' => 1]);
        $this->mock(AnalysisService::class)->shouldReceive('request')->once();

        $this->from(athletePath($user))
            ->post(athletePath($user, '/retry-failed'))
            ->assertRedirect(athletePath($user))
            ->assertSessionHas('info');

        $action = DevtoolsAction::query()->sole();
        expect($action->action)->toBe('narration.retry_failed')
            ->and($action->user_id)->toBe($user->id)
            ->and($action->payload)->toBe(['blocks' => 1]);
    });

    it('re-arms the dead-lettered blocks and records the action', function (): void {
        $user = narrationAthlete();
        $this->mock(ReArmNarrationAction::class)->shouldReceive('reArmDeadLettered')->once()->with($user->id)->andReturn(1);

        $this->post(athletePath($user, '/re-arm'))->assertRedirect();

        expect(DevtoolsAction::query()->sole()->payload)->toBe(['blocks' => 1]);
    });

    it('queues a Strava sync for the athlete', function (): void {
        Bus::fake();
        $user = narrationAthlete();

        $this->post(athletePath($user, '/resync'))->assertRedirect();

        Bus::assertDispatched(fn (SyncActivitiesJob $job): bool => $job->userId === $user->id && $job->stravaActivityId === null);
        expect(DevtoolsAction::query()->sole()->action)->toBe('narration.resync');
    });

    it('sets and clears a today-only ceiling override', function (): void {
        $user = narrationAthlete();
        $override = app(CeilingOverride::class);

        $this->post(athletePath($user, '/ceiling'), ['ceiling' => 3.5])->assertRedirect();
        expect($override->get($user->id))->toBe(3.5);

        $this->post(athletePath($user, '/ceiling/clear'))->assertRedirect();
        expect($override->get($user->id))->toBeNull();

        expect(DevtoolsAction::query()->pluck('action')->all())->toBe([
            'narration.ceiling_override',
            'narration.ceiling_clear',
        ]);
    });

    it('rejects a ceiling that is not a positive number', function (): void {
        $user = narrationAthlete();

        $this->post(athletePath($user, '/ceiling'), ['ceiling' => -1])->assertSessionHasErrors('ceiling');
        $this->post(athletePath($user, '/ceiling'), [])->assertSessionHasErrors('ceiling');
    });
});

describe('replay', function (): void {
    it('replays a block with the replay origin and records it', function (): void {
        $user = narrationAthlete();
        $block = narrationBlock($user, AnalysisType::TrendRead, [
            'status' => AnalysisStatus::Done,
            'content' => 'the flagged one',
        ]);

        $service = $this->mock(AnalysisService::class);
        $service->shouldReceive('request')->once();

        $this->post(athletePath($user, '/replay'), ['analysis_id' => $block->id])
            ->assertRedirect()
            ->assertSessionHas('info');

        expect(DevtoolsAction::query()->sole()->payload)
            ->toMatchArray(['analysis_id' => $block->id, 'kind' => 'trend_read']);
    });

    it('refuses the replay once the daily replay cap is reached', function (): void {
        $user = narrationAthlete();
        $block = narrationBlock($user, AnalysisType::TrendRead, ['status' => AnalysisStatus::Done, 'content' => 'x']);
        $replay = $this->mock(ReplayNarrationAction::class);
        $replay->shouldReceive('capReached')->andReturnTrue();
        $replay->shouldNotReceive('replay');

        $this->post(athletePath($user, '/replay'), ['analysis_id' => $block->id])
            ->assertRedirect()
            ->assertSessionHas('info', fn (string $message): bool => str_contains($message, 'refused'));

        expect(DevtoolsAction::query()->count())->toBe(0);
    });

    it('404s on a run insight block, which is no longer narrated', function (): void {
        $user = narrationAthlete();
        $activity = Activity::factory()->for($user)->create();
        $block = narrationBlock($user, AnalysisType::RunInsight, [
            'subject_type' => Activity::class,
            'subject_id' => $activity->id,
            'discriminator' => null,
            'status' => AnalysisStatus::Done,
            'content' => '[]',
        ]);
        $this->mock(AnalysisService::class)->shouldNotReceive('request');

        $this->post(athletePath($user, '/replay'), ['analysis_id' => $block->id])->assertNotFound();

        expect(DevtoolsAction::query()->count())->toBe(0);
    });

    it('404s on a plan clamp voice block, whose line is built on read', function (): void {
        $user = narrationAthlete();
        $block = narrationBlock($user, AnalysisType::PlanClampVoice, [
            'subject_type' => AnalysisType::PLAN_CLAMP_VOICE_SUBJECT_TYPE,
            'discriminator' => '2026-12-01',
            'status' => AnalysisStatus::Done,
            'content' => 'easy today, replacing tempo because you already ran today.',
        ]);

        $this->post(athletePath($user, '/replay'), ['analysis_id' => $block->id])->assertNotFound();

        expect(DevtoolsAction::query()->count())->toBe(0);
    });

    it('404s on a block that belongs to another athlete', function (): void {
        $user = narrationAthlete();
        $block = narrationBlock(narrationAthlete(), AnalysisType::TrendRead);

        $this->post(athletePath($user, '/replay'), ['analysis_id' => $block->id])->assertNotFound();
    });
});
