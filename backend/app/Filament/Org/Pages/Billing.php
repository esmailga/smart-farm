<?php

namespace App\Filament\Org\Pages;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Plan;
use App\Domains\Billing\Services\BillingSettings;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Billing\Services\Trials;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\InvoiceResource;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

/**
 * The owner's billing page: each farm's package, add-ons, status and end date, with
 * choosing a plan, renewing and the free trial. Payment instructions are shown on top.
 */
class Billing extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 1;

    /** Set when someone arrived from "Request a doctor/engineer" without the add-on: agri_doctor | agri_engineer. */
    #[Url]
    public ?string $need = null;

    public static function getNavigationGroup(): ?string
    {
        return __('resources.groups.billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('billing.page_title');
    }

    public function getTitle(): string
    {
        return __('billing.page_title');
    }

    public static function canAccess(): bool
    {
        $organization = tenant();
        $user = auth()->user();

        return $organization instanceof Organization && $user !== null
            && app(AccessManager::class)->can($user, $organization, Permission::BillingManage);
    }

    /**
     * Every package and add-on on sale, with whether it includes an agricultural doctor or
     * engineer. Those matching what the person came for are marked.
     *
     * @return list<array{kind: string, name: string, description: string|null, price: string, includes: list<string>, highlight: bool}>
     */
    public function getPlans(): array
    {
        $need = ProfessionalType::tryFrom((string) $this->need);
        $plans = [];
        foreach ([Package::class => 'package', Addon::class => 'addon'] as $model => $kind) {
            /** @var class-string<Plan> $model */
            foreach ($model::query()->where('is_active', true)->with('features')->orderBy('sort')->get() as $plan) {
                $includes = [];
                foreach (ProfessionalType::cases() as $type) {
                    if ($plan->features->contains(fn ($f) => $f->code === $type->addOn()->value && $f->pivot->enabled)) {
                        $includes[] = $type->value;
                    }
                }
                $plans[] = [
                    'kind' => __('resources.'.$kind.'.singular'),
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'price' => Money::format(SubscriptionBilling::price($plan, BillingCycle::Monthly)).' / '.BillingCycle::Monthly->getLabel(),
                    'includes' => array_map(fn (string $t) => ProfessionalType::from($t)->getLabel(), $includes),
                    'highlight' => $need !== null && in_array($need->value, $includes, true),
                ];
            }
        }

        return $plans;
    }

    public function getNeedLabel(): ?string
    {
        return ProfessionalType::tryFrom((string) $this->need)?->getLabel();
    }

    public function getPaymentInstructions(): string
    {
        return app(BillingSettings::class)->paymentInstructionsIn();
    }

    public function table(Table $table): Table
    {
        $billing = app(SubscriptionBilling::class);
        $status = app(FarmBillingStatus::class);

        return $table
            ->query(Farm::query()->orderBy('name'))
            ->columns([
                TextColumn::make('name')->label(__('fields.farm'))->searchable()->weight('bold'),
                TextColumn::make('package')->label(__('resources.package.singular'))
                    ->state(fn (Farm $record) => $billing->currentSubscription($record)?->package?->name ?? '—'),
                TextColumn::make('addons')->label(__('resources.addon.plural'))->listWithLineBreaks()->limitList(3)
                    ->state(fn (Farm $record) => $billing->currentSubscription($record)?->addons->map->name->all() ?: ['—']),
                TextColumn::make('billing_state')->label(__('fields.status'))->badge()
                    ->state(fn (Farm $record) => __('billing.state.'.$status->of($record)['state']))
                    ->color(fn (Farm $record) => match ($status->of($record)['state']) {
                        'active' => 'success',
                        'trial' => 'info',
                        'grace', 'pending' => 'warning',
                        'expired' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('billing_ends')->label(__('fields.ends_at'))
                    ->state(fn (Farm $record) => $status->of($record)['ends_at']?->translatedFormat('j F Y') ?? '—'),
                TextColumn::make('open_invoice')->label(__('billing.open_invoice'))
                    ->state(fn (Farm $record) => ($invoice = $billing->openInvoice($record))
                        ? $invoice->number.' · '.Money::format($invoice->balance())
                        : '—')
                    ->url(fn (Farm $record) => ($invoice = $billing->openInvoice($record))
                        ? InvoiceResource::getUrl('view', ['record' => $invoice])
                        : null),
            ])
            ->recordActions([
                $this->choosePlanAction(),
                Action::make('renew')
                    ->label(__('billing.renew'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('success')
                    ->visible(fn (Farm $record) => $billing->openInvoice($record) === null && $billing->lastPaidSubscription($record) !== null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Farm $record) => $this->renewSummary($record))
                    ->action(function (Farm $record) use ($billing): void {
                        $invoice = ViewHealthCase::guard(fn () => $billing->renew($record, auth()->user()));
                        Notification::make()->success()->title(__('billing.invoice_issued', ['number' => $invoice->number]))->send();
                        $this->redirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
                    }),
                Action::make('trial')
                    ->label(__('billing.start_trial'))
                    ->icon(Heroicon::OutlinedGift)
                    ->color('info')
                    ->visible(fn (Farm $record) => app(Trials::class)->canStart($record))
                    ->requiresConfirmation()
                    ->modalDescription(fn () => __('billing.trial_description', ['days' => app(BillingSettings::class)->trialDays()]))
                    ->action(function (Farm $record): void {
                        ViewHealthCase::guard(fn () => app(Trials::class)->start($record));
                        Notification::make()->success()->title(__('billing.trial_started'))->send();
                    }),
            ])
            ->paginated(false);
    }

    private function choosePlanAction(): Action
    {
        $billing = app(SubscriptionBilling::class);

        return Action::make('choose')
            ->label(__('billing.choose_plan'))
            ->icon(Heroicon::OutlinedShoppingCart)
            ->visible(fn (Farm $record) => $billing->openInvoice($record) === null)
            ->modalWidth('2xl')
            ->modalSubmitActionLabel(__('billing.confirm_plan'))
            ->fillForm(function (Farm $record) use ($billing): array {
                $current = $billing->currentSubscription($record);
                $paid = $billing->paidSubscription($record);

                return [
                    'package_id' => $current?->package_id ?? Package::query()->where('is_active', true)->orderBy('sort')->value('id'),
                    'addon_ids' => $paid ? $paid->addons->pluck('id')->all() : [],
                    'billing_cycle' => ($paid?->billing_cycle ?? BillingCycle::Monthly)->value,
                ];
            })
            ->schema(fn (Farm $record) => [
                Radio::make('package_id')->label(__('resources.package.singular'))->required()->live()
                    ->options(fn (Get $get) => Package::query()->where('is_active', true)->orderBy('sort')->get()
                        ->mapWithKeys(fn (Package $p) => [$p->id => $p->name.' · '.Money::format(SubscriptionBilling::price($p, self::cycle($get('billing_cycle'))))])->all())
                    ->descriptions(fn () => Package::query()->where('is_active', true)->orderBy('sort')->get()
                        ->mapWithKeys(fn (Package $p) => [$p->id => $p->description])->filter()->all()),
                CheckboxList::make('addon_ids')->label(__('resources.addon.plural'))->live()->columns(1)
                    ->options(fn (Get $get) => Addon::query()->where('is_active', true)->orderBy('sort')->get()
                        ->mapWithKeys(fn (Addon $a) => [$a->id => $a->name.' · '.Money::format(SubscriptionBilling::price($a, self::cycle($get('billing_cycle'))))])->all())
                    ->descriptions(fn () => Addon::query()->where('is_active', true)->orderBy('sort')->get()
                        ->mapWithKeys(fn (Addon $a) => [$a->id => $a->description])->filter()->all()),
                Select::make('billing_cycle')->label(__('fields.billing_cycle'))->options(BillingCycle::class)->required()->live(),
                Text::make(fn (Get $get) => $this->quoteSummary($record, $get('package_id'), (array) $get('addon_ids'), $get('billing_cycle'))),
            ])
            ->action(function (Farm $record, array $data) use ($billing): void {
                $package = Package::query()->findOrFail($data['package_id']);
                $invoice = ViewHealthCase::guard(fn () => $billing->order(
                    $record, $package, array_values($data['addon_ids'] ?? []), self::cycle($data['billing_cycle']), auth()->user(),
                ));
                if ($invoice === null) {
                    Notification::make()->success()->title(__('billing.change_scheduled'))->send();

                    return;
                }
                Notification::make()->success()->title(__('billing.invoice_issued', ['number' => $invoice->number]))->send();
                $this->redirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
            });
    }

    private static function cycle(BillingCycle|string|null $value): BillingCycle
    {
        return $value instanceof BillingCycle ? $value : (BillingCycle::tryFrom((string) $value) ?? BillingCycle::Monthly);
    }

    /** @param list<string> $addonIds */
    private function quoteSummary(Farm $farm, ?string $packageId, array $addonIds, BillingCycle|string|null $cycle): HtmlString|string
    {
        $package = $packageId ? Package::query()->find($packageId) : null;
        if (! $package || ! $cycle) {
            return '';
        }
        $cycle = self::cycle($cycle);
        try {
            $quote = app(SubscriptionBilling::class)->quote($farm, $package, array_values($addonIds), $cycle);
        } catch (\Throwable) {
            return '';
        }

        $lines = collect($quote['lines'])->map(fn (array $line) => e($line['description'][app()->getLocale()] ?? '').' — '.e(Money::format($line['amount'])))->implode('<br>');
        $intro = match ($quote['kind']?->value) {
            'new' => __('billing.quote.new'),
            'renewal' => __('billing.quote.renewal', ['date' => $quote['period_starts_at']?->translatedFormat('j F Y') ?? __('billing.quote.on_payment')]),
            'change' => __('billing.quote.change'),
            default => __('billing.quote.scheduled_only'),
        };
        $scheduled = $quote['scheduled'] ? '<br><span style="color: var(--gray-500)">'.e(__('billing.quote.scheduled_note')).'</span>' : '';

        return new HtmlString('<div style="border:1px solid var(--gray-200);border-radius:.5rem;padding:.75rem;">'
            .'<div>'.e($intro).'</div>'
            .($lines !== '' ? '<div style="margin-top:.5rem">'.$lines.'</div>' : '')
            .($quote['kind'] ? '<div style="margin-top:.5rem;font-weight:700">'.e(__('billing.total')).': '.e(Money::format($quote['total'])).'</div>' : '')
            .$scheduled.'</div>');
    }

    private function renewSummary(Farm $farm): string
    {
        $subscription = app(SubscriptionBilling::class)->lastPaidSubscription($farm);
        if (! $subscription) {
            return '';
        }

        return __('billing.renew_description', [
            'package' => Package::withTrashed()->find($subscription->scheduled_package_id ?? $subscription->package_id)?->name,
            'cycle' => ($subscription->scheduled_billing_cycle ? BillingCycle::from($subscription->scheduled_billing_cycle) : $subscription->billing_cycle)->getLabel(),
        ]);
    }
}
