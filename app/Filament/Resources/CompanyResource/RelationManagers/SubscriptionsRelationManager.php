<?php

namespace App\Filament\Resources\CompanyResource\RelationManagers;

use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\SubscriptionPlan;
use App\Support\StatusColor;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = 'Plans';

    protected static ?string $modelLabel = 'plan';

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('plan_id')->label('Plan')
                ->options(fn (?CompanySubscription $record): array => SubscriptionPlan::query()
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $record?->plan_id))
                    ->orderBy('name')
                    ->get()
                    ->mapWithKeys(fn (SubscriptionPlan $plan): array => [$plan->id => $plan->label()])
                    ->all())
                ->searchable()
                ->required()
                ->rule(fn (Get $get, ?CompanySubscription $record): Closure => fn (string $attribute, mixed $value, Closure $fail) => $this->hasOtherCrmPlan($value, $get('status'), $record)
                    ? $fail('This company already has a CRM plan. Change or cancel that one instead.')
                    : null)
                ->columnSpanFull(),
            Select::make('billing_mode')->label('Billing')
                ->options([
                    CompanySubscription::AUTOMATIC => 'Automatic — draft an invoice every cycle',
                    CompanySubscription::MANUAL => 'Manual — I create the invoices',
                ])
                ->required()
                ->default(CompanySubscription::AUTOMATIC)
                ->live(),
            Select::make('status')->options([
                'trialing' => 'Trialing',
                'active' => 'Active',
                'past_due' => 'Past due',
                'cancelled' => 'Cancelled',
            ])->required()->default('active'),
            DatePicker::make('starts_at')->label('Start date')->native(false)->required()->default(now()->toDateString()),
            DatePicker::make('next_billing_at')->label('Next invoice date')->native(false)
                ->visible(fn (Get $get): bool => $get('billing_mode') === CompanySubscription::AUTOMATIC)
                ->required()
                ->default(now()->toDateString())
                ->info('A draft invoice is created on this date, then every billing cycle. A past date creates one draft for each missed cycle.'),
            DatePicker::make('ends_at')->label('End date')->native(false)->afterOrEqual('starts_at')
                ->info('Leave empty to keep it running.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('plan'))
            ->columns([
                TextColumn::make('plan.name')->label('Plan')->weight('bold'),
                TextColumn::make('plan.type')->label('Type')->badge()->color('gray')
                    ->formatStateUsing(fn (string $state): string => SubscriptionPlan::TYPES[$state] ?? $state),
                TextColumn::make('plan.price')->label('Price')->currencyAmount(fn (CompanySubscription $record): string => $record->plan->currency)
                    ->description(fn (CompanySubscription $record): string => ucfirst($record->plan->billing_cycle)),
                TextColumn::make('billing_mode')->label('Billing')->badge()->color('gray'),
                TextColumn::make('status')->badge()->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('next_billing_at')->label('Next invoice')->date('M j, Y')->placeholder('—'),
                TextColumn::make('ends_at')->label('Ends')->date('M j, Y')->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->headerActions([CreateAction::make()->label('Add plan')])
            ->recordActions([EditAction::make()]);
    }

    /**
     * A tenant's features come from one CRM plan, so a company can't hold two at once.
     */
    private function hasOtherCrmPlan(mixed $planId, ?string $status, ?CompanySubscription $record): bool
    {
        if ($status === 'cancelled' || SubscriptionPlan::query()->crm()->whereKey($planId)->doesntExist()) {
            return false;
        }

        /** @var Company $company */
        $company = $this->getOwnerRecord();
        $current = $company->currentCrmSubscription();

        return $current !== null && ! $current->is($record);
    }
}
