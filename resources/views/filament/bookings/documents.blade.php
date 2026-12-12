@php
    use App\Models\BookingDocument;
    use App\Support\StatusColor;

    $booking = $getRecord();
    $travelers = $booking->travelers()->with('documents')->orderBy('id')->get();
    $required = array_values(array_diff($booking->requiredDocumentTypes(), ['other']));
    $unassigned = $booking->documents()->whereNull('booking_traveler_id')->where('doc_type', '!=', 'other')->get();

    $groups = $travelers->map(fn ($traveler) => [
        'traveller' => $traveler->id,
        'name' => $traveler->name,
        'status' => $traveler->document_status,
        'checklist' => $traveler->documentChecklist($required),
    ]);

    // Staff keep booking-wide "Other" files here; customers have their own card for those.
    $bookingWide = $booking->documents()->whereNull('booking_traveler_id')
        ->when(! $this->canReviewDocuments(), fn ($query) => $query->where('doc_type', '!=', 'other'))
        ->get();

    if ($this->canReviewDocuments() || $unassigned->isNotEmpty()) {
        $types = $this->canReviewDocuments() ? ['other', ...$bookingWide->pluck('doc_type')->all()] : $bookingWide->pluck('doc_type')->all();
        $groups->push([
            'traveller' => null,
            'name' => 'Booking files',
            'status' => null,
            'checklist' => collect($types)->unique()
                ->mapWithKeys(fn (string $type) => [$type => $bookingWide->where('doc_type', $type)->values()])
                ->all(),
        ]);
    }
@endphp

<div class="bk-stack">
    @if ($travelers->isEmpty())
        <p class="bk-muted">Add a traveller to see which documents are needed.</p>
    @endif

    @foreach ($groups as $group)
        <div class="bk-card" wire:key="documents-{{ $group['traveller'] ?? 'booking' }}">
            <div class="bk-card-head">
                <span>{{ $group['name'] }}</span>
                <span class="bk-actions">
                    @if ($group['traveller'] && method_exists($this, 'editTravellerAction'))
                        {{ ($this->editTravellerAction)(['traveller' => $group['traveller']]) }}
                    @endif
                    @if ($group['status'])
                        <x-filament::badge :color="StatusColor::for($group['status'])">{{ BookingDocument::STATUSES[$group['status']] }}</x-filament::badge>
                    @endif
                </span>
            </div>

            <ul>
                @forelse ($group['checklist'] as $type => $documents)
                    @php($status = BookingDocument::statusOf($documents))
                    <li class="bk-item" wire:key="documents-{{ $group['traveller'] ?? 'booking' }}-{{ $type }}">
                        <div class="bk-row">
                            <span>
                                {{ BookingDocument::TYPES[$type] ?? $type }}
                                @unless (in_array($type, $required, true))
                                    <span class="bk-muted">(optional)</span>
                                @endunless
                            </span>
                            <span class="bk-actions">
                                <x-filament::badge :color="StatusColor::for($status)">{{ BookingDocument::STATUSES[$status] }}</x-filament::badge>
                                {{ ($this->uploadDocumentAction)(['traveller' => $group['traveller'], 'type' => $type]) }}
                            </span>
                        </div>

                        @foreach ($documents as $document)
                            <div class="bk-row bk-file" wire:key="document-{{ $document->id }}">
                                <span class="bk-muted">
                                    Uploaded {{ $document->created_at->diffForHumans() }} · {{ BookingDocument::STATUSES[$document->status] ?? $document->status }}
                                    @if ($document->status === BookingDocument::STATUS_REJECTED && filled($document->rejection_reason))
                                        <span class="bk-danger">Note: {{ $document->rejection_reason }}</span>
                                    @endif
                                </span>
                                <span class="bk-actions">
                                    {{ ($this->downloadDocumentAction)(['document' => $document->id]) }}
                                    @if ($this->canReviewDocuments())
                                        @if ($document->status !== BookingDocument::STATUS_VERIFIED)
                                            {{ ($this->verifyDocumentAction)(['document' => $document->id]) }}
                                        @endif
                                        @if ($document->status !== BookingDocument::STATUS_REJECTED)
                                            {{ ($this->rejectDocumentAction)(['document' => $document->id]) }}
                                        @endif
                                        {{ ($this->deleteDocumentAction)(['document' => $document->id]) }}
                                    @endif
                                </span>
                            </div>
                        @endforeach
                    </li>
                @empty
                    <li class="bk-item bk-muted">No documents are required.</li>
                @endforelse
            </ul>
        </div>
    @endforeach
</div>
