<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** New level above High: customer contact (Clukie, website visitors, emails and web requests) is urgent. */
    public function up(): void
    {
        $keys = ['chats', 'clukie_live', 'incoming', 'quote_changes', 'venue_requests'];
        foreach ($keys as $i => $key) {
            DB::table('task_priorities')->where('key', $key)->update(['level' => 'urgent', 'rank' => $i + 1, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('task_priorities')->where('level', 'urgent')->update(['level' => 'high']);
    }
};
