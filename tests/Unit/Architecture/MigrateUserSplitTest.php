<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

function workflowStepIndex(string $workflow, string $job, string $name): int
{
    $steps = arrayOf(data_get(Yaml::parseFile(base_path(".github/workflows/{$workflow}")), "jobs.{$job}.steps"));
    foreach ($steps as $index => $step) {
        if (data_get($step, 'name') === $name) {
            return is_int($index) ? $index : throw new InvalidArgumentException("{$workflow} lists its steps by key.");
        }
    }

    throw new InvalidArgumentException("{$workflow} has no step named {$name}.");
}

function workflowStepRun(string $workflow, string $job, string $name): string
{
    $steps = arrayOf(data_get(Yaml::parseFile(base_path(".github/workflows/{$workflow}")), "jobs.{$job}.steps"));
    $run = data_get($steps[workflowStepIndex($workflow, $job, $name)], 'run');

    return is_string($run) ? $run : throw new InvalidArgumentException("{$name} has no run block.");
}

it('runs both deploy migrations through the migrator, as the migrate user', function (): void {
    expect(workflowStepRun('release-deploy.yml', 'deploy', 'Migrate (one-shot, on the new image)'))
        ->toBe('$COMPOSE run --rm --no-deps migrator migrate --force')
        ->and(workflowStepRun('release-deploy.yml', 'deploy', 'Migrate analytics schema'))
        ->toBe('$COMPOSE run --rm --no-deps migrator migrate --database=analytics --path=database/migrations/analytics --force')
        ->and((string) File::get(base_path('.github/workflows/release-deploy.yml')))
        ->not->toMatch('/\bapp php artisan migrate(?!:status)/');
})->group('structure');

it('converges the migrate user from the host env before the deploy stops anything', function (): void {
    $ensure = workflowStepIndex('release-deploy.yml', 'deploy', 'Ensure the migrate user');

    expect(workflowStepRun('release-deploy.yml', 'deploy', 'Ensure the migrate user'))
        ->toContain('$COMPOSE exec -T -e DB_MIGRATE_PASSWORD mysql sh -s < scripts/deploy/ensure-migrate-user.sh')
        ->and($ensure)
        ->toBeLessThan(workflowStepIndex('release-deploy.yml', 'deploy', 'Quiesce scheduler + horizon before the roll'))
        ->toBeLessThan(workflowStepIndex('release-deploy.yml', 'deploy', 'Enter maintenance for pending migrations'))
        ->toBeLessThan(workflowStepIndex('release-deploy.yml', 'deploy', 'Migrate (one-shot, on the new image)'));
})->group('structure');

it('gives only the migrator the migrate credentials, and keeps it out of up', function (): void {
    $services = arrayOf(data_get(Yaml::parseFile(base_path('compose.prod.yaml')), 'services'));
    $migrator = arrayOf($services['migrator'] ?? null);

    expect($migrator['profiles'] ?? null)->toBe(['migrate'])
        ->and($migrator['entrypoint'] ?? null)->toBe([
            '/bin/sh',
            '-c',
            'export DB_USERNAME=temari_migrate DB_PASSWORD="$$DB_MIGRATE_PASSWORD"; exec php artisan "$$@"',
            'artisan',
        ])
        ->and($migrator['image'] ?? null)->toBe(data_get($services, 'app.image'))
        ->and($migrator['env_file'] ?? null)->toBe(data_get($services, 'app.env_file'));

    foreach ($services as $name => $service) {
        expect(data_get($service, 'environment.DB_USERNAME'))->toBeNull("{$name} must take DB_USERNAME from the host env");
    }
})->group('structure');

it('grants the migrate user every privilege on both schemas and nothing beyond them', function (): void {
    $script = (string) File::get(base_path('scripts/deploy/ensure-migrate-user.sh'));

    expect($script)->toContain("account=\"'temari_migrate'@'%'\"")
        ->toContain('REVOKE ALL PRIVILEGES, GRANT OPTION FROM $account;')
        ->toContain('GRANT ALL PRIVILEGES ON \`$main_db\`.* TO $account;')
        ->toContain('GRANT ALL PRIVILEGES ON \`$analytics_db\`.* TO $account;')
        ->and(substr_count($script, 'GRANT ALL PRIVILEGES'))->toBe(2);
})->group('structure');

it('narrows a fresh install app user to DML whenever a migrate user is configured', function (): void {
    $script = (string) File::get(base_path('docker/mysql/init/01-databases.sh'));

    expect($script)->toContain("if [ -n \"\${DB_MIGRATE_PASSWORD:-}\" ]; then\n  APP_GRANTS=\"SELECT, INSERT, UPDATE, DELETE\"")
        ->toContain('GRANT ${APP_GRANTS} ON ${MAIN_DB}.*')
        ->toContain('GRANT ${APP_GRANTS} ON ${ANALYTICS_DB}.*');
})->group('structure');

it('restores as root, because the app user cannot drop or create tables', function (): void {
    $script = (string) File::get(base_path('scripts/restore-db.sh'));

    expect(substr_count($script, 'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; mysql -h 127.0.0.1'))->toBe(2)
        ->and(str_contains($script, '$DB_USERNAME'))->toBeFalse()
        ->and(str_contains($script, '$DB_PASSWORD'))->toBeFalse();
})->group('structure');

it('rehearses a branch migration as the migrate user, the way the deploy runs it', function (): void {
    $workflow = 'data-restore-dry-run.yml';

    expect(workflowStepRun($workflow, 'restore-dry-run', 'Ensure the migrate user on the restore'))
        ->toBe('docker compose -p "$RESTORE_PROJECT" -f "$RESTORE_COMPOSE_FILE" exec -T "$RESTORE_SERVICE" sh -s < scripts/deploy/ensure-migrate-user.sh')
        ->and(workflowStepIndex($workflow, 'restore-dry-run', 'Ensure the migrate user on the restore'))
        ->toBeLessThan(workflowStepIndex($workflow, 'restore-dry-run', "Migrate the restore on the ref's image"))
        ->and(workflowStepRun($workflow, 'restore-dry-run', 'Write the rehearsal env file'))
        ->toContain('db_username=temari_migrate')
        ->toContain('db_password=$(restore_env DB_MIGRATE_PASSWORD)');
})->group('structure');
