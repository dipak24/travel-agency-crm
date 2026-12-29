<?php

namespace App\Services;

use App\Enums\BookingType;
use App\Models\Booking;
use App\Models\BookingIncludeExclude;
use App\Models\BookingWaitlist;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Lead;
use App\Models\Package;
use App\Models\TenantUser;
use App\Services\Auth\AccountSetupLinks;
use App\Services\Auth\TooManyAccountLinkRequests;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;

/**
 * Turns a lead into a booking. This is where a lead gets a customer account: the one already linked,
 * else the agency's customer with the same email, else a new one (who is emailed a portal setup
 * link). A customer can have any number of leads and bookings.
 */
class LeadConversion
{
    public function convert(
        Lead $lead,
        ?int $packageId = null,
        ?FixedDeparture $fixedDeparture = null,
        ?TenantUser $staff = null,
    ): Booking {
        $newCustomer = null;

        $booking = DB::transaction(function () use ($lead, $packageId, $fixedDeparture, $staff, &$newCustomer): Booking {
            $lockedLead = Lead::query()->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedLead->status === 'won') {
                throw new LogicException('This lead has already been converted.');
            }

            if (app(TenantContext::class)->id() !== $lockedLead->tenant_id) {
                throw new LogicException('The lead must belong to the current tenant.');
            }

            $package = $packageId === null ? null : Package::query()->findOrFail($packageId);

            if ($fixedDeparture !== null && $fixedDeparture->tenant_id !== $lockedLead->tenant_id) {
                throw new LogicException('The fixed departure must belong to the lead tenant.');
            }

            if ($fixedDeparture !== null && $package !== null && $fixedDeparture->package_id !== $package->id) {
                throw new LogicException('The fixed departure must belong to the selected package.');
            }

            if ($staff !== null && $staff->tenant_id !== $lockedLead->tenant_id) {
                throw new LogicException('The staff member must belong to the lead tenant.');
            }

            if ($fixedDeparture !== null) {
                app(FixedDepartureCapacity::class)->reserve($fixedDeparture, $lockedLead->pax_count);
            }

            $package ??= $fixedDeparture?->package;

            $customer = $this->customerFor($lockedLead, $staff);
            $newCustomer = $customer->wasRecentlyCreated ? $customer : null;

            $bookingType = match (true) {
                $fixedDeparture !== null => BookingType::FixedGroup,
                $package !== null && $lockedLead->pax_count > 1 => BookingType::PrivateGroup,
                default => BookingType::Individual,
            };

            // The same package, departure and traveller rules as any other new booking.
            app(BookingSchedule::class)->normalize([
                'booking_type' => $bookingType,
                'package_id' => $package?->id,
                'fixed_departure_id' => $fixedDeparture?->id,
                'pax_count' => $lockedLead->pax_count,
            ]);

            $booking = Booking::query()->create([
                'lead_id' => $lockedLead->id,
                'customer_id' => $customer->id,
                'package_id' => $package?->id,
                'fixed_departure_id' => $fixedDeparture?->id,
                'booking_type' => $bookingType,
                'trip_name' => $package?->name ?? $lockedLead->destination ?? 'Custom trip',
                'booked_itinerary' => $package?->itineraryHtml(),
                'start_date' => $fixedDeparture?->start_date,
                'end_date' => $fixedDeparture?->end_date,
                'duration_days' => $package?->duration_days,
                'pax_count' => $lockedLead->pax_count,
                'status' => 'pending',
                'per_person_price' => app(BookingPricing::class)->defaultPerPersonPrice($package, $fixedDeparture),
                'created_by_staff_id' => $staff?->id,
            ]);

            $booking->ensureLeadTraveller();

            if ($package !== null) {
                BookingIncludeExclude::syncRows($booking, BookingIncludeExclude::rowsFromPackage($package));
            }

            app(BookingPricing::class)->recalculate($booking);

            $lockedLead->update([
                'customer_id' => $customer->id,
                'status' => 'won',
            ]);

            BookingWaitlist::query()->where('lead_id', $lockedLead->id)->whereNull('customer_id')->update(['customer_id' => $customer->id]);

            app(AgencyAlert::class)->booking($booking);

            return $booking;
        });

        if ($newCustomer !== null) {
            $this->invite($newCustomer);
        }

        return $booking;
    }

    /**
     * The account a conversion of this lead would use, or null when it would create one.
     */
    public function existingCustomer(Lead $lead): ?Customer
    {
        if ($lead->customer !== null) {
            return $lead->customer;
        }

        return blank($lead->email) ? null : Customer::query()->where('email', $lead->email)->first();
    }

    /**
     * @throws LogicException when an account is needed but can't be created.
     */
    private function customerFor(Lead $lead, ?TenantUser $staff): Customer
    {
        $existing = $this->existingCustomer($lead);

        if ($existing !== null) {
            return $existing;
        }

        if (blank($lead->email)) {
            throw new LogicException('Add an email address to this lead before converting it.');
        }

        if ($staff !== null && ! Gate::forUser($staff)->allows('create', Customer::class)) {
            throw new LogicException('You do not have permission to create customer accounts.');
        }

        $mobileIsTaken = $lead->mobile_number !== null && Customer::query()
            ->where('mobile_dial_code', $lead->mobile_dial_code)
            ->where('mobile_number', $lead->mobile_number)
            ->exists();

        // createOrFirst: two leads with the same email converted at once still share one account.
        return Customer::query()->createOrFirst(['email' => $lead->email], [
            'full_name' => $lead->full_name ?: Str::before($lead->email, '@'),
            'mobile_dial_code' => $mobileIsTaken ? null : $lead->mobile_dial_code,
            'mobile_number' => $mobileIsTaken ? null : $lead->mobile_number,
            'type' => 'individual',
            'country_of_residence_id' => $lead->country_id,
        ]);
    }

    /**
     * The conversion stands even if the setup link can't be sent; staff can resend it.
     */
    private function invite(Customer $customer): void
    {
        try {
            app(AccountSetupLinks::class)->sendCustomerLink($customer);
        } catch (TooManyAccountLinkRequests) {
        }
    }
}
