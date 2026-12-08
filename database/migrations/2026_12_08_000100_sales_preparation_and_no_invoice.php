<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales orders: everything is in, prepared and ready for pick-up or delivery (Pieter, 08/12/2026).
 * Pre-invoicing: a proforma cancelled because nothing is invoiced (internal job, free, …)
 * keeps its reason; the job counts as completed without invoice and leaves "ready to invoice".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_quotes', function (Blueprint $t) {
            $t->timestamp('prepared_at')->nullable()->after('confirmed_at');
            $t->foreignId('prepared_by_id')->nullable()->after('prepared_at')->constrained('users')->nullOnDelete();
            $t->string('handover', 10)->nullable()->after('prepared_by_id');
        });
        Schema::table('pre_invoices', function (Blueprint $t) {
            $t->string('no_invoice_reason', 500)->nullable();
            $t->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pre_invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('cancelled_by_id');
            $t->dropColumn(['no_invoice_reason', 'cancelled_at']);
        });
        Schema::table('sales_quotes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('prepared_by_id');
            $t->dropColumn(['prepared_at', 'handover']);
        });
    }
};
