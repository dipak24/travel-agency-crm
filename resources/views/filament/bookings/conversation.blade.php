@php
    use App\Models\BookingMessage;
    use App\Support\StatusColor;

    $booking = $getRecord();
    $messages = $booking->messages()->orderBy('id')->get();
    $staffSide = $this->answersRequests();
    $mine = $staffSide ? BookingMessage::FROM_STAFF : BookingMessage::FROM_CUSTOMER;
@endphp

{{-- On the staff page the thread sits in a tab, so it counts as read only once that tab is open. --}}
<div class="bk-stack" @if ($staffSide) x-data x-effect="$store.formTab === 'conversation' && $wire.markConversationRead()" @endif>
    @forelse ($messages as $message)
        <div @class(['bk-message', 'bk-mine' => $message->sender_type === $mine]) wire:key="message-{{ $message->id }}">
            <div class="bk-bubble">
                <div class="bk-actions bk-muted">
                    <strong>{{ $message->sender_name }}</strong>
                    <span>{{ $message->created_at->format('j M Y H:i') }}</span>
                    @if ($message->status)
                        <span>{{ BookingMessage::TYPES[$message->type] }}</span>
                        <x-filament::badge :color="StatusColor::for($message->status)">{{ BookingMessage::STATUSES[$message->status] }}</x-filament::badge>
                    @endif
                </div>
                <p class="bk-body">{{ $message->body }}</p>
                @if ($staffSide && $message->status)
                    <div>{{ ($this->requestStatusAction)(['message' => $message->id]) }}</div>
                @endif
            </div>
        </div>
    @empty
        <p class="bk-muted">No messages yet.</p>
    @endforelse

    <div>{{ $this->sendMessageAction }}</div>
</div>
