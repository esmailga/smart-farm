<?php

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Queries on models with a sync version. Changing many records at once with update() skips the
 * models' own events, so the new version is added here: devices would miss the change without it.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class SyncedBuilder extends Builder
{
    public function update(array $values)
    {
        $column = 'sync_version';
        if ($values !== [] && ! array_key_exists($column, $values) && ! array_key_exists($this->qualifyColumn($column), $values)) {
            $values[$column] = DB::raw("nextval('sync_version_seq')");
        }

        return parent::update($values);
    }
}
