<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

function workflowStepScript(string $workflow, string $job, string $step): string
{
    $steps = collect(arrayOf(data_get(Yaml::parseFile(base_path(".github/workflows/{$workflow}")), "jobs.{$job}.steps")));
    $run = data_get($steps->firstWhere('name', $step), 'run');

    return is_string($run) ? $run : throw new InvalidArgumentException("Step '{$step}' has no run script.");
}

/**
 * Runs release-deploy.yml's own rollback and failure-note steps against a fake docker.
 *
 * @param  array<string, string>  $env
 * @return array{note: string, calls: string, summary: string}
 */
function failDeploy(array $env, bool $healthy = true, bool $hasPrevious = true, bool $rollbackDies = false, bool $liftFails = false, bool $tagFails = false): array
{
    $dir = sys_get_temp_dir().'/deploy-failure-'.uniqid();
    File::ensureDirectoryExists("{$dir}/bin");
    File::ensureDirectoryExists("{$dir}/scripts/deploy");
    File::copy(base_path('scripts/deploy/print-recovery-commands.sh'), "{$dir}/scripts/deploy/print-recovery-commands.sh");
    File::put("{$dir}/scripts/deploy/poll-health.sh", "#!/bin/sh\nexit ".($healthy ? '0' : '1')."\n");
    File::put("{$dir}/bin/docker", <<<'SH'
        #!/bin/sh
        echo "docker $*" >> "$CALLS"
        case "$*" in
          *"ps -q app") echo app-container ;;
          "inspect --format {{.Image}} app-container") echo sha256:live ;;
          "image inspect temari/app:previous"*) [ "$HAS_PREVIOUS" = true ] ;;
          "tag "*) [ "$TAG_FAILS" = false ] ;;
          *"up -d"*) [ "$ROLLBACK_DIES" = false ] ;;
          *"artisan up") [ "$LIFT_FAILS" = false ] ;;
        esac
        SH);
    foreach (["{$dir}/bin/docker", ...File::glob("{$dir}/scripts/deploy/*.sh")] as $script) {
        chmod(is_string($script) ? $script : '', 0755);
    }
    foreach (['calls', 'summary', 'rollback-output', 'note-output'] as $file) {
        touch("{$dir}/{$file}");
    }

    $base = [
        'PATH' => "{$dir}/bin:".getenv('PATH'),
        'CALLS' => "{$dir}/calls",
        'HAS_PREVIOUS' => $hasPrevious ? 'true' : 'false',
        'ROLLBACK_DIES' => $rollbackDies ? 'true' : 'false',
        'LIFT_FAILS' => $liftFails ? 'true' : 'false',
        'TAG_FAILS' => $tagFails ? 'true' : 'false',
        'COMPOSE' => 'docker compose -f compose.prod.yaml',
        'GITHUB_REPOSITORY' => 'owner/repo',
        'GITHUB_STEP_SUMMARY' => "{$dir}/summary",
    ];

    try {
        $rollback = new Process(
            ['sh', '-e', '-c', workflowStepScript('release-deploy.yml', 'deploy', 'Roll back on failure')],
            $dir,
            ['GITHUB_OUTPUT' => "{$dir}/rollback-output"] + $env + $base,
        );
        $rollback->run();

        $note = new Process(
            ['sh', '-e', '-c', workflowStepScript('release-deploy.yml', 'deploy', 'Record the failure note for the alert')],
            $dir,
            [
                'GITHUB_OUTPUT' => "{$dir}/note-output",
                'NOTE' => str_replace('note=', '', trim(File::get("{$dir}/rollback-output"))),
                'ROLLBACK_OUTCOME' => $rollback->isSuccessful() ? 'success' : 'failure',
            ] + $env + $base,
        );
        $note->mustRun();

        return [
            'note' => str_replace('note=', '', trim(File::get("{$dir}/note-output"))),
            'calls' => File::get("{$dir}/calls"),
            'summary' => File::get("{$dir}/summary"),
        ];
    } finally {
        File::deleteDirectory($dir);
    }
}

