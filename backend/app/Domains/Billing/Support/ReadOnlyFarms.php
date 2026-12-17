<?php

namespace App\Domains\Billing\Support;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\PaymentSubmission;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * Keeps a farm read-only once its subscription has run out (after the grace period).
 *
 * Three layers, so nothing slips through:
 *  1. Gate: every ability on a farm or a farm's record is refused except viewing,
 *     so buttons and forms disappear.
 *  2. Web app: changes sent to /farms/{farm}/... are refused (EnsureFarmWritable).
 *  3. Models: saving or deleting a farm's record by a signed-in person is refused.
 *
 * Viewing, reports and exports keep working, and nothing is deleted. Background jobs
 * (weather, imagery) and billing records are not affected. Platform admins are not
 * blocked.
 */
final class ReadOnlyFarms
{
    /** Abilities that only read. */
    private const READ_ABILITIES = ['view', 'viewAny', 'viewAll', 'viewFruit', 'export', 'download', 'print'];

    /**
     * Billing records change while a farm is read-only (that is how it gets renewed),
     * and viewing or exporting is still logged.
     */
    private const EXEMPT_MODELS = [
        Subscription::class, Invoice::class, InvoiceLine::class, PaymentSubmission::class,
        Activity::class, DatabaseNotification::class,
    ];

    public static function register(): void
    {
        Gate::before(function (?User $user, string $ability, array $arguments): ?bool {
            if (! $user || $user->is_platform_admin || self::reads($ability)) {
                return null;
            }
            foreach ($arguments as $argument) {
                $farmId = self::farmIdOf($argument);
                if ($farmId && app(FarmBillingStatus::class)->isReadOnly($farmId)) {
                    return false;
                }
            }

            return null;
        });

        foreach (['creating', 'updating', 'deleting', 'restoring'] as $event) {
            Event::listen("eloquent.{$event}: *", function (string $name, array $payload): void {
                $model = $payload[0] ?? null;
                if (! $model instanceof Model || self::exempt($model)) {
                    return;
                }
                $user = auth()->user();
                if (! $user instanceof User || $user->is_platform_admin) {
                    return;
                }
                $farmId = self::farmIdOf($model);
                if ($farmId && app(FarmBillingStatus::class)->isReadOnly($farmId)) {
                    throw self::exception();
                }
            });
        }
    }

    public static function exception(): ValidationException
    {
        return ValidationException::withMessages(['farm' => __('billing.read_only_message')]);
    }

    private static function exempt(Model $model): bool
    {
        foreach (self::EXEMPT_MODELS as $class) {
            if ($model instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public static function reads(string $ability): bool
    {
        return in_array($ability, self::READ_ABILITIES, true) || str_starts_with($ability, 'view');
    }

    private static function farmIdOf(mixed $value): ?string
    {
        if ($value instanceof Farm) {
            return $value->getKey();
        }
        if ($value instanceof Model) {
            // Read the raw attributes: a model loaded with only some columns may not have farm_id.
            $farmId = $value->getAttributes()['farm_id'] ?? $value->getRawOriginal('farm_id');

            return is_string($farmId) ? $farmId : null;
        }

        return null;
    }
}
