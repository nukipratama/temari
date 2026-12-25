<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** @return Collection<int, non-empty-string> */
function dockerignorePatterns(): Collection
{
    $lines = file(base_path('.dockerignore'), FILE_IGNORE_NEW_LINES);

    return collect($lines === false ? throw new RuntimeException('.dockerignore is unreadable.') : $lines)
        ->map(fn (string $line): string => trim($line))
        ->reject(fn (string $line): bool => $line === '' || str_starts_with($line, '#'))
        ->values();
}

/** @return Collection<int, string> */
function allowListedPaths(): Collection
{
    return dockerignorePatterns()
        ->filter(fn (string $pattern): bool => str_starts_with($pattern, '!'))
        ->map(fn (string $pattern): string => rtrim(substr($pattern, 1), '/'))
        ->values();
}

/** @return list<string> */
function expectedImageEntries(): array
{
    $step = collect(arrayOf(data_get(Yaml::parseFile(base_path('.github/workflows/ci-image.yml')), 'jobs.build.steps')))
        ->firstWhere('name', 'Assert the shipped app entries');

    expect($step)->not->toBeNull('image / build lost its image-contents assertion step.');

    $entries = data_get($step, 'env.EXPECTED_ENTRIES');

    return preg_split('/\s+/', trim(is_string($entries) ? $entries : throw new InvalidArgumentException('EXPECTED_ENTRIES is not a string.'))) ?: throw new RuntimeException('EXPECTED_ENTRIES could not be split.');
}

it('excludes everything the allow-list does not name', function (): void {
    expect(dockerignorePatterns()->first())->toBe('*');
})->group('structure');

it('asserts in CI exactly the top-level entries the allow-list ships', function (): void {
    $shipped = allowListedPaths()
        ->map(fn (string $path): string => explode('/', $path)[0])
        ->reject(fn (string $entry): bool => $entry === '.npmrc')
        ->push('vendor')
        ->unique()
        ->sort()
        ->values()
        ->all();

    $expected = collect(expectedImageEntries())->sort()->values()->all();

    expect($expected)->toBe($shipped);
})->group('structure');

it('keeps every file the Dockerfile copies from the build context in the allow-list', function (): void {
    preg_match_all('/^COPY\s+(?!--from)(.+)$/m', (string) file_get_contents(base_path('Dockerfile')), $matches);

    $sources = collect($matches[1])
        ->flatMap(fn (string $args): array => array_slice(preg_split('/\s+/', trim($args)) ?: throw new RuntimeException('COPY arguments could not be split.'), 0, -1))
        ->reject(fn (string $source): bool => $source === '.' || str_starts_with($source, '--'))
        ->unique()
        ->values();

    $allowed = allowListedPaths();

    $missing = $sources->reject(fn (string $source): bool => $allowed->contains(
        fn (string $path): bool => $source === $path || str_starts_with($source, $path.'/'),
    ));

    expect($sources)->not->toBeEmpty()
        ->and($missing->values()->all())->toBe([]);
})->group('structure');

it('installs the assets stage under the repo .npmrc, so dependency install scripts stay off', function (): void {
    $assetsStage = Str::between((string) file_get_contents(base_path('Dockerfile')), 'AS assets', 'npm ci');

    expect($assetsStage)->toMatch('/^COPY\s+(?!--from)[^\n]*\.npmrc\s/m');
})->group('structure');

it('loads and lists the image only when an image input changed, never on a main push', function (): void {
    $workflow = Yaml::parseFile(base_path('.github/workflows/ci.yml'));
    $steps = collect(arrayOf(data_get(Yaml::parseFile(base_path('.github/workflows/ci-image.yml')), 'jobs.build.steps')))->keyBy('name');

    expect(data_get($steps['Load the runtime image locally'], 'if'))->toBe('inputs.inspect')
        ->and(data_get($steps['Assert the shipped app entries'], 'if'))->toBe('inputs.inspect')
        ->and(data_get($workflow, 'jobs.image.with.inspect'))->toBe("\${{ needs.changes.outputs.image_inspect == 'true' }}")
        ->and(data_get($workflow, 'jobs.changes.outputs.image_inspect'))->toBe('${{ steps.decide.outputs.image_inspect }}')
        ->and(data_get(collect(arrayOf(data_get($workflow, 'jobs.changes.steps')))->firstWhere('id', 'decide'), 'env.IMAGE'))->toBe('${{ steps.filter.outputs.image }}');
})->group('structure');

it('builds both images from the resolved release and commit, over a checkout that has the tags', function (): void {
    $steps = collect(arrayOf(data_get(Yaml::parseFile(base_path('.github/workflows/ci-image.yml')), 'jobs.build.steps')));
    $builds = $steps->filter(fn (mixed $step): bool => is_string($uses = data_get($step, 'uses')) && str_starts_with($uses, 'docker/build-push-action@'));

    expect(data_get($steps->first(), 'with.fetch-depth'))->toBe(0)
        ->and($builds)->toHaveCount(2)
        ->and($builds->map(fn (mixed $step): mixed => data_get($step, 'with.build-args'))->unique()->values()->all())
        ->toBe(["BUILD_VERSION=\${{ steps.release.outputs.version }}\nBUILD_COMMIT=\${{ github.sha }}\n"]);
})->group('structure');

it('resolves the newest release tag in the history, and none without failing', function (array $tags, string $expected): void {
    $run = data_get(collect(arrayOf(data_get(Yaml::parseFile(base_path('.github/workflows/ci-image.yml')), 'jobs.build.steps')))->firstWhere('id', 'release'), 'run');
    assert(is_string($run));
    $repo = sys_get_temp_dir().'/release-tag-'.uniqid();
    File::ensureDirectoryExists($repo);
    $git = 'git -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false -c core.hooksPath=/dev/null';
    $setup = ["git init -q .", "{$git} commit -q --allow-empty -m one"];
    foreach ($tags as $tag) {
        $setup[] = "git tag {$tag}";
    }
    $setup[] = 'git checkout -q -b later';
    $setup[] = "{$git} commit -q --allow-empty -m two";
    $setup[] = 'git tag v9.0.0';
    $setup[] = 'git checkout -q -';

    $process = Process::fromShellCommandline("set -e\n".implode("\n", $setup)."\n".$run, $repo, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GITHUB_OUTPUT' => "{$repo}/out"]);
    $process->run();
    $output = trim((string) file_get_contents("{$repo}/out"));
    File::deleteDirectory($repo);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($output)->toBe("version={$expected}");
})->with([
    'two-digit minor beats one digit' => [['v0.8.0', 'v0.10.0', 'v0.9.1'], 'v0.10.0'],
    'other tags ignored' => [['archive/v2', 'v3', 'v1.0.0-rc1', 'v0.8.0'], 'v0.8.0'],
    'no tags' => [[], ''],
])->group('structure');

it('sets the build values after every step that makes a layer', function (): void {
    expect(Str::afterLast((string) file_get_contents(base_path('Dockerfile')), 'ARG BUILD_VERSION='))->not->toMatch('/^(RUN|COPY|ADD) /m')
        ->and((string) file_get_contents(base_path('Dockerfile')))->toContain("ENV BUILD_VERSION=\$BUILD_VERSION BUILD_COMMIT=\$BUILD_COMMIT");
})->group('structure');
