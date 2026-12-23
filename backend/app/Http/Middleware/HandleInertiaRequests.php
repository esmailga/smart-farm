<?php

namespace App\Http\Middleware;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Pages\Billing;
use App\Http\Presenters\FarmNavigation;
use App\Models\User;
use App\Support\Filament\AreaColors;
use App\Support\LocalDay;
use App\Support\Localization\Locales;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $locale = app()->getLocale();
        /** @var User|null $user */
        $user = $request->user();
        $farm = $request->route('farm');

        return [
            ...parent::share($request),
            'locale' => $locale,
            'dir' => Locales::direction($locale),
            'timezone' => ($farm instanceof Farm ? $farm->timezone : $user?->timezone) ?: LocalDay::DEFAULT_TIMEZONE,
            'locales' => collect(Locales::SUPPORTED)
                ->map(fn (array $l, string $code) => ['code' => $code, 'name' => $l['name'], 'dir' => $l['dir']])
                ->values(),
            // Only the web app's own strings are sent to the browser.
            'translations' => fn () => trans('web', [], $locale),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_platform_admin' => $user->is_platform_admin,
                ] : null,
            ],
            'farmBilling' => fn () => $this->farmBilling($request, $user),
            'areaColors' => AreaColors::COLORS,
            'farmNav' => fn () => $this->farmNav($request, $user),
            // Pages outside a farm have a side panel too, with all of the person's farms.
            'homeNav' => fn () => $user !== null && $this->farmNav($request, $user) === null ? app(FarmNavigation::class)->home($user) : null,
        ];
    }

    /** @return array{name: string, links: list<array{key: string, area: string, url: string}>, active: string|null, area: string|null}|null */
    private function farmNav(Request $request, ?User $user): ?array
    {
        $farm = $request->route('farm');
        if (! $farm instanceof Farm || ! $user) {
            return null;
        }
        $navigation = app(FarmNavigation::class);
        $links = $navigation->links($user, $farm);

        return $links === [] ? null : [
            'name' => $farm->name,
            'links' => $links,
            ...$navigation->current($request),
        ];
    }

    /**
     * A banner on farm pages when the trial is ending, the subscription is in its
     * grace period, or the farm is read-only. Only people who can pay read about the subscription.
     *
     * @return array{state: string, message: string, read_only: bool, url: string|null, action: string}|null
     */
    private function farmBilling(Request $request, ?User $user): ?array
    {
        $farm = $request->route('farm');
        if (! $farm instanceof Farm || ! $user) {
            return null;
        }
        $status = app(FarmBillingStatus::class)->of($farm);
        $endsAt = $status['ends_at'];
        $show = match ($status['state']) {
            'grace', 'expired', 'pending' => true,
            'trial' => $endsAt !== null && $endsAt->lte(now()->addDays(7)),
            default => false,
        };
        if (! $show) {
            return null;
        }
        $organization = Organization::query()->find($farm->organization_id);
        $canPay = $organization && app(AccessManager::class)->can($user, $organization, Permission::BillingManage);
        if (! $canPay) {
            // Billing is for the people who can pay for it; the others only need to know why nothing can be changed.
            return ! $status['read_only'] ? null : [
                'state' => $status['state'], 'message' => __('billing.banner.view_only'), 'read_only' => true, 'url' => null, 'action' => '',
            ];
        }

        return [
            'state' => $status['state'],
            'message' => __('billing.banner.'.$status['state'], ['date' => $endsAt?->translatedFormat('j F Y')]),
            'read_only' => $status['read_only'],
            'url' => Billing::getUrl(panel: 'org', tenant: $organization),
            'action' => __('billing.banner.renew'),
        ];
    }
}
