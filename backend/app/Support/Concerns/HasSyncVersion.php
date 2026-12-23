<?php

namespace App\Support\Concerns;

use App\Support\Database\SyncedBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Stamps every write with a value from the global `sync_version_seq` sequence.
 *
 * The offline mobile sync API ("pull everything changed since cursor X") and the
 * incremental analytics ETL both rely on this monotonically increasing number.
 *
 * @mixin Model
 */
trait HasSyncVersion
{
    public static function bootHasSyncVersion(): void
    {
        static::saving(function (Model $model): void {
            $model->setAttribute('sync_version', static::nextSyncVersion());
        });

        // Soft deletes must also bump the version so devices receive the tombstone.
        if (method_exists(static::class, 'softDeleted')) {
            static::softDeleted(function (Model $model): void {
                $model->newQueryWithoutScopes()
                    ->whereKey($model->getKey())
                    ->update(['sync_version' => static::nextSyncVersion()]);
            });
        }
    }

    /** Changes made with a query, for many records at once, get a new version too. */
    public function newEloquentBuilder($query): SyncedBuilder
    {
        return new SyncedBuilder($query);
    }

    public static function nextSyncVersion(): int
    {
        return (int) DB::selectOne("SELECT nextval('sync_version_seq') AS v")->v;
    }
}
