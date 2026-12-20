<?php

namespace App\Refresh;

use Carbon\CarbonInterval;

class RefreshPolicy
{
    /**
     * A profile above the threshold is refreshed every 24 hours, the rest
     * every 72 hours. An unknown count uses the slow interval, because a
     * profile that was never fetched must not be treated as popular.
     */
    public function intervalFor(?int $likes): CarbonInterval
    {
        $config = config('refresh.interval');

        return $likes !== null && $likes > $config['hot_threshold']
            ? CarbonInterval::hours($config['hot_hours'])
            : CarbonInterval::hours($config['cold_hours']);
    }

    /**
     * After a final failure the profile waits longer each time, and never
     * longer than the slow interval.
     */
    public function failureInterval(int $consecutiveFailures): CarbonInterval
    {
        $coldHours = config('refresh.interval.cold_hours');
        $hours = min($coldHours, 2 ** max(0, $consecutiveFailures - 1));

        return CarbonInterval::hours($hours);
    }
}
