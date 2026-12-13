<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            // The enquirer's own details: a lead exists before (and often without) a customer.
            $table->string('full_name')->nullable();
            $table->string('email')->nullable();
            $table->phone('mobile');
            $table->foreignId('country_id')->nullable()->constrained('countries')->nullOnDelete();
            $table->string('source')->nullable();
            $table->string('origin')->default('manual');
            $table->string('destination')->nullable();
            $table->string('trip_type')->nullable();
            $table->unsignedInteger('pax_count')->default(1);
            $table->string('budget_range')->nullable();
            $table->string('status')->default('new');
            $table->foreignId('assigned_staff_id')->nullable()->constrained('tenant_users')->nullOnDelete();
            $table->date('follow_up_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'follow_up_date']);
            $table->index(['tenant_id', 'email']);
        });

        Schema::create('lead_custom_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('question')->nullable();
            $table->text('answer')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'lead_id']);
        });

        Schema::create('bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('fixed_departure_id')->nullable()->constrained()->nullOnDelete();
            $table->string('booking_number', 20);
            $table->string('trip_name');
            $table->text('booked_itinerary')->nullable();
            $table->text('description')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->date('arrival_date')->nullable();
            $table->unsignedInteger('pax_count')->default(1);
            $table->string('booking_type')->default('individual');
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('review_requested_at')->nullable();
            // Identifies the booking in its public review link, instead of the database id.
            $table->string('review_token', 40)->nullable()->unique();
            $table->timestamp('review_link_opened_at')->nullable();
            $table->unsignedInteger('per_person_price')->default(0);
            $table->unsignedBigInteger('base_amount')->default(0);
            $table->foreignId('group_discount_tier_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('group_discount_amount')->default(0);
            $table->bigInteger('inclusions_adjustment')->default(0);
            $table->unsignedBigInteger('addons_amount')->default(0);
            // The group discount tiers as they were when the booking was priced.
            $table->jsonb('discount_tiers')->nullable();
            $table->string('promo_code', 50)->nullable();
            $table->string('promo_discount_type')->nullable();
            $table->unsignedBigInteger('promo_discount_value')->default(0);
            $table->unsignedBigInteger('promo_discount_amount')->default(0);
            $table->unsignedBigInteger('staff_discount_amount')->default(0);
            $table->string('staff_discount_reason')->nullable();
            $table->unsignedBigInteger('surcharge_amount')->default(0);
            $table->string('surcharge_reason')->nullable();
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->jsonb('document_requirements')->nullable();
            $table->foreignId('created_by_staff_id')->nullable()->constrained('tenant_users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'booking_number']);
            $table->index(['tenant_id', 'status', 'start_date']);
        });

        Schema::create('booking_travelers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email')->nullable();
            $table->phone('mobile');
            $table->text('passport_no')->nullable();
            $table->date('dob')->nullable();
            $table->foreignId('nationality_id')->nullable()->constrained('countries')->nullOnDelete();
            $table->text('address')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id']);
        });

        Schema::create('booking_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_traveler_id')->nullable()->constrained('booking_travelers')->cascadeOnDelete();
            $table->string('uploaded_by');
            $table->string('file_path');
            $table->string('doc_type');
            $table->string('status')->default('uploaded');
            $table->foreignId('reviewed_by_staff_id')->nullable()->constrained('tenant_users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id', 'status']);
        });

        Schema::create('booking_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('sender_type');
            $table->unsignedBigInteger('sender_id');
            $table->string('sender_name');
            $table->text('body');
            $table->string('type')->default('message');
            $table->string('status')->nullable();
            $table->unsignedBigInteger('booking_addon_id')->nullable()->index();
            $table->timestamp('read_by_staff_at')->nullable();
            $table->timestamp('read_by_customer_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id']);
            $table->index(['tenant_id', 'sender_type', 'read_by_staff_at']);
        });

        Schema::create('services', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('pricing_unit')->default('per_trip');
            $table->string('category')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('package_service', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('price')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->timestamps();
            $table->unique(['package_id', 'service_id']);
        });

        Schema::create('package_include_exclude', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('include_exclude_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_included')->default(true);
            $table->unsignedInteger('unit_price')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['package_id', 'include_exclude_id']);
        });

        Schema::create('booking_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            // Null for a custom add-on CST typed in for this booking only.
            $table->foreignId('service_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('price')->default(0);
            $table->unsignedInteger('quantity')->default(1);
            $table->string('status')->default('requested');
            $table->string('added_by');
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id']);
        });

        Schema::create('booking_include_exclude', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('include_exclude_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedInteger('unit_price')->default(0);
            $table->string('pricing_unit')->default('per_person');
            $table->unsignedInteger('units')->default(1);
            $table->unsignedBigInteger('line_total')->default(0);
            $table->boolean('default_included')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id', 'type']);
        });

        Schema::create('promo_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->string('discount_type');
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('package_promo_code', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promo_code_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['package_id', 'promo_code_id']);
        });

        Schema::create('gift_vouchers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->unsignedBigInteger('value')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->foreignId('issued_to')->nullable()->constrained('customers')->nullOnDelete();
            // Who the voucher was actually bought for — a free-text snapshot, not a `customers` FK,
            // since a recipient often has no portal account of their own. `issued_to` above is a
            // best-effort link to a matching Customer (by email), used only to gate redemption.
            $table->string('recipient_first_name')->nullable();
            $table->string('recipient_last_name')->nullable();
            $table->string('recipient_email')->nullable();
            $table->phone('recipient_mobile');
            $table->string('status')->default('unredeemed');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('booking_waitlist', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fixed_departure_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('pax_requested')->default(1);
            $table->unsignedInteger('position');
            $table->string('status')->default('waiting');
            $table->timestamp('notified_at')->nullable();
            $table->foreignId('notified_by_staff_id')->nullable()->constrained('tenant_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['fixed_departure_id', 'position']);
            $table->index(['tenant_id', 'fixed_departure_id', 'status']);
        });

        Schema::create('reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('requirement_type');
            $table->string('recipient_type');
            $table->string('channel')->default('email');
            $table->string('reminder_rule');
            $table->timestamp('sent_at')->nullable();
            $table->string('status')->default('queued');
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id', 'requirement_type']);
        });

        Schema::create('public_lead_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('custom_domain')->nullable()->unique();
            $table->string('domain_verification_token', 64)->nullable();
            $table->timestamp('domain_verified_at')->nullable();
            $table->jsonb('theme')->nullable();
            $table->jsonb('contact_settings')->nullable();
            $table->jsonb('booking_settings')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('invoice_no');
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('tax')->default(0);
            $table->unsignedBigInteger('discount')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('status')->default('draft');
            $table->string('purpose')->nullable();
            // The booking's price summary as it stood when the invoice was issued.
            $table->jsonb('booking_breakdown')->nullable();
            $table->date('due_date')->nullable();
            // What the customer may pay at once: {partial, percents, minimum_percent, allow_full}.
            $table->jsonb('payment_options')->nullable();
            // When the invoice or its payment link was last emailed to the customer.
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('tenant_users')->nullOnDelete();
            // Who actually placed the order — only populated for purpose = gift_voucher_purchase.
            // A snapshot (not just customer_id) since the buyer can edit these for this one order
            // without touching their account (e.g. a different phone number for this purchase).
            $table->string('purchaser_first_name')->nullable();
            $table->string('purchaser_last_name')->nullable();
            $table->string('purchaser_email')->nullable();
            $table->phone('purchaser_mobile');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'invoice_no']);
            $table->index(['tenant_id', 'status', 'due_date']);
        });

        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            // "booking" for lines generated from the booking's price, which a draft rebuilds.
            $table->string('source')->nullable();
            $table->string('description');
            $table->unsignedInteger('qty')->default(1);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            // One gift-voucher purchase can send the same amount to several recipients — each
            // recipient is its own line item here, and mints its own GiftVoucher once the invoice
            // is fully paid (see GiftVoucherPurchase::fulfill()). Null for every non-gift line item.
            $table->string('recipient_first_name')->nullable();
            $table->string('recipient_last_name')->nullable();
            $table->string('recipient_email')->nullable();
            $table->phone('recipient_mobile');
            $table->timestamps();
            $table->index(['tenant_id', 'invoice_id']);
        });

        // gift_vouchers is created earlier in this file, before `invoices`/`invoice_items` exist —
        // these FKs have to be added here instead of inline in that Schema::create() block.
        Schema::table('gift_vouchers', function (Blueprint $table): void {
            $table->foreignId('source_invoice_id')->nullable()->after('issued_to')->constrained('invoices')->nullOnDelete();
            $table->foreignId('source_invoice_item_id')->nullable()->after('source_invoice_id')->unique()->constrained('invoice_items')->nullOnDelete();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount')->default(0);
            $table->unsignedBigInteger('bank_charge_amount')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('method');
            $table->string('type')->default('installment');
            $table->string('status')->default('pending');
            $table->string('transaction_ref')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'invoice_id', 'status']);
            $table->unique(['tenant_id', 'transaction_ref']);
        });

        Schema::create('email_template_types', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('default_subject');
            $table->text('default_body_html');
            $table->json('available_merge_tags')->nullable();
            $table->timestamps();
        });

        Schema::create('email_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_template_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category');
            $table->string('name');
            $table->string('subject');
            $table->text('body_html');
            $table->string('status')->default('draft');
            $table->foreignId('updated_by')->nullable()->constrained('tenant_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'email_template_type_id']);
            $table->index(['tenant_id', 'category', 'status']);
        });

        Schema::create('platform_email_templates', function (Blueprint $table): void {
            $table->id();
            // Set only for `category = system` rows: the App\Support\SystemEmailTypes key they override.
            $table->string('key')->nullable()->unique();
            $table->string('category');
            $table->string('name');
            $table->string('subject');
            $table->text('body_html');
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('super_admins')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('saas_leads', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('company')->nullable();
            $table->string('status')->default('new');
            $table->string('source')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('subscribers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('full_name')->nullable();
            $table->string('email');
            $table->foreignId('country_id')->nullable()->constrained('countries')->nullOnDelete();
            $table->phone('mobile');
            $table->string('status')->default('active');
            $table->timestamp('subscribed_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('unsubscribe_token', 64)->unique();
            $table->timestamps();
            $table->unique(['tenant_id', 'email']);
            $table->index(['tenant_id', 'status']);
        });

        // Every email the app sent (or failed to send). `tenant_id` is null for platform mail.
        Schema::create('communication_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('recipient_email');
            $table->string('recipient_name')->nullable();
            $table->string('type');
            $table->string('subject')->nullable();
            // Kept so a failed email can be resent; never stored for account and password links.
            $table->text('body_html')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->nullableMorphs('related');
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('email_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_type');
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('name');
            $table->string('subject_override')->nullable();
            $table->string('audience_type');
            $table->jsonb('audience_filter')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status')->default('draft');
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'tenant_id', 'status']);
        });

        Schema::create('email_campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('email_campaigns')->cascadeOnDelete();
            $table->string('recipient_type');
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->string('email');
            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['campaign_id', 'status']);
        });

        Schema::create('email_unsubscribes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->timestamp('unsubscribed_at');
            $table->string('source')->default('manual');
            $table->timestamps();
            $table->unique(['tenant_id', 'email']);
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('email_unsubscribes');
        Schema::dropIfExists('communication_logs');
        Schema::dropIfExists('email_campaign_recipients');
        Schema::dropIfExists('email_campaigns');
        Schema::dropIfExists('saas_leads');
        Schema::dropIfExists('subscribers');
        Schema::dropIfExists('platform_email_templates');
        Schema::dropIfExists('email_templates');
        Schema::dropIfExists('email_template_types');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('public_lead_pages');
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('booking_waitlist');
        Schema::dropIfExists('booking_include_exclude');
        Schema::dropIfExists('booking_addons');
        Schema::dropIfExists('package_include_exclude');
        Schema::dropIfExists('package_service');
        Schema::dropIfExists('package_promo_code');
        Schema::dropIfExists('services');
        Schema::dropIfExists('booking_messages');
        Schema::dropIfExists('booking_documents');
        Schema::dropIfExists('booking_travelers');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('lead_custom_fields');
        Schema::dropIfExists('leads');
    }
};
