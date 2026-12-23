<?php

namespace App\Domains\Access\Services;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * What was already looked up about people's access, so that a page asking hundreds of permission
 * questions reads each fact from the database once.
 *
 * It lasts for one request or one queued job. Within it, any change to the tables that decide
 * access empties it, whichever code made the change, so an answer is never older than the data.
 */
class AccessMemory
{
    /** Every table an answer can depend on. */
    private const TABLES = [
        'organizations', 'organization_user', 'farms', 'farm_user', 'membership_permissions', 'vetted_professionals',
        'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
        'subscriptions', 'subscription_addons', 'packages', 'package_features', 'addons', 'addon_features', 'features',
    ];

    /** @var array<string, mixed> */
    private array $known = [];

    public static function register(Application $app): void
    {
        $app->scoped(self::class);
        $app->rebinding('request', fn () => $app->make(self::class)->forget());
    }

    /** Called once, when the application has started. */
    public static function watch(Application $app): void
    {
        $changes = '/^\s*(?:insert\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+"(?:'.implode('|', self::TABLES).')"/i';
        DB::listen(function (QueryExecuted $query) use ($app, $changes): void {
            if (preg_match($changes, $query->sql) === 1) {
                $app->make(self::class)->forget();
            }
        });
        // What was read inside a transaction that was undone may never have been true.
        Event::listen(TransactionRolledBack::class, fn () => $app->make(self::class)->forget());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $find
     * @return T
     */
    public function remember(string $key, callable $find): mixed
    {
        if (! array_key_exists($key, $this->known)) {
            // Found first and kept second: looking it up may itself empty the memory.
            $found = $find();
            $this->known[$key] = $found;
        }

        return $this->known[$key];
    }

    public function forget(): void
    {
        $this->known = [];
    }
}
