<?php

namespace Tests\Feature\Imagery;

use App\Domains\Imagery\Jobs\RefreshFarmImagery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QueueTimingTest extends TestCase
{
    /** A job must end before Horizon may stop its worker, and before Redis hands it to a second worker. */
    #[Test]
    public function a_long_imagery_job_is_neither_stopped_nor_started_twice(): void
    {
        $job = (new RefreshFarmImagery('farm'))->timeout;
        $horizon = config('horizon.defaults.supervisor-1.timeout');
        $retryAfter = config('queue.connections.redis.retry_after');

        $this->assertGreaterThan(config('imagery.timeout'), config('imagery.job_seconds'));
        $this->assertGreaterThan(config('imagery.job_seconds'), $job);
        $this->assertGreaterThan($job, $horizon);
        $this->assertGreaterThan($horizon, $retryAfter);
    }
}
