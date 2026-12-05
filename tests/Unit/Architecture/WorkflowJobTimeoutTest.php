<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/** @return Collection<string, array<mixed>> */
function workflowJobs(): Collection
{
    return collect(File::files(base_path('.github/workflows')))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'yml')
        ->flatMap(fn (SplFileInfo $file): array => collect(arrayOf(data_get(Yaml::parseFile($file->getPathname()), 'jobs')))
            ->mapWithKeys(fn (mixed $job, int|string $id): array => ["{$file->getFilename()}: {$id}" => arrayOf($job)])
            ->all());
}

it('gives every job that runs on a runner a timeout-minutes', function (): void {
    $missing = workflowJobs()
        ->reject(fn (array $job): bool => isset($job['uses']))
        ->reject(fn (array $job): bool => is_int($job['timeout-minutes'] ?? null))
        ->keys()
        ->all();

    expect(workflowJobs())->not->toBeEmpty()
        ->and($missing)->toBe([], "These jobs can hang until GitHub's 6-hour default.");
})->group('structure');

it('calls only reusable workflows whose own jobs carry the timeout', function (): void {
    $external = workflowJobs()
        ->pluck('uses')
        ->filter()
        ->reject(fn (string $uses): bool => str_starts_with($uses, './.github/workflows/'))
        ->values()
        ->all();

    expect($external)->toBe([]);
})->group('structure');

it('runs every hosted job on ubuntu-slim except the ones that need Docker', function (): void {
    $twoCore = workflowJobs()
        ->reject(fn (array $job): bool => isset($job['uses']))
        ->reject(fn (array $job): bool => in_array('self-hosted', (array) ($job['runs-on'] ?? []), true))
        ->reject(fn (array $job): bool => ($job['runs-on'] ?? null) === 'ubuntu-slim')
        ->map(fn (array $job): mixed => $job['runs-on'] ?? null)
        ->all();

    expect($twoCore)->toBe([
        'ci-backend.yml: tests' => 'ubuntu-26.04-arm',
        'ci-backend.yml: structure' => 'ubuntu-26.04-arm',
        'ci-backend.yml: static-analysis' => 'ubuntu-26.04-arm',
        'ci-image.yml: build' => 'ubuntu-26.04',
        'data-restore-dry-run.yml: build' => 'ubuntu-26.04',
        'data-restore-exercise.yml: restore-db-exercise' => 'ubuntu-26.04-arm',
        'upkeep-refresh-shards.yml: refresh-shards' => 'ubuntu-26.04-arm',
    ]);
})->group('structure');

it('keeps every ubuntu-slim job inside that runner\'s 15-minute limit', function (): void {
    $over = workflowJobs()
        ->filter(fn (array $job): bool => ($job['runs-on'] ?? null) === 'ubuntu-slim')
        ->reject(fn (array $job): bool => is_int($job['timeout-minutes'] ?? null) && $job['timeout-minutes'] <= 15)
        ->keys()
        ->all();

    expect($over)->toBe([]);
})->group('structure');
