<?php

declare(strict_types=1);

namespace App\Livewire\Pulse;

use App\Services\Strava\StravaClient;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Support\Facades\View;
use Laravel\Pulse\Livewire\Card;

/**
 * The shared Strava read allocation as bars against its 15-minute and daily
 * buckets. The limit is per client app, so one bar each is the whole picture.
 * LLM spend has no bar here: its app-wide budget lives in tokengate.
 *
 * Not lazy: two rate-limiter reads, so deferring buys nothing.
 */
class BurnDown extends Card
{
    private const int STRAVA_15MIN_MAX = 200;

    private const int STRAVA_DAILY_MAX = 2000;

    public function render(StravaClient $strava): Renderable
    {
        $remaining = $strava->rateLimitRemaining();

        $bars = [
            $this->bar('Strava reads, 15 min', self::STRAVA_15MIN_MAX - $remaining['15min'], self::STRAVA_15MIN_MAX),
            $this->bar('Strava reads, today', self::STRAVA_DAILY_MAX - $remaining['daily'], self::STRAVA_DAILY_MAX),
        ];

        return View::make('livewire.pulse.burn-down', [
            'cols' => $this->cols,
            'rows' => $this->rows,
            'class' => $this->class,
            'bars' => $bars,
            'severity' => match (true) {
                collect($bars)->contains(fn (array $bar): bool => $bar['pct'] >= 100) => 'alert',
                collect($bars)->contains(fn (array $bar): bool => $bar['pct'] >= 80) => 'warn',
                default => 'ok',
            },
        ]);
    }

    /**
     * @return array{label: string, used: string, ceiling: string, pct: float, width: float, tone: string}
     */
    private function bar(string $label, int $used, int $ceiling): array
    {
        $pct = round(($used / $ceiling) * 100, 1);

        return [
            'label' => $label,
            'used' => number_format($used),
            'ceiling' => number_format($ceiling),
            'pct' => $pct,
            // A sliver of a bar reads as "some" where a hairline reads as none.
            'width' => $pct <= 0.0 ? 0.0 : min(100.0, max(2.0, $pct)),
            'tone' => match (true) {
                $pct >= 100 => 'alert',
                $pct >= 80 => 'warn',
                default => 'neutral',
            },
        ];
    }
}
