<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Once interest is invoiced it keeps going every month until the invoice is paid: "invoice it now" becomes "now and every month". */
    public function up(): void
    {
        foreach (DB::table('pre_invoice_reminders')->where('decision', 'now')->get() as $r) {
            DB::table('pre_invoice_reminders')->where('id', $r->id)->update([
                'decision' => 'monthly',
                'interest_until' => $r->interest_until ?? ($r->pre_invoice_made_id && $r->decided_at ? substr((string) $r->decided_at, 0, 10) : null),
            ]);
        }
    }

    public function down(): void {}
};
