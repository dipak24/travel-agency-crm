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
            // The customer this login/site belongs to; all platform billing is on the company.
            $table->foreignId('company_id')->unique()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('trial');
            $table->boolean('dashboard_enabled')->default(true);
            $table->boolean('public_site_enabled')->default(true);
            $table->string('address')->nullable();
            $table->phone('phone');
            $table->phone('mobile');
            // Public: what travellers see on the agency's website and invoices. Platform billing uses companies.email.
            $table->string('contact_email')->nullable();
            // Private: where every alert to the agency goes (Tenant::notificationEmail() has the fallbacks).
            $table->string('notification_email')->nullable();
            $table->string('timezone')->default('UTC');
            // Browser origins allowed to call the public API for this agency (App\Http\Middleware\PublicApiCors).
            $table->jsonb('allowed_origins')->nullable();
            // The last Booking ID number issued in each year (App\Services\BookingNumberGenerator).
            $table->jsonb('booking_sequences')->nullable();
            // Same for the numbers of the agency's own invoices.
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
