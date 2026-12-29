<?php

use App\Models\Booking;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['name' => 'Himalayan Trails', 'slug' => 'himalayan-trails']);
    app(TenantContext::class)->set($this->tenant);
    $this->travelTo('2026-03-01 10:00:00');
});

it('numbers each agency separately and never reuses a number', function () {
    $first = Booking::factory()->create();
    $second = Booking::factory()->create();
    $second->forceDelete();
    $third = Booking::factory()->create();

    $other = Tenant::factory()->create(['name' => 'Lakeside Tours', 'slug' => 'lakeside-tours']);
    app(TenantContext::class)->set($other);
    $theirs = Booking::factory()->create();

    expect([$first->booking_number, $second->booking_number, $third->booking_number, $theirs->booking_number])
        ->toBe(['BK-2026-000001', 'BK-2026-000002', 'BK-2026-000003', 'BK-2026-000001']);
});

it('restarts the sequence each year in the agency timezone', function () {
    $this->tenant->update(['timezone' => 'Asia/Kathmandu']);
    Booking::factory()->create();

    // 20:00 UTC on New Year's Eve is already 1 January in Kathmandu.
    $this->travelTo('2026-12-31 20:00:00');

    expect(Booking::factory()->create()->booking_number)->toBe('BK-2027-000001');
});
