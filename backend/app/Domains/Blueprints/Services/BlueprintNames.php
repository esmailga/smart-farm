<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Calendar\Models\CropCalendar;
use Illuminate\Database\Eloquent\Model;

/** Short names of blueprints and of clients' copies: a calendar has no name of its own. */
class BlueprintNames
{
    public function source(BlueprintLink $link): string
    {
        $source = $link->source();

        return $source ? $this->of($source) : '';
    }

    public function subject(BlueprintLink $link): string
    {
        $subject = $link->subject();

        return $subject ? $this->of($subject) : '';
    }

    public function of(Model $record): string
    {
        if ($record instanceof CropCalendar) {
            $record->loadMissing(['crop', 'variety']);

            return implode(' · ', array_filter([$record->crop?->name, $record->variety?->name]));
        }

        return (string) $record->getAttribute('name');
    }
}
