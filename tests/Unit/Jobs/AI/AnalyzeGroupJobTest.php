<?php

declare(strict_types=1);

use App\Exceptions\AI\TransientUpstreamException;
use App\Jobs\AI\AnalyzeActivityJob;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\AI\Analysis;
use App\Models\StoryLine;
use App\Models\User;
use App\Services\AI\AnalysisRowState;
use App\Services\AI\AnalysisService;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\Narrators\PostRunSpeechNarrator;
use App\Services\Ops\MaintainerAlerter;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

it('defaults a missing generation token on a legacy serialized job', function (): void {
    $job = new AnalyzeActivityJob(1, null, 'before-deploy-token');
    unset($job->generationToken);

    $restored = unserialize(serialize($job), ['allowed_classes' => true]);

    expect($restored)->toBeInstanceOf(AnalyzeActivityJob::class);
    assert($restored instanceof AnalyzeActivityJob);
    expect($restored->generationToken)->toBeNull();
});

it('does not run a same-generation duplicate while its rows are Processing', function (): void {
    $activity = Activity::factory()->for(User::factory())->analyzed()->create();
    $token = 'active-generation';

    foreach (AnalyzeActivityJob::groupedTypes() as $type) {
        Analysis::factory()->queued()->create([
            'subject_type' => Activity::class,
            'subject_id' => $activity->id,
            'analysis_type' => $type,
            'discriminator' => null,
            'generation_token' => $token,
            'status' => AnalysisStatus::Processing,
            'attempts' => 1,
        ]);
    }

    $job = new AnalyzeActivityJob($activity->id, null, $token);
    $job->handle(app(AnalysisService::class), app(AnalysisRowState::class));

    $rows = Analysis::query()
        ->where('subject_type', Activity::class)
        ->where('subject_id', $activity->id)
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->every(fn (Analysis $row): bool => $row->status === AnalysisStatus::Processing))->toBeTrue()
        ->and($rows->every(fn (Analysis $row): bool => $row->attempts === 1))->toBeTrue()
        ->and($rows->every(fn (Analysis $row): bool => $row->generation_token === $token))->toBeTrue();
});

it('gives each self-heal round its own queue tries, so a transient outage spends one group attempt per round', function (): void {
    $user = User::factory()->create();
    $activity = Activity::factory()->for($user)->analyzed()->create();
    ActivityDetail::factory()->for($activity)->create();
    StoryLine::factory()->create(['activity_id' => $activity->id, 'user_id' => $user->id, 'kind' => StoryLine::KIND_POST_RUN]);

    $speechMock = Mockery::mock(PostRunSpeechNarrator::class);
    $speechMock->shouldReceive('generate')
        ->times(Analysis::MAX_SELF_HEAL_ATTEMPTS * 3)
        ->andThrow(new TransientUpstreamException('upstream 500'));
    app()->instance(PostRunSpeechNarrator::class, $speechMock);

    $alerter = Mockery::mock(MaintainerAlerter::class);
    $alerter->shouldReceive('deadLettered')->once();
    app()->instance(MaintainerAlerter::class, $alerter);

    $service = app(AnalysisService::class);
    $rowState = app(AnalysisRowState::class);
    $types = AnalyzeActivityJob::groupedTypes();

    $runTry = function (string $token, int $try) use ($activity, $service, $rowState): ArrayObject {
        $released = new ArrayObject();
        $job = new AnalyzeActivityJob($activity->id, null, $token);
        /** @var JobContract&MockInterface $fake */
        $fake = Mockery::mock(JobContract::class);
        $fake->shouldReceive('attempts')->andReturn($try);
        $fake->shouldReceive('release')->andReturnUsing(function (int $delay) use ($released): void {
            $released->append($delay);
        });
        $job->setJob($fake);
        $job->handle($service, $rowState);

        return $released;
    };

    foreach (range(1, Analysis::MAX_SELF_HEAL_ATTEMPTS) as $round) {
        $rows = $rowState->upsertGroupRows(Activity::class, $activity->id, null, $types);
        $token = $rowState->claimGroupForDispatch(Activity::class, $activity->id, null, $types, $rows, invalidate: false);
        assert($token !== null);

        foreach ([1, 2] as $try) {
            expect($runTry($token, $try)->count())->toBe(1);
        }

        expect(fn () => $runTry($token, 3))->toThrow(TransientUpstreamException::class);

        $speech = Analysis::query()->where('subject_id', $activity->id)->sole();
        expect($speech->attempts)->toBe($round)
            ->and($speech->status)->toBe(AnalysisStatus::Failed);
    }

    expect(Analysis::query()->deadLettered()->where('subject_id', $activity->id)->exists())->toBeTrue();
});
