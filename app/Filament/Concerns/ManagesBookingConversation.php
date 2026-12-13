<?php

namespace App\Filament\Concerns;

use App\Models\BookingMessage;
use App\Services\BookingConversation;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use LogicException;

/**
 * The actions behind the thread in resources/views/filament/bookings/conversation.blade.php, for
 * the staff booking page and the customer's own.
 */
trait ManagesBookingConversation
{
    /**
     * True on the staff side: they reply and move requests on; customers write and ask.
     */
    public function answersRequests(): bool
    {
        return false;
    }

    public function sendMessageAction(): Action
    {
        return Action::make('sendMessage')
            ->label(fn (): string => $this->answersRequests() ? 'Reply' : 'Send a message')
            ->icon('heroicon-m-chat-bubble-left-ellipsis')
            ->modalSubmitActionLabel('Send')
            ->schema([
                Select::make('type')
                    ->label('What is this?')
                    ->options(array_diff_key(BookingMessage::TYPES, ['addon' => true]))
                    ->default('message')
                    ->selectablePlaceholder(false)
                    ->required()
                    ->visible(fn (): bool => ! $this->answersRequests()),
                Textarea::make('body')->limit(BookingMessage::MAX_LENGTH)
                    ->label('Message')
                    ->required()

                    ->rows(5),
            ])
            ->action(function (array $data): void {
                $conversation = app(BookingConversation::class);

                if ($this->answersRequests()) {
                    $conversation->fromStaff($this->getRecord(), auth('tenant')->user(), $data['body']);
                } else {
                    $conversation->fromCustomer($this->getRecord(), auth('customer')->user(), $data['body'], $data['type']);
                }

                Notification::make()->title('Message sent')->success()->send();
            });
    }

    public function requestStatusAction(): Action
    {
        return Action::make('requestStatus')
            ->label('Change status')
            ->icon('heroicon-m-check-circle')
            ->size('sm')
            ->link()
            ->modalDescription('The customer sees the new status in the conversation. Approving an add-on request adds it to the price. Approving a cancellation request cancels the booking and frees its seats; invoices and payments are not refunded.')
            ->schema([
                Select::make('status')->options(BookingMessage::STATUSES)->required(),
            ])
            ->action(function (array $arguments, array $data): void {
                abort_unless($this->answersRequests(), 403);

                $request = $this->getRecord()->messages()->find($arguments['message'] ?? null);

                if ($request === null) {
                    Notification::make()->title('That request is not part of this booking.')->danger()->send();

                    return;
                }

                try {
                    app(BookingConversation::class)->setRequestStatus($request, $data['status'], auth('tenant')->user());
                } catch (LogicException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                $this->afterRequestStatusChange($request->refresh());
            });
    }

    /**
     * Lets a page with an open form bring it up to date.
     */
    protected function afterRequestStatusChange(BookingMessage $request): void {}

    public function markConversationRead(): void
    {
        $this->answersRequests()
            ? app(BookingConversation::class)->markReadByStaff($this->getRecord())
            : app(BookingConversation::class)->markReadByCustomer($this->getRecord());
    }
}