it('reports prod as unchanged when a deploy stops before the new version goes live', function (array $env): void {
    $result = failDeploy($env + ['MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped']);

    expect($result['note'])->toContain('before the new version went live')
        ->toContain('Athletes are not affected')
        ->and($result['calls'])->toContain('start scheduler horizon pulse')
        ->toContain('docker tag sha256:live temari/app:latest')
        ->and($result['calls'])->not->toContain('up -d')
        ->and($result['summary'])->not->toContain('restore-db.sh');
})->with([
    'before the migration check' => [[]],
    'with migrations pending but not started' => [['MIGRATIONS_APPLIED' => 'true']],
])->group('structure');

it('lifts the maintenance it turned on when no migration started', function (): void {
    $stopped = ['MIGRATIONS_APPLIED' => 'true', 'MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped'];

    expect(failDeploy($stopped + ['DEPLOY_ENABLED_MAINTENANCE' => 'true'])['calls'])->toContain('php artisan up')
        ->and(failDeploy($stopped + ['DEPLOY_ENABLED_MAINTENANCE' => 'false'])['calls'])->not->toContain('php artisan up');
})->group('structure');

it('says so when it could not lift the maintenance it turned on', function (): void {
    $note = failDeploy([
        'MIGRATIONS_APPLIED' => 'true',
        'MIGRATE_OUTCOME' => 'skipped',
        'ROLL_OUTCOME' => 'skipped',
        'DEPLOY_ENABLED_MAINTENANCE' => 'true',
    ], liftFails: true)['note'];

    expect($note)->toContain('maintenance could not be turned off')
        ->toContain('Check prod now')
        ->and($note)->not->toContain('health check')
        ->and($note)->not->toContain('not affected');
})->group('structure');

it('reports a healthy rollback', function (): void {
    $result = failDeploy(['MIGRATIONS_APPLIED' => 'false', 'MIGRATE_OUTCOME' => 'success', 'ROLL_OUTCOME' => 'success']);

    expect($result['note'])->toContain('rolled back to the previous version and is healthy')
        ->and($result['calls'])->toContain('docker tag temari/app:previous temari/app:latest')
        ->toContain('up -d --no-deps app horizon pulse scheduler')
        ->and($result['summary'])->not->toContain('restore-db.sh');
})->group('structure');

it('asks for a check of prod when it is still failing', function (string $roll, bool $healthy, bool $hasPrevious, bool $rollbackDies, string $reason): void {
    $result = failDeploy(
        ['MIGRATIONS_APPLIED' => 'false', 'MIGRATE_OUTCOME' => 'success', 'ROLL_OUTCOME' => $roll],
        $healthy,
        $hasPrevious,
        $rollbackDies,
    );

    expect($result['note'])->toContain($reason)
        ->toContain('Check prod now')
        ->and($result['note'])->not->toContain('is healthy')
        ->and($result['note'])->not->toContain('not affected');
})->with([
    'unhealthy before the roll' => ['skipped', false, true, false, 'health check is failing'],
    'unhealthy after the rollback' => ['success', false, true, false, 'health check still fails'],
    'no previous image' => ['failure', true, false, false, 'no previous version'],
    'the rollback itself died' => ['failure', true, true, true, 'rollback did not finish'],
])->group('structure');

it('prints the database recovery steps only once migrations started', function (string $migrate): void {
    $result = failDeploy([
        'MIGRATIONS_APPLIED' => 'true',
        'MIGRATE_OUTCOME' => $migrate,
        'ROLL_OUTCOME' => 'skipped',
        'DEPLOY_ENABLED_MAINTENANCE' => 'true',
    ]);

    expect($result['note'])->toContain('Migrations had started')
        ->toContain('may still see the maintenance page')
        ->and($result['summary'])->toContain('restore-db.sh')
        ->and($result['calls'])->not->toContain('php artisan up')
        ->and($result['calls'])->not->toContain('docker tag')
        ->and($result['calls'])->not->toContain('up -d');
})->with(['success', 'failure', 'cancelled'])->group('structure');

