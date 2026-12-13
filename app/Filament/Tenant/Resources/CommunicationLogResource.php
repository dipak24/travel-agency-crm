<?php

namespace App\Filament\Tenant\Resources;

use App\Filament\Tenant\Resources\CommunicationLogResource\Pages;
use App\Models\CommunicationLog;
use App\Services\Mail\TenantMailer;
use App\Support\StatusColor;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Every email the agency's account sent or failed to send, with resending of failed ones.
 */
class CommunicationLogResource extends Resource
{
    protected static ?string $model = CommunicationLog::class;

    protected static ?string $navigationLabel = 'Email Log';

    protected static ?string $modelLabel = 'email';

    protected static ?string $slug = 'email-log';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static UnitEnum|string|null $navigationGroup = 'Communication';

    protected static ?int $navigationSort = 6;

    /**
     * CommunicationLog isn't BelongsToTenant (platform mail has no tenant), so scope explicitly.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forTenant((int) auth('tenant')->user()?->tenant_id);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime()->sortable(),
                TextColumn::make('recipient_email')
                    ->label('Recipient')
                    ->description(fn (CommunicationLog $record): ?string => $record->recipient_name)
                    ->searchable(['recipient_email', 'recipient_name']),
                TextColumn::make('type')->badge()->color('gray')->formatStateUsing(fn (string $state): string => CommunicationLog::typeLabel($state)),
                TextColumn::make('subject')->limit(60)->placeholder('—')->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('error')->limit(50)->placeholder('—')->wrap(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options([CommunicationLog::STATUS_SENT => 'Sent', CommunicationLog::STATUS_FAILED => 'Failed']),
                SelectFilter::make('type')->options(fn (): array => static::getEloquentQuery()
                    ->distinct()
                    ->orderBy('type')
                    ->pluck('type')
                    ->mapWithKeys(fn (string $type): array => [$type => CommunicationLog::typeLabel($type)])
                    ->all()),
                Filter::make('date')
                    ->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('resend')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (CommunicationLog $record): bool => $record->isResendable() && Gate::allows('resend', $record))
                    ->requiresConfirmation()
                    ->modalDescription(fn (CommunicationLog $record): string => "Send this email to {$record->recipient_email} again?")
                    ->action(function (CommunicationLog $record): void {
                        if (! app(TenantMailer::class)->resend($record)) {
                            Notification::make()->danger()->title('The email was not sent')->body('Check the error on the entry and your mail settings.')->send();

                            return;
                        }

                        Notification::make()->success()->title('Email sent')->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('resendSelected')
                    ->label('Resend failed')
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->modalDescription('Send the failed emails among those selected again.')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        $resendable = $records->filter(fn (CommunicationLog $record): bool => $record->isResendable() && Gate::allows('resend', $record));
                        $sent = $resendable->filter(fn (CommunicationLog $record): bool => app(TenantMailer::class)->resend($record))->count();

                        Notification::make()
                            ->success()
                            ->title("{$sent} of {$resendable->count()} failed emails sent")
                            ->send();
                    }),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('recipient_email')->label('Recipient'),
            TextEntry::make('recipient_name')->label('Name')->placeholder('—'),
            TextEntry::make('type')->formatStateUsing(fn (string $state): string => CommunicationLog::typeLabel($state)),
            TextEntry::make('status')->badge()->color(fn (string $state): string => StatusColor::for($state)),
            TextEntry::make('subject')->placeholder('—')->columnSpanFull(),
            TextEntry::make('error')->placeholder('—')->columnSpanFull(),
            TextEntry::make('attempts'),
            TextEntry::make('sent_at')->dateTime()->placeholder('—'),
        ])->columns(2);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCommunicationLogs::route('/'),
        ];
    }
}
