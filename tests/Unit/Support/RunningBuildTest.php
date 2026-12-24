<?php

declare(strict_types=1);

use App\Support\RunningBuild;

it('names the release and the short commit, and nothing without a commit', function (?string $version, ?string $commit, ?string $line): void {
    config(['app.version' => $version, 'app.commit' => $commit]);

    expect(RunningBuild::line())->toBe($line)
        ->and(RunningBuild::commit())->toBe($commit);
})->with([
    'release and commit' => ['v0.8.0', 'eaca79267000000000000000000000000000abcd', 'v0.8.0 · eaca792'],
    'no release' => [null, 'eaca79267000000000000000000000000000abcd', 'eaca792'],
    'no commit' => ['v0.8.0', null, null],
    'neither' => [null, null, null],
]);
