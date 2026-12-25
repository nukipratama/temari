<?php

declare(strict_types=1);

namespace App\Console\Commands\Run;

use App\Jobs\Run\PrepareForecastJob;
use App\Models\RaceGoal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('plan:prepare-forecasts')]
#[Description('Queue the season forecast of every athlete with an active race, so Plan and Race find it ready')]
class PrepareForecastsCommand extends Command
{
    private const int SPREAD_SECONDS = 600;

    public function handle(): int
    {
        $races = RaceGoal::query()->active()->distinct()->orderBy('user_id')->get(['user_id']);
        foreach ($races as $i => $race) {
            PrepareForecastJob::dispatch($race->user_id)->delay(intdiv(self::SPREAD_SECONDS * $i, $races->count()));
        }

        $this->info("Queued the forecast of {$races->count()} athlete(s).");

        return self::SUCCESS;
    }
}
