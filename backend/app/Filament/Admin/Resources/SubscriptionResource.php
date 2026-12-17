<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\SubscriptionApprover;
use App\Domains\Farms\Models\Farm;
use App\Filament\Admin\Resources\SubscriptionResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SubscriptionResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Subscription::class;

    protected static string $translationKey = 'subscription';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('organization_id')->label(__('resources.organization.singular'))
                ->relationship('organization', 'name')->searchable()->preload()->required()->live()
                ->afterStateUpdated(fn (Set $set) => $set('farm_id', null)),
            Select::make('farm_id')->label(__('fields.farm'))
                ->options(fn (Get $get) => Farm::query()->withoutGlobalScopes()
                    ->where('organization_id', $get('organization_id'))->pluck('name', 'id'))
                ->required()->searchable(),
            Select::make('package_id')->label(__('resources.package.singular'))
                ->relationship('package', 'code')->required()
                ->getOptionLabelFromRecordUsing(fn (Package $record): string => $record->name),
            Select::make('addons')->label(__('resources.addon.plural'))
                ->relationship('addons', 'code')->multiple()->preload()
                ->getOptionLabelFromRecordUsing(fn (Addon $record): string => $record->name),
            Select::make('billing_cycle')->label(__('fields.billing_cycle'))
                ->options(BillingCycle::class)->default(BillingCycle::Monthly)->required(),
            Select::make('status')->label(__('fields.status'))
                ->options(SubscriptionStatus::class)->default(SubscriptionStatus::Pending)->required(),
            DateTimePicker::make('starts_at')->label(__('fields.starts_at')),
            DateTimePicker::make('ends_at')->label(__('fields.ends_at'))->after('starts_at'),
            DateTimePicker::make('trial_ends_at')->label(__('fields.trial_ends_at')),
            DateTimePicker::make('grace_ends_at')->label(__('fields.grace_ends_at')),
            Textarea::make('notes')->label(__('fields.notes'))->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['organization', 'farm' => fn ($q) => $q->withoutGlobalScopes(), 'package']))
            ->columns([
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('farm.name')->label(__('fields.farm')),
                TextColumn::make('package.name')->label(__('resources.package.singular')),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('ends_at')->label(__('fields.ends_at'))->dateTime()->sortable(),
                TextColumn::make('approvedBy.name')->label(__('fields.approved_by'))->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(SubscriptionStatus::class),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('actions.approve'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    // Orders placed by owners are approved through their invoice's payment instead.
                    ->visible(fn (Subscription $record): bool => $record->status === SubscriptionStatus::Pending
                        && ! $record->invoices()->where('status', InvoiceStatus::Unpaid->value)->exists())
                    ->requiresConfirmation()
                    ->action(function (Subscription $record): void {
                        app(SubscriptionApprover::class)->approve($record, auth()->user());
                        Notification::make()->title(__('messages.subscription_approved'))->success()->send();
                    }),
                EditAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSubscriptions::route('/'),
            'create' => Pages\CreateSubscription::route('/create'),
            'edit' => Pages\EditSubscription::route('/{record}/edit'),
        ];
    }
}
