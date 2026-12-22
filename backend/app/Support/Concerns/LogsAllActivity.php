<?php

namespace App\Support\Concerns;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Records every create / update / delete with before and after values.
 * Request and tenant context (organization, farm, IP, channel) is added globally
 * in App\Providers\ActivityLogServiceProvider.
 */
trait LogsAllActivity
{
    use LogsActivity;

    /** @var list<string> Attributes never written to the log. */
    protected static array $activityLogExcept = ['password', 'remember_token', 'sync_version', 'updated_at', 'texts'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logExcept(static::$activityLogExcept)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('model');
    }
}
