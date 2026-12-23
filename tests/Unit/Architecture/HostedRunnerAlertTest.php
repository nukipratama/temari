<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/** @return array<mixed> */
function workflowDoc(string $file): array
{
    return arrayOf(Yaml::parseFile(base_path(".github/workflows/{$file}")));
}

function expectHostedAlertJob(mixed $job, string $needs, bool $alertOnCancel = false): void
{
    $condition = $alertOnCancel
        ? "always() && (needs.{$needs}.result == 'failure' || needs.{$needs}.result == 'cancelled')"
        : "always() && needs.{$needs}.result == 'failure'";

    expect(data_get($job, 'needs'))->toBe([$needs])
        ->and(data_get($job, 'if'))->toBe($condition)
        ->and(data_get($job, 'uses'))->toBe('./.github/workflows/_alert.yml')
        ->and(array_keys(arrayOf(data_get($job, 'secrets'))))->toBe(['TELEGRAM_BOT_TOKEN', 'TELEGRAM_MAINTAINER_CHAT_ID'])
        ->and(data_get($job, 'with.message'))->not->toBeEmpty();
}

it('pushes the maintainer alert from a hosted runner with the Telegram repository secrets', function (): void {
    $workflow = workflowDoc('_alert.yml');
    $job = data_get($workflow, 'jobs.telegram');

    expect(data_get($workflow, 'on'))->toHaveKey('workflow_call')
        ->and(array_keys(arrayOf(data_get($workflow, 'on.workflow_call.secrets'))))->toBe(['TELEGRAM_BOT_TOKEN', 'TELEGRAM_MAINTAINER_CHAT_ID'])
        ->and(data_get($job, 'runs-on'))->toBe('ubuntu-26.04-arm')
        ->and(data_get($job, 'timeout-minutes'))->toBeInt();
})->group('structure');

it('alerts from a hosted runner when the deploy job fails or is cancelled', function (): void {
    $notify = data_get(workflowDoc('release-deploy.yml'), 'jobs.notify');

    expectHostedAlertJob($notify, 'deploy', alertOnCancel: true);
    expect(data_get($notify, 'with.message'))->toContain('github.event.workflow_run.head_sha');
})->group('structure');

it('alerts from a hosted runner when the nightly backup job fails', function (): void {
    expectHostedAlertJob(data_get(workflowDoc('data-backup.yml'), 'jobs.notify'), 'nightly-backup');
})->group('structure');

it('alerts from a hosted runner when the disk headroom check fails', function (): void {
    expectHostedAlertJob(data_get(workflowDoc('ops-disk.yml'), 'jobs.notify'), 'disk');
})->group('structure');

it('alerts from a hosted runner when the restore exercise fails', function (): void {
    expectHostedAlertJob(data_get(workflowDoc('data-restore-exercise.yml'), 'jobs.notify'), 'restore-db-exercise');
})->group('structure');

it('alerts through the shared workflow when either dependency audit fails, or on a test dispatch', function (): void {
    $workflow = workflowDoc('supply-audit.yml');
    $notify = data_get($workflow, 'jobs.notify');

    expect(data_get($notify, 'needs'))->toBe(['composer-audit', 'npm-audit'])
        ->and(data_get($notify, 'if'))->toBe("always() && (needs.composer-audit.result == 'failure' || needs.npm-audit.result == 'failure' || inputs.test_alert == true)")
        ->and(data_get($notify, 'uses'))->toBe('./.github/workflows/_alert.yml')
        ->and(array_keys(arrayOf(data_get($notify, 'secrets'))))->toBe(['TELEGRAM_BOT_TOKEN', 'TELEGRAM_MAINTAINER_CHAT_ID'])
        ->and(data_get($notify, 'with.message'))->toContain('inputs.test_alert')
        ->and(data_get($workflow, 'on.workflow_dispatch.inputs.test_alert.type'))->toBe('boolean')
        ->and(collect(arrayOf(data_get($workflow, 'jobs')))->pluck('steps')->flatten(1)->pluck('run')->filter()->implode("\n"))->not->toContain('api.telegram.org');
})->group('structure');

it('fails either nightly dependency audit on high and critical advisories only', function (): void {
    $jobs = data_get(workflowDoc('supply-audit.yml'), 'jobs');
    $blocking = fn (string $job): array => collect(arrayOf(data_get($jobs, "{$job}.steps")))
        ->reject(fn (mixed $step): bool => data_get($step, 'continue-on-error') === true)
        ->pluck('run')
        ->filter()
        ->values()
        ->all();

    expect($blocking('composer-audit'))->toBe(['composer audit --locked --no-interaction --ignore-severity=low --ignore-severity=medium'])
        ->and($blocking('npm-audit'))->toBe(['npm audit --omit=dev --audit-level=high --package-lock-only']);
})->group('structure');

it('watches the newest successful nightly backup daily with a lowerable threshold', function (): void {
    $workflow = workflowDoc('data-backup-watchdog.yml');
    $check = data_get($workflow, 'jobs.check');
    $measure = collect(arrayOf(data_get($check, 'steps')))->firstWhere('id', 'age');

    expect(data_get($workflow, 'on.schedule.0.cron'))->toBe('37 1 * * *')
        ->and(data_get($workflow, 'on.workflow_dispatch.inputs.max_age_hours.default'))->toBe(26)
        ->and(data_get($workflow, 'permissions'))->toBe(['actions' => 'read'])
        ->and(data_get($check, 'runs-on'))->toBe('ubuntu-26.04-arm')
        ->and(data_get($check, 'timeout-minutes'))->toBeInt()
        ->and(data_get($measure, 'env.MAX_AGE_HOURS'))->toBe('${{ inputs.max_age_hours || 26 }}')
        ->and(data_get($measure, 'run'))->toContain("gh run list --workflow data-backup.yml --status success --limit 1")
        ->and(data_get($measure, 'run'))->toContain('no successful Nightly backup run exists');

    expect(data_get($workflow, 'jobs.notify.needs'))->toBe(['check'])
        ->and(data_get($workflow, 'jobs.notify.if'))->toBe("always() && needs.check.result == 'failure'")
        ->and(data_get($workflow, 'jobs.notify.uses'))->toBe('./.github/workflows/_alert.yml');
})->group('structure');
