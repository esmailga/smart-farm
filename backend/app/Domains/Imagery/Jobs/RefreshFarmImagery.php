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

/** Fetches and processes new satellite scenes for one farm. */
class RefreshFarmImagery implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 2;

    public function __construct(public readonly string $farmId) {}

    public function uniqueId(): string
    {
        return $this->farmId;
    }

    public function handle(ImageryRefresher $refresher): void
    {
        $farm = Farm::query()->withoutGlobalScopes()->find($this->farmId);
        if ($farm && $farm->is_active) {
            $refresher->refresh($farm);
        }
    }
}
