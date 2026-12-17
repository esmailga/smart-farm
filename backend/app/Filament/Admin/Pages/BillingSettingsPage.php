<?php

namespace App\Filament\Admin\Pages;

use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Services\BillingSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Platform-wide billing settings: free trial, grace period, reminders and the
 * payment instructions owners see on their billing page and on invoices.
 *
 * @property-read Schema $form
 */
class BillingSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'billing-settings';

    protected string $view = 'filament.pages.billing-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 9;

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return __('resources.groups.billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('billing.settings.title');
    }

    public function getTitle(): string
    {
        return __('billing.settings.title');
    }

    public function mount(): void
    {
        $settings = app(BillingSettings::class)->all();
        $settings['reminder_days'] = array_map('strval', $settings['reminder_days']);
        $this->form->fill($settings);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('billing.settings.trial_and_grace'))->columns(2)->schema([
                TextInput::make('trial_days')->label(__('fields.trial_days'))->numeric()->integer()->minValue(1)->maxValue(365)->required()
                    ->helperText(__('billing.settings.trial_days_help')),
                Select::make('trial_package_id')->label(__('billing.settings.trial_package'))
                    ->options(fn () => Package::query()->where('is_active', true)->orderBy('sort')->get()->mapWithKeys(fn (Package $p) => [$p->id => $p->name])->all())
                    ->required()->helperText(__('billing.settings.trial_package_help')),
                TextInput::make('grace_days')->label(__('fields.grace_days'))->numeric()->integer()->minValue(0)->maxValue(90)->required()
                    ->helperText(__('billing.settings.grace_days_help')),
                TagsInput::make('reminder_days')->label(__('fields.reminder_days'))
                    ->nestedRecursiveRules(['integer', 'min:1', 'max:365'])
                    ->helperText(__('billing.settings.reminder_days_help')),
            ]),
            Section::make(__('billing.how_to_pay'))->columns(2)->schema([
                Textarea::make('payment_instructions.ar')->label(__('billing.settings.instructions_ar'))->rows(6)->extraInputAttributes(['dir' => 'rtl']),
                Textarea::make('payment_instructions.en')->label(__('billing.settings.instructions_en'))->rows(6)->extraInputAttributes(['dir' => 'ltr']),
            ])->description(__('billing.settings.instructions_help')),
        ]);
    }

    /** @return list<Action> */
    protected function getFormActions(): array
    {
        return [Action::make('save')->label(__('actions.save'))->submit('save')];
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $data['trial_days'] = (int) $data['trial_days'];
        $data['grace_days'] = (int) $data['grace_days'];
        $data['reminder_days'] = array_values(array_map('intval', $data['reminder_days'] ?? []));
        $data['payment_instructions'] = [
            'ar' => (string) ($data['payment_instructions']['ar'] ?? ''),
            'en' => (string) ($data['payment_instructions']['en'] ?? ''),
        ];
        app(BillingSettings::class)->save($data);
        Notification::make()->success()->title(__('billing.settings.saved'))->send();
    }
}