it('reports a deploy that stopped before its rollback could apply', function (): void {
    $dir = sys_get_temp_dir().'/deploy-note-'.uniqid();
    touch($dir);

    $process = new Process(
        ['sh', '-e', '-c', workflowStepScript('release-deploy.yml', 'deploy', 'Record the failure note for the alert')],
        null,
        ['GITHUB_OUTPUT' => $dir, 'NOTE' => '', 'ROLLBACK_OUTCOME' => 'skipped'],
    );
    $process->mustRun();

    expect(File::get($dir))->toContain('before it reached prod')
        ->toContain('Athletes are not affected');

    unlink($dir);
})->group('structure');

it('recovers a cancelled deploy by how far it got', function (array $outcomes, string $reason, string $call): void {
    $result = failDeploy($outcomes);

    expect($result['note'])->toContain($reason)
        ->and($result['calls'])->toContain($call);
})->with([
    'before the roll' => [
        ['MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped'],
        'before the new version went live',
        'docker tag sha256:live temari/app:latest',
    ],
    'during the roll' => [
        ['MIGRATIONS_APPLIED' => 'false', 'MIGRATE_OUTCOME' => 'success', 'ROLL_OUTCOME' => 'cancelled'],
        'rolled back to the previous version',
        'up -d --no-deps app horizon pulse scheduler',
    ],
    'during a migration' => [
        ['MIGRATIONS_APPLIED' => 'true', 'MIGRATE_OUTCOME' => 'cancelled', 'ROLL_OUTCOME' => 'skipped'],
        'Migrations had started',
        'start scheduler horizon pulse',
    ],
])->group('structure');

it('keeps the new version when only the last step of the deploy stopped', function (string $migrationsApplied): void {
    $finished = [
        'MIGRATIONS_APPLIED' => $migrationsApplied,
        'MIGRATE_OUTCOME' => 'success',
        'ROLL_OUTCOME' => 'success',
        'LIFT_OUTCOME' => 'cancelled',
        'DEPLOY_ENABLED_MAINTENANCE' => $migrationsApplied,
    ];
    $result = failDeploy($finished);

    expect($result['note'])->toContain('The new version is live and healthy')
        ->and($result['summary'])->not->toContain('restore-db.sh')
        ->and($result['calls'])->not->toContain('docker tag')
        ->and(str_contains($result['calls'], 'php artisan up'))->toBe($migrationsApplied === 'true')
        ->and(failDeploy($finished, healthy: false)['note'])->toContain('Check prod now');
})->with(['true', 'false'])->group('structure');

it('points :latest back at the live image before waiting on the workers', function (): void {
    $calls = failDeploy(['MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped', 'QUIESCE_OUTCOME' => 'cancelled'])['calls'];

    expect(strpos($calls, 'docker tag sha256:live temari/app:latest'))->toBeInt()
        ->toBeLessThan((int) strpos($calls, 'stop scheduler horizon'));
})->group('structure');

it('restarts the workers even when :latest could not be pointed back', function (): void {
    $result = failDeploy(['MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped'], tagFails: true);

    expect($result['calls'])->toContain('start scheduler horizon pulse')
        ->and($result['note'])->toContain('before the new version went live');
})->group('structure');

it('says so when the retried lift on the last step fails too', function (): void {
    $note = failDeploy([
        'MIGRATIONS_APPLIED' => 'true',
        'MIGRATE_OUTCOME' => 'success',
        'ROLL_OUTCOME' => 'success',
        'LIFT_OUTCOME' => 'failure',
        'DEPLOY_ENABLED_MAINTENANCE' => 'true',
    ], liftFails: true)['note'];

    expect($note)->toContain('The new version is live, but maintenance could not be turned off')
        ->and($note)->not->toContain('not affected');
})->group('structure');

