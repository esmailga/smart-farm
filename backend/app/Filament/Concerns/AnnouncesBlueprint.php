<?php

namespace App\Filament\Concerns;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Jobs\AnnounceBlueprintChange;
use App\Domains\Blueprints\Models\PlanBlueprint;

/** Admin edit pages of what clients copy: after saving, clients with a copy are offered the change. */
trait AnnouncesBlueprint
{
    protected function afterSave(): void
    {
        $record = $this->getRecord();
        $kind = $record instanceof PlanBlueprint ? $record->kind : BlueprintKind::of($record);
        AnnounceBlueprintChange::dispatch($kind, (string) $record->getKey());
    }
}
