<?php

namespace App\Domains\Blueprints\Jobs;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Offers a changed blueprint to every client with its own copy. */
class AnnounceBlueprintChange implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly BlueprintKind $kind, public readonly string $sourceId) {}

    public function handle(BlueprintUpdates $updates): void
    {
        $updates->announce($this->kind, $this->sourceId);
    }
}
