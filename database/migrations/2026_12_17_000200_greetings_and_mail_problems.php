<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Greetings (e.g. Christmas) to every email address we have, and follow-up of mails that fail:
 * - a mailing can go to a company's general address (company_id) and remembers why a mail failed (error, attempts);
 * - a blocked address remembers the cause (mailbox unknown, domain unknown, full, refused…), the mailing it came from
 *   and when the account owner was told;
 * - companies and website accounts can unsubscribe from promotions and greetings too (Pieter, 17/12/2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_sends', function (Blueprint $t) {
            $t->foreignId('company_id')->nullable()->after('member_id')->constrained('companies')->nullOnDelete();
            $t->foreignId('customer_account_id')->nullable()->after('company_id')->constrained('customer_accounts')->nullOnDelete();
            $t->string('error', 300)->nullable()->after('status');
            $t->unsignedTinyInteger('attempts')->default(0)->after('error');
        });
        Schema::table('email_blocks', function (Blueprint $t) {
            $t->string('cause', 20)->nullable()->after('reason');
            $t->foreignId('message_id')->nullable()->after('notify_user_id')->constrained('messages')->nullOnDelete();
            $t->dateTime('notified_at')->nullable()->after('message_id');
        });
        // Blocks from before: their owners already have the red task, no mail about them now.
        DB::table('email_blocks')->whereNull('notified_at')->update(['notified_at' => DB::raw('created_at')]);
        foreach (['companies', 'customer_accounts'] as $table) {
            if (! Schema::hasColumn($table, 'promo_opt_out')) {
                Schema::table($table, fn (Blueprint $t) => $t->boolean('promo_opt_out')->default(false));
            }
        }
    }

    public function down(): void
    {
        foreach (['companies', 'customer_accounts'] as $table) {
            if (Schema::hasColumn($table, 'promo_opt_out')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('promo_opt_out'));
            }
        }
        Schema::table('email_blocks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('message_id');
            $t->dropColumn(['cause', 'notified_at']);
        });
        Schema::table('message_sends', function (Blueprint $t) {
            $t->dropConstrainedForeignId('company_id');
            $t->dropConstrainedForeignId('customer_account_id');
            $t->dropColumn(['error', 'attempts']);
        });
    }
};
