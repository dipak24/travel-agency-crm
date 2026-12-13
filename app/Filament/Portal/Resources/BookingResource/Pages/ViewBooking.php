<?php

namespace App\Filament\Portal\Resources\BookingResource\Pages;

use App\Filament\Concerns\ManagesBookingConversation;
use App\Filament\Concerns\ManagesBookingDocuments;
use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Portal\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource as TenantBookingResource;
use App\Models\Booking;
use App\Models\Service;
use App\Services\BookingAddonRequest;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use LogicException;

class ViewBooking extends ViewRecord
{
    use ManagesBookingConversation, ManagesBookingDocuments;

    protected static string $resource = BookingResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // The thread is part of this page, so opening it reads the replies.
        $this->markConversationRead();
    }

    protected function documentUploader(): string
    {
        return auth('customer')->user()->email;
    }

    public function editTravellerAction(): Action
    {
        return Action::make('editTraveller')
            ->label('Edit details')
            ->icon('heroicon-m-pencil-square')
            ->size('sm')
            ->link()
            ->modalHeading('Traveller details')
            ->fillForm(fn (array $arguments): array => $this->getRecord()->travelers()->find($arguments['traveller'] ?? null)?->only([
                'name', 'email', 'mobile_dial_code', 'mobile_number', 'dob', 'nationality_id', 'address',
            ]) ?? [])
            ->schema($this->travellerFields())
            ->action(function (array $arguments, array $data): void {
                $traveler = $this->getRecord()->travelers()->find($arguments['traveller'] ?? null);

                if ($traveler === null) {
                    Notification::make()->title('That traveller is not part of this booking.')->danger()->send();

                    return;
                }

                $traveler->update($data);

                Notification::make()->title('Traveller updated')->success()->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private function travellerFields(): array
    {
        return [
            TextInput::make('name')->label('Full name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255),
            PhoneInput::preselectedBy(
                CountrySelect::make('nationality_id', nationality: true)->label('Nationality')->required(),
                fn (): array => ['mobile'],
            ),
            PhoneInput::make('mobile', 'Mobile number'),
            DatePicker::make('dob')->label('Date of birth')->native(false)->maxDate(today()),
            Textarea::make('address')->limit(500)->rows(2),
        ];
    }

    protected function getHeaderActions(): array
    {
        // Uploading documents and the note to staff live on their own cards in the infolist
        // (BookingResource::uploadDocumentsAction()/editNoteAction()), next to what they change.
        return [
            Action::make('requestAddon')
                ->label('Request add-on')
                ->icon('heroicon-o-plus-circle')
                ->visible(fn (): bool => Service::query()->where('is_active', true)->exists())
                ->form([
                    Select::make('service_id')
                        ->label('Add-on service')
                        ->options(fn (Booking $record): array => TenantBookingResource::serviceOptions($record->package_id))
                        ->searchable()
                        ->required(),
                    TextInput::make('quantity')->numeric()->integer()->minValue(1)->maxValue(100)->default(1)->required(),
                ])
                ->action(function (Booking $record, array $data): void {
                    $service = Service::query()->where('is_active', true)->find($data['service_id']);

                    if (! $service) {
                        Notification::make()->title('That add-on is no longer available.')->danger()->send();

                        return;
                    }

                    try {
                        app(BookingAddonRequest::class)->request(
                            $record,
                            $service,
                            (int) $data['quantity'],
                            auth('customer')->user()->email,
                        );
                    } catch (LogicException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Add-on requested — pending staff approval')->success()->send();
                }),
            Action::make('addTravelers')
                ->label('Add travelers')
                ->icon('heroicon-o-user-plus')
                ->visible(fn (Booking $record): bool => $this->travellerPlaces($record) > 0)
                ->form([
                    Repeater::make('travelers')
                        ->maxItems(fn (Booking $record): int => max(1, $this->travellerPlaces($record)))
                        ->label('Travelers')
                        ->schema($this->travellerFields())
                        ->columns(2)
                        ->addActionLabel('Add another traveler')
                        ->minItems(1)
                        ->defaultItems(1),
                ])
                ->action(function (Booking $record, array $data): void {
                    if (count($data['travelers']) > $this->travellerPlaces($record)) {
                        Notification::make()->title('This booking only has room for '.$this->travellerPlaces($record).' more traveller(s).')->danger()->send();

                        return;
                    }

                    foreach ($data['travelers'] as $traveler) {
                        $record->travelers()->create([
                            'name' => $traveler['name'],
                            'email' => $traveler['email'],
                            'mobile_dial_code' => $traveler['mobile_dial_code'] ?? null,
                            'mobile_number' => $traveler['mobile_number'] ?? null,
                            'dob' => $traveler['dob'] ?? null,
                            'nationality_id' => $traveler['nationality_id'],
                            'address' => $traveler['address'] ?? null,
                        ]);
                    }

                    Notification::make()->title('Travelers added')->success()->send();
                }),
        ];
    }

    private function travellerPlaces(Booking $booking): int
    {
        return max(0, $booking->pax_count - $booking->travelers()->count());
    }
}
