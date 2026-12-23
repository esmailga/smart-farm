<?php

namespace App\Domains\Imagery\Jobs;

use App\Domains\Farms\Models\Farm;
use App\Domains\Imagery\Services\ImageryRefresher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Fetches and processes new satellite scenes for one farm. A long download (a farm's first
 * 12 months) is done in several turns, so that no turn runs longer than the timeout.
 */
class RefreshFarmImagery implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Below the imagery queue's timeout (config/horizon.php) and retry_after (config/queue.php). */
    public int $timeout = 540;

    /** Every turn counts as a try; errors stop the job at the second one. */
    public int $tries = 40;

    public int $maxExceptions = 2;

    public function __construct(public readonly string $farmId)
    {
        $this->onConnection(config('imagery.queue_connection'))->onQueue('imagery');
    }

    public function uniqueId(): string
    {
        return $this->farmId;
    }

    public function handle(ImageryRefresher $refresher): void
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($this->farmId);
        if ($farm && $farm->is_active) {
            $result = $refresher->refresh($farm, (int) config('imagery.job_seconds'));
            if ($result !== null && $result['more'] && $result['scenes'] > 0) {
                $this->release();
            }
        }
    }
}
