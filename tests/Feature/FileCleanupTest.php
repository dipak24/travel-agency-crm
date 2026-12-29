<?php

use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\Customer;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

function cleanupTenant(array $attributes = [], string $slug = 'file-travel'): Tenant
{
    foreach ($attributes as $path) {
        Storage::disk('public')->put($path, 'x');
    }

    return Tenant::factory()->create(['name' => $slug, 'slug' => $slug, ...$attributes]);
}

function cleanupDocument(Booking $booking, string $path, array $attributes = []): BookingDocument
{
    Storage::disk('local')->put($path, 'x');

    return $booking->documents()->create(['doc_type' => 'passport', 'file_path' => $path, 'status' => 'uploaded', 'uploaded_by' => 'a@b.test', ...$attributes]);
}

function cleanupBooking(): Booking
{
    app(TenantContext::class)->set(cleanupTenant());

    return Booking::query()->create(['customer_id' => Customer::factory()->create()->id, 'trip_name' => 'Trek']);
}

it('deletes the old file once its replacement or removal is saved', function (?string $replacement) {
    $tenant = cleanupTenant(['logo' => 'tenant-logos/old.png']);

    $tenant->update(['logo' => $replacement]);

    Storage::disk('public')->assertMissing('tenant-logos/old.png');
})->with(['replaced' => 'tenant-logos/new.png', 'cleared' => null]);

it('keeps the old file when saving the replacement is rolled back', function () {
    $tenant = cleanupTenant(['logo' => 'tenant-logos/old.png']);

    try {
        DB::transaction(function () use ($tenant): void {
            $tenant->update(['logo' => 'tenant-logos/new.png']);

            throw new RuntimeException('save failed');
        });
    } catch (RuntimeException) {
    }

    Storage::disk('public')->assertExists('tenant-logos/old.png');
});

it('keeps a file another record still uses', function () {
    $tenant = cleanupTenant(['logo' => 'tenant-logos/shared.png']);
    cleanupTenant(['logo' => 'tenant-logos/shared.png'], 'second-travel');

    $tenant->update(['logo' => null]);

    Storage::disk('public')->assertExists('tenant-logos/shared.png');
});

it('ignores a file that is already missing', function () {
    $tenant = Tenant::factory()->create(['name' => 'Gone', 'slug' => 'gone', 'logo' => 'tenant-logos/never-there.png']);

    $tenant->update(['logo' => null]);

    expect($tenant->refresh()->logo)->toBeNull();
});

it('keeps the files of a soft-deleted record', function () {
    $tenant = cleanupTenant(['logo' => 'tenant-logos/kept.png']);

    $tenant->delete();

    Storage::disk('public')->assertExists('tenant-logos/kept.png');
});

it('deletes a removed traveller\'s document files', function () {
    $booking = cleanupBooking();
    $traveler = $booking->travelers()->create(['name' => 'Traveller']);
    cleanupDocument($booking, 'booking-documents/visa.pdf', ['booking_traveler_id' => $traveler->id]);

    $traveler->delete();

    Storage::disk('local')->assertMissing('booking-documents/visa.pdf');
    expect(BookingDocument::query()->count())->toBe(0);
});

it('deletes uploads that go over the "other documents" limit', function () {
    $booking = cleanupBooking();
    $paths = collect(range(1, BookingDocument::MAX_OTHER_FILES + 1))->map(fn (int $number): string => "booking-documents/{$number}.pdf");
    $paths->each(fn (string $path) => Storage::disk('local')->put($path, 'x'));

    BookingDocument::addCustomerUploads($booking, ['other' => $paths->all()], 'a@b.test');

    Storage::disk('local')->assertMissing($paths->last());
    Storage::disk('local')->assertExists($paths->first());
});

it('prunes only old files that no record refers to, and only when asked to delete', function () {
    cleanupTenant(['logo' => 'tenant-logos/used.png']);
    foreach (['tenant-logos/orphan.png', 'tenant-logos/fresh.png'] as $path) {
        Storage::disk('public')->put($path, 'x');
    }
    foreach (['tenant-logos/orphan.png', 'tenant-logos/used.png'] as $path) {
        touch(Storage::disk('public')->path($path), now()->subDays(2)->getTimestamp());
    }

    $this->artisan('files:prune-orphans')->assertSuccessful();
    Storage::disk('public')->assertExists('tenant-logos/orphan.png');

    $this->artisan('files:prune-orphans', ['--delete' => true])->assertSuccessful();
    Storage::disk('public')->assertMissing('tenant-logos/orphan.png');
    Storage::disk('public')->assertExists(['tenant-logos/used.png', 'tenant-logos/fresh.png']);
});
