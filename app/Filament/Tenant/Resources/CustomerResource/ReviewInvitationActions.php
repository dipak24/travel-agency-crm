<?php

namespace App\Filament\Tenant\Resources\CustomerResource;

use App\Jobs\SendReviewInvitation;
use App\Models\Booking;
use App\Models\Customer;
use App\Services\ReviewRequests;
use App\Support\CommunicationAccess;
use App\Support\StatusColor;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Asking customers for a review, from the customer list and a customer's page. An invitation is
 * about a completed trip, so it is only offered for customers who have one. The reviews themselves
 * are written on outside sites, so only the invitation is tracked: sent, failed, or link opened.
 */
class ReviewInvitationActions
{
    private const STATUSES = ['not_sent' => 'Not sent', 'sent' => 'Sent', 'failed' => 'Failed', 'opened' => 'Opened'];

    private const NO_REVIEW_SITE = 'Add a review site under Communication → Reviews first.';

    public static function column(): TextColumn
    {
        return TextColumn::make('review_invitation')
            ->label('Review invitation')
            ->visible(fn (): bool => static::allowed())
            ->badge()
            ->state(fn (Customer $record): ?string => $record->latestCompletedBooking?->reviewInvitationStatus())
            ->formatStateUsing(fn (string $state): string => self::STATUSES[$state])
            ->color(fn (string $state): string => StatusColor::for($state))
            ->description(fn (Customer $record): ?string => $record->latestCompletedBooking?->review_requested_at?->format('j M Y'))
            ->placeholder('No completed trip')
            ->toggleable();
    }

    public static function filter(): SelectFilter
    {
        return SelectFilter::make('review_invitation')
            ->label('Completed trip / review')
            ->visible(fn (): bool => static::allowed())
            ->options(['any' => 'Has a completed trip', ...self::STATUSES])
            ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                ? $query
                : $query->whereHas('latestCompletedBooking', fn (Builder $query) => $query->withReviewInvitation($data['value'])));
    }

    public static function action(): Action
    {
        return Action::make('sendReviewInvitation')
            ->label('Send review invitation')
            ->icon('heroicon-o-star')
            ->visible(fn (Customer $record): bool => static::allowed() && filled($record->email) && $record->latestCompletedBooking !== null)
            ->disabled(fn (): bool => ! static::hasReviewSites())
            ->tooltip(fn (): ?string => static::hasReviewSites() ? null : self::NO_REVIEW_SITE)
            ->modalHeading('Send review invitation')
            ->modalDescription(fn (Customer $record): string => "Email the review links to {$record->email}.")
            ->modalSubmitActionLabel('Send invitation')
            ->schema(fn (Customer $record): array => [
                Select::make('booking_id')
                    ->label('Trip')
                    ->options(static::completedTrips($record)->mapWithKeys(fn (Booking $booking): array => [
                        $booking->id => "{$booking->trip_name} ({$booking->booking_number})"
                            .($booking->review_requested_at ? " · invited {$booking->review_requested_at->format('j M Y')}" : ''),
                    ]))
                    // The newest trip not asked about yet.
                    ->default(static::completedTrips($record)->firstWhere('review_requested_at', null)?->id
                        ?? static::completedTrips($record)->first()?->id)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (Customer $record, array $data): void {
                $booking = $record->bookings()->where('status', 'completed')->findOrFail($data['booking_id']);

                if (! app(ReviewRequests::class)->send($booking)) {
                    Notification::make()->danger()->title('Invitation failed to send')->body('See Communication → Email Log for the reason.')->send();

                    return;
                }

                Notification::make()->success()->title('Invitation sent')->send();
            });
    }

    public static function bulkAction(): BulkAction
    {
        return BulkAction::make('sendReviewInvitations')
            ->label('Send review invitations')
            ->icon('heroicon-o-star')
            ->visible(fn (): bool => static::allowed())
            ->disabled(fn (): bool => ! static::hasReviewSites())
            ->tooltip(fn (): ?string => static::hasReviewSites() ? null : self::NO_REVIEW_SITE)
            ->requiresConfirmation()
            ->modalDescription('Each selected customer is asked about their newest completed trip that has not had an invitation. Customers without one are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                $bookingIds = $records
                    ->filter(fn (Customer $customer): bool => filled($customer->email))
                    ->map(fn (Customer $customer): ?int => static::completedTrips($customer)->firstWhere('review_requested_at', null)?->id)
                    ->filter();

                $bookingIds->each(fn (int $bookingId) => SendReviewInvitation::dispatch($bookingId));

                $skipped = $records->count() - $bookingIds->count();

                Notification::make()
                    ->success()
                    ->title($bookingIds->count().' '.Str::plural('invitation', $bookingIds->count()).' queued')
                    ->body($skipped > 0 ? "{$skipped} skipped." : null)
                    ->send();
            });
    }

    /**
     * @return Collection<int, Booking> newest first
     */
    private static function completedTrips(Customer $customer): Collection
    {
        return $customer->bookings()->where('status', 'completed')->latest('completed_at')->latest('id')->get();
    }

    private static function allowed(): bool
    {
        $user = auth('tenant')->user();

        return once(fn (): bool => CommunicationAccess::allows($user));
    }

    private static function hasReviewSites(): bool
    {
        $tenantId = (int) auth('tenant')->user()?->tenant_id;

        return once(fn (): bool => app(ReviewRequests::class)->hasChannels($tenantId));
    }
}
