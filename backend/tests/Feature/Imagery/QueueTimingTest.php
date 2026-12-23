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
        config(['imagery.queue_connection' => 'redis-imagery']);
        $job = new RefreshFarmImagery('farm');
        $supervisor = config('horizon.defaults.supervisor-imagery');
        $queue = config("queue.connections.{$job->connection}");

        $this->assertSame($supervisor['connection'], $job->connection);
        $this->assertSame($supervisor['queue'], [$job->queue]);
        $this->assertSame($queue['queue'], $job->queue);

        $this->assertGreaterThan(config('imagery.timeout'), config('imagery.job_seconds'));
        $this->assertGreaterThan(config('imagery.job_seconds'), $job->timeout);
        $this->assertGreaterThan($job->timeout, $supervisor['timeout']);
        $this->assertGreaterThan($supervisor['timeout'], $queue['retry_after']);
    }

    #[Test]
    public function other_jobs_keep_their_short_limits(): void
    {
        $this->assertSame(60, config('horizon.defaults.supervisor-1.timeout'));
        $this->assertGreaterThan(60, config('queue.connections.redis.retry_after'));
    }
}
