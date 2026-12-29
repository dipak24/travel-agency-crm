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
        Schema::create('company_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            // Null for an advance that isn't linked to an invoice yet.
            $table->foreignId('company_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('method');
            $table->string('type')->default('installment');
            $table->string('status')->default('pending');
            $table->string('transaction_ref')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('super_admins')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'company_invoice_id', 'status']);
            $table->unique(['company_id', 'transaction_ref']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_payments');
    }
};
