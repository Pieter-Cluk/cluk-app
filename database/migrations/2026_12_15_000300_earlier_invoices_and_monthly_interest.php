<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invoices made before the app (registered as "earlier invoice"), part payments, and late-payment interest
     * invoiced every month while an invoice stays open.
     */
    public function up(): void
    {
        Schema::table('pre_invoices', function (Blueprint $t) {
            $t->unsignedBigInteger('paid_cents')->default(0)->after('gross_cents'); // already paid (part payments)
            $t->string('original_pdf', 200)->nullable()->after('paid_cents');      // earlier invoice: the PDF as it was sent
        });
        Schema::table('pre_invoice_reminders', function (Blueprint $t) {
            $t->date('interest_until')->nullable()->after('days'); // interest invoiced up to and including this day
        });
        Schema::create('interest_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reminder_id')->constrained('pre_invoice_reminders')->cascadeOnDelete();
            $t->date('from_on');
            $t->date('until_on');
            $t->unsignedInteger('days');
            $t->unsignedBigInteger('open_cents');
            $t->unsignedBigInteger('interest_cents');
            $t->foreignId('pre_invoice_id')->nullable()->constrained('pre_invoices')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_charges');
        Schema::table('pre_invoice_reminders', fn (Blueprint $t) => $t->dropColumn('interest_until'));
        Schema::table('pre_invoices', fn (Blueprint $t) => $t->dropColumn(['paid_cents', 'original_pdf']));
    }
};
