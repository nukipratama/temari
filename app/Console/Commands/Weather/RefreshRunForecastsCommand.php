<?php

declare(strict_types=1);

namespace App\Console\Commands\Weather;

use App\Exceptions\Weather\OpenMeteoUnavailableException;
use App\Models\User;
use App\Services\Weather\TodayRunForecast;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('weather:refresh-forecasts')]
#[Description("Fetch today's forecast for each athlete with a run still ahead, so Home and the morning briefing only read a cached copy")]
class RefreshRunForecastsCommand extends Command
{
    public function handle(TodayRunForecast $forecast): int
    {
        $users = User::query()
            ->notDemo()
            ->whereIn('id', TodayRunForecast::sessionsToday()->select('user_id'))
            ->with('notificationPreference')
            ->orderBy('id')
            ->get();

        foreach ($users as $user) {
            try {
                $forecast->refresh($user);
            } catch (OpenMeteoUnavailableException $e) {
                $this->warn("Stopped early, Open-Meteo is unavailable: {$e->getMessage()}");

                break;
            }
        }

        return self::SUCCESS;
    }
}
