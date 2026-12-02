<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** New right "Open the reports": off by default, on for the admin role (admins have every right). */
return new class extends Migration
{
    public function up(): void
    {
        $admin = DB::table('roles')->where('slug', 'admin')->value('id');
        if ($admin && ! DB::table('role_rights')->where('role_id', $admin)->where('right', 'reports.view')->exists()) {
            DB::table('role_rights')->insert(['role_id' => $admin, 'right' => 'reports.view']);
        }
    }

    public function down(): void
    {
        DB::table('role_rights')->where('right', 'reports.view')->delete();
    }
};
