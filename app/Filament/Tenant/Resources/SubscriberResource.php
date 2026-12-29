<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\SubscriberStatus;
use App\Filament\Concerns\RequiresPlanFeature;
use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Tenant\Resources\SubscriberResource\Pages;
use App\Models\Activity;
use App\Models\Subscriber;
use App\Services\Subscriptions;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use UnitEnum;

class SubscriberResource extends Resource
{
    use RequiresPlanFeature;

    protected static ?string $model = Subscriber::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-user-plus';

    protected static UnitEnum|string|null $navigationGroup = 'Communication';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'email';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Subscriber')
                ->schema([
                    TextInput::make('full_name')->label('Full name')->maxLength(Subscriber::NAME_MAX_LENGTH),
                    TextInput::make('email')
                        ->email()
                        ->required()
                        ->maxLength(255)
                        ->disabled(fn (?Subscriber $record): bool => $record?->status === SubscriberStatus::Unsubscribed)
                        ->mutateStateForValidationUsing(fn (?string $state): ?string => Subscriber::normaliseEmail($state))
                        ->rules(fn (?Subscriber $record): array => [
                            Rule::unique('subscribers', 'email')
                                ->where('tenant_id', app(TenantContext::class)->id())
                                ->ignore($record?->getKey()),
                        ])
                        ->validationMessages(['unique' => 'This email is already a subscriber.']),
                    PhoneInput::preselectedBy(
                        CountrySelect::make('country_id')->label('Country'),
                        fn (): array => ['mobile'],
                    ),
                    PhoneInput::make('mobile', 'Phone number'),
                    Toggle::make('send_confirmation')
                        ->label('Email them a thank-you with an unsubscribe link')
                        ->default(true)
                        ->dehydrated(false)
                        ->visibleOn('create'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('Subscription history')
                ->schema([
                    TextEntry::make('status')->badge(),
                    TextEntry::make('subscribed_at')->label('Subscribed')->dateTime()->placeholder('—'),
                    TextEntry::make('unsubscribed_at')->label('Unsubscribed')->dateTime()->placeholder('—'),
                    TextEntry::make('history')
                        ->label('Changes')
                        ->state(fn (Subscriber $record): array => $record->activitiesAsSubject()
                            ->latest('id')
                            ->limit(20)
                            ->get()
                            ->map(fn (Activity $activity): string => $activity->created_at->format('j M Y H:i').' — '.ucfirst($activity->description)
                                .(($status = data_get($activity->attribute_changes, 'attributes.status')) ? " ({$status})" : ''))
                            ->all())
                        ->listWithLineBreaks()
                        ->placeholder('—')
                        ->columnSpanFull(),
                ])
                ->columns(3)
                ->columnSpanFull()
                ->visibleOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('country'))
            ->columns([
                TextColumn::make('full_name')->label('Name')->placeholder('—')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->sortable(),
                TextColumn::make('country.name')->label('Country')->placeholder('—'),
                TextColumn::make('mobile_number')
                    ->label('Phone')
                    ->state(fn (Subscriber $record): ?string => $record->formattedPhone('mobile'))
                    ->placeholder('—'),
                TextColumn::make('status')->badge(),
                TextColumn::make('subscribed_at')->label('Subscribed')->date()->placeholder('—')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(SubscriberStatus::class),
                SelectFilter::make('country_id')->label('Country')->relationship('country', 'name')->searchable()->preload(),
                Filter::make('subscribed')
                    ->schema([DatePicker::make('from')->label('Subscribed from'), DatePicker::make('until')->label('Subscribed until')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('subscribed_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('subscribed_at', '<=', $date))),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('deactivate')
                    ->icon('heroicon-o-pause-circle')
                    ->color('gray')
                    ->visible(fn (Subscriber $record): bool => $record->status === SubscriberStatus::Active && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->action(function (Subscriber $record): void {
                        app(Subscriptions::class)->deactivate($record);
                        Notification::make()->success()->title('Subscriber deactivated')->send();
                    }),
                Action::make('activate')
                    ->label(fn (Subscriber $record): string => $record->status === SubscriberStatus::Unsubscribed ? 'Ask to resubscribe' : 'Activate')
                    ->icon('heroicon-o-play-circle')
                    ->visible(fn (Subscriber $record): bool => $record->status !== SubscriberStatus::Active && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription(fn (Subscriber $record): ?string => $record->status === SubscriberStatus::Unsubscribed
                        ? 'They unsubscribed themselves, so they must confirm. We email them a confirmation link; nothing changes until they use it.'
                        : null)
                    ->action(function (Subscriber $record): void {
                        $wasUnsubscribed = $record->status === SubscriberStatus::Unsubscribed;
                        app(Subscriptions::class)->activate($record);
                        Notification::make()->success()->title($wasUnsubscribed ? 'Confirmation link requested' : 'Subscriber activated')->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('deactivateSelected')
                    ->label('Deactivate')
                    ->icon('heroicon-o-pause-circle')
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $records
                        ->filter(fn (Subscriber $record): bool => Gate::allows('update', $record))
                        ->each(fn (Subscriber $record) => app(Subscriptions::class)->deactivate($record))),
                BulkAction::make('activateSelected')
                    ->label('Activate')
                    ->icon('heroicon-o-play-circle')
                    ->requiresConfirmation()
                    ->modalDescription('Deactivated subscribers become active. Anyone who unsubscribed themselves is emailed a confirmation link instead.')
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $records
                        ->filter(fn (Subscriber $record): bool => $record->status !== SubscriberStatus::Active && Gate::allows('update', $record))
                        ->each(fn (Subscriber $record) => app(Subscriptions::class)->activate($record))),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSubscribers::route('/'),
            'create' => Pages\CreateSubscriber::route('/create'),
            'edit' => Pages\EditSubscriber::route('/{record}/edit'),
        ];
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::SUBSCRIBERS;
    }
}
