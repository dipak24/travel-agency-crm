<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('trial');
            $table->string('address')->nullable();
            $table->phone('phone');
            $table->phone('mobile');
            $table->string('billing_email')->nullable()->unique();
            $table->string('timezone')->default('UTC');
            // Browser origins allowed to call the public API for this agency (App\Http\Middleware\PublicApiCors).
            $table->jsonb('allowed_origins')->nullable();
            // The last Booking ID number issued in each year (App\Services\BookingNumberGenerator).
            $table->jsonb('booking_sequences')->nullable();
            // Same for invoice numbers: the agency's own invoices and the platform's to the agency.
            $table->jsonb('invoice_sequences')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('logo')->nullable();
            $table->string('favicon')->nullable();
            $table->string('primary_color', 7)->nullable();
            $table->string('secondary_color', 7)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->jsonb('reminder_settings')->nullable();
            $table->jsonb('review_settings')->nullable();
            $table->unsignedInteger('last_package_number')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['phone_dial_code', 'phone_number']);
            $table->unique(['mobile_dial_code', 'mobile_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
