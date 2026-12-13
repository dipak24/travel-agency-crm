<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingAddon;
use App\Models\BookingMessage;
use App\Models\Customer;
use App\Models\TenantUser;
use App\Notifications\BookingMessageReceived;
use App\Services\Mail\TenantMailer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Sends the messages and requests on a booking and answers them. Each side gets one email for a
 * run of messages it hasn't read yet, not one per message.
 */
class BookingConversation
{
    public function fromCustomer(Booking $booking, Customer $customer, string $body, string $type = 'message', ?BookingAddon $addon = null, bool $notify = true): BookingMessage
    {
        $alreadyWaiting = $booking->messages()->unreadByStaff()->exists();

        $message = $booking->messages()->create([
            'sender_type' => BookingMessage::FROM_CUSTOMER,
            'sender_id' => $customer->getKey(),
            'sender_name' => $customer->full_name,
            'body' => trim($body),
            'type' => $type,
            'status' => $type === 'message' ? null : 'pending',
            'booking_addon_id' => $addon?->getKey(),
        ]);

        if ($notify && ! $alreadyWaiting) {
            foreach ($this->staffToAlert($booking) as $staff) {
                app(TenantMailer::class)->send($booking->tenant_id, $staff, new BookingMessageReceived($message));
            }
        }

        return $message;
    }

    public function fromStaff(Booking $booking, TenantUser $staff, string $body): BookingMessage
    {
        $alreadyWaiting = $booking->messages()->unreadByCustomer()->exists();

        // Replying means the thread has been seen.
        $this->markReadByStaff($booking);

        $message = $booking->messages()->create([
            'sender_type' => BookingMessage::FROM_STAFF,
            'sender_id' => $staff->getKey(),
            'sender_name' => $staff->name,
            'body' => trim($body),
            'type' => 'message',
        ]);

        if (! $alreadyWaiting && $booking->customer !== null) {
            app(TenantMailer::class)->send($booking->tenant_id, $booking->customer, new BookingMessageReceived($message));
        }

        return $message;
    }

    /**
     * Moves a request on and says so in the thread. Approving an add-on request approves the
     * add-on itself and re-prices the booking; approving a cancellation request cancels the
     * booking, after which that request can't be changed.
     */
    public function setRequestStatus(BookingMessage $request, string $status, TenantUser $staff): void
    {
        if ($request->status === null || $request->status === $status || ! isset(BookingMessage::STATUSES[$status])) {
            return;
        }

        $cancels = $request->type === 'cancellation';

        if ($cancels && $request->status === 'approved') {
            throw new LogicException('This cancellation has already been approved.');
        }

        if ($cancels && $status === 'approved' && $request->booking->status === 'completed') {
            throw new LogicException('A completed booking can\'t be cancelled.');
        }

        DB::transaction(function () use ($request, $status, $staff, $cancels): void {
            $request->update(['status' => $status]);
            $booking = $request->booking;

            if (in_array($status, ['approved', 'rejected'], true) && $request->booking_addon_id !== null) {
                $booking->addons()->find($request->booking_addon_id)?->update(['status' => $status]);
                app(BookingPricing::class)->recalculate($booking);
            }

            if ($cancels && $status === 'approved') {
                app(BookingCancellation::class)->cancel($booking);
            }

            $this->fromStaff($booking, $staff, 'Your '.mb_strtolower(BookingMessage::TYPES[$request->type]).' is now '.mb_strtolower(BookingMessage::STATUSES[$status]).'.');
        });
    }

    public function markReadByStaff(Booking $booking): void
    {
        $booking->messages()->unreadByStaff()->update(['read_by_staff_at' => now()]);
    }

    public function markReadByCustomer(Booking $booking): void
    {
        $booking->messages()->unreadByCustomer()->update(['read_by_customer_at' => now()]);
    }

    /**
     * Whoever created the booking; with nobody on it (an online booking), the agency's owners.
     *
     * @return Collection<int, TenantUser>
     */
    private function staffToAlert(Booking $booking): Collection
    {
        if ($booking->createdByStaff !== null) {
            return collect([$booking->createdByStaff]);
        }

        $previousTeam = getPermissionsTeamId();
        setPermissionsTeamId($booking->tenant_id);

        try {
            return TenantUser::query()
                ->where('tenant_id', $booking->tenant_id)
                ->whereHas('roles', fn ($query) => $query->where('name', 'Tenant Owner'))
                ->get();
        } finally {
            setPermissionsTeamId($previousTeam);
        }
    }
}
