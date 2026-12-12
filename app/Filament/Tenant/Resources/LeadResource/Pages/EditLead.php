<?php

namespace App\Filament\Tenant\Resources\LeadResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Tenant\Resources\LeadResource;
use App\Models\FixedDeparture;
use App\Models\Lead;
use App\Models\Package;
use App\Services\BookingSchedule;
use App\Services\LeadConversion;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use LogicException;

class EditLead extends EditRecord
{
    use HasFullWidthForm;

    protected static string $resource = LeadResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->getRecord()->markAsOpened();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('convert')
                ->label('Convert to booking')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(fn (Lead $record): bool => $record->status !== 'won' && LeadResource::can('update', $record))
                ->modalDescription(function (Lead $record): string {
                    $customer = app(LeadConversion::class)->existingCustomer($record);

                    return match (true) {
                        $customer !== null => "The booking will be added to the existing customer {$customer->full_name} ({$customer->email}).",
                        filled($record->email) => "A new customer account will be created for {$record->email}, and a portal setup link emailed to them. Save any changes to this lead first.",
                        default => 'Add an email address to this lead and save it before converting.',
                    };
                })
                ->form([
                    Select::make('package_id')
                        ->label('Package')
                        ->options(fn (): array => Package::query()->published()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable(),
                    Select::make('fixed_departure_id')
                        ->label('Fixed departure')
                        ->options(fn (): array => FixedDeparture::query()
                            ->with('package')
                            ->whereIn('status', ['open', 'full'])
                            ->whereDate('start_date', '>', BookingSchedule::today())
                            ->whereHas('package', fn (Builder $query): Builder => $query->published())
                            ->get()
                            ->mapWithKeys(fn (FixedDeparture $departure): array => [
                                $departure->id => sprintf('%s - %s', $departure->package?->name, $departure->start_date?->toDateString()),
                            ])
                            ->all())
                        ->searchable(),
                ])
                ->action(function (Lead $record, array $data): void {
                    $fixedDeparture = isset($data['fixed_departure_id'])
                        ? FixedDeparture::query()->findOrFail($data['fixed_departure_id'])
                        : null;
                    $packageId = isset($data['package_id']) ? (int) $data['package_id'] : null;

                    try {
                        app(LeadConversion::class)->convert(
                            $record,
                            $packageId,
                            $fixedDeparture,
                            auth('tenant')->user(),
                        );
                    } catch (ValidationException|LogicException $exception) {
                        Notification::make()->danger()->title('Could not convert this lead')->body($exception->getMessage())->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title('Lead converted to booking')
                        ->send();
                }),
        ];
    }
}