it('lets an interrupted worker stop finish before starting the workers again', function (): void {
    $stopped = ['MIGRATE_OUTCOME' => 'skipped', 'ROLL_OUTCOME' => 'skipped'];
    $interrupted = failDeploy($stopped + ['QUIESCE_OUTCOME' => 'cancelled'])['calls'];

    expect(strpos($interrupted, 'stop scheduler horizon'))->toBeInt()
        ->toBeLessThan((int) strpos($interrupted, 'start scheduler horizon pulse'))
        ->and(failDeploy($stopped + ['QUIESCE_OUTCOME' => 'success'])['calls'])->not->toContain('stop scheduler horizon');
})->group('structure');

it('runs the recovery on a cancel or job timeout and reports its result', function (): void {
    $jobs = data_get(Yaml::parseFile(base_path('.github/workflows/release-deploy.yml')), 'jobs');
    $steps = collect(arrayOf(data_get($jobs, 'deploy.steps')));

    expect(data_get($steps->firstWhere('id', 'rollback'), 'if'))->toBe("(failure() || cancelled()) && steps.tip.outputs.current == 'true'")
        ->and(data_get($steps->firstWhere('id', 'failure_note'), 'if'))->toBe('failure() || cancelled()')
        ->and(data_get($jobs, 'notify.with.message'))->toContain("format('was cancelled. {0}', needs.deploy.outputs.failure_note ||");
})->group('structure');

it('feeds the rollback and note steps the outcomes they branch on', function (): void {
    $job = data_get(Yaml::parseFile(base_path('.github/workflows/release-deploy.yml')), 'jobs.deploy');
    $steps = collect(arrayOf(data_get($job, 'steps')));

    expect(data_get($steps->firstWhere('name', 'Migrate (one-shot, on the new image)'), 'id'))->toBe('migrate')
        ->and(data_get($steps->firstWhere('name', 'Roll app + workers onto the new image'), 'id'))->toBe('roll')
        ->and(data_get($steps->firstWhere('name', 'Quiesce scheduler + horizon before the roll'), 'id'))->toBe('quiesce')
        ->and(data_get($steps->firstWhere('id', 'rollback'), 'env'))->toBe([
            'QUIESCE_OUTCOME' => '${{ steps.quiesce.outcome }}',
            'MIGRATE_OUTCOME' => '${{ steps.migrate.outcome }}',
            'ROLL_OUTCOME' => '${{ steps.roll.outcome }}',
            'LIFT_OUTCOME' => '${{ steps.lift.outcome }}',
        ])
        ->and(data_get($steps->firstWhere('name', 'Leave deploy-owned maintenance'), 'id'))->toBe('lift')
        ->and(data_get($steps->firstWhere('id', 'failure_note'), 'env'))->toBe([
            'NOTE' => '${{ steps.rollback.outputs.note }}',
            'ROLLBACK_OUTCOME' => '${{ steps.rollback.outcome }}',
        ])
        ->and(data_get($job, 'outputs.failure_note'))->toBe('${{ steps.failure_note.outputs.note }}');
})->group('structure');

it('shortens commit ids in every alert', function (): void {
    $dir = sys_get_temp_dir().'/alert-'.uniqid();
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/curl", "#!/bin/sh\necho \"\$*\"\n");
    chmod("{$dir}/curl", 0755);
    $sha = 'abcdef1'.str_repeat('0', 33);

    $process = new Process(
        ['sh', '-e', '-c', workflowStepScript('_alert.yml', 'telegram', 'Push a Telegram alert')],
        null,
        [
            'PATH' => "{$dir}:".getenv('PATH'),
            'TELEGRAM_BOT_TOKEN' => 'token',
            'TELEGRAM_MAINTAINER_CHAT_ID' => '1',
            'MESSAGE' => "Deploy {$sha} failed.",
            'RUN_URL' => 'https://example.test/runs/1',
        ],
    );
    $process->mustRun();
    File::deleteDirectory($dir);

    expect($process->getOutput())->toContain('text=Deploy abcdef1 failed. Check the run: https://example.test/runs/1');
})->group('structure');
