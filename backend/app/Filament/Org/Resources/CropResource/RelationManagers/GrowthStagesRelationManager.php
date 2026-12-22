<?php

namespace App\Filament\Org\Resources\CropResource\RelationManagers;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Filament\Admin\Resources\CropResource\RelationManagers\GrowthStagesRelationManager as AdminGrowthStages;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Growth stages of a crop the organization added itself. A customised copy of a platform
 * crop uses the platform's stages, which only the platform changes.
 */
class GrowthStagesRelationManager extends AdminGrowthStages
{
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Crop && ! $ownerRecord->isGlobal() && ! $ownerRecord->isOverride()
            && Gate::allows('update', $ownerRecord);
    }

    public function table(Table $table): Table
    {
        $allowed = fn (): bool => static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass());

        return parent::table($table)
            ->headerActions([CreateAction::make()->authorize($allowed)])
            ->recordActions([
                EditAction::make()->authorize($allowed),
                DeleteAction::make()->authorize($allowed)->before(function (GrowthStage $record, DeleteAction $action): void {
                    foreach (['crop_calendar_stages', 'stage_observations', 'fertilization_plan_lines', 'irrigation_plan_lines'] as $used) {
                        if (DB::table($used)->where('growth_stage_id', $record->id)->exists()) {
                            Notification::make()->danger()->title(__('messages.growth_stage_in_use'))->send();
                            $action->cancel();
                        }
                    }
                }),
            ]);
    }
}
