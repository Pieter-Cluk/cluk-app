<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DMARC aggregate reports (Pieter, 18/12/2026): Google, Microsoft, Yahoo… report daily which servers sent mail
 * as cluk.live and whether it passed SPF/DKIM. The platform reads them from the mailbox, keeps the figures and
 * only warns when mail sent as cluk.live fails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dmarc_reports', function (Blueprint $t) {
            $t->id();
            $t->string('org', 120);
            $t->string('report_id', 190);
            $t->string('domain', 120)->nullable();
            $t->dateTime('begins_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->unsignedInteger('total')->default(0);
            $t->unsignedInteger('passed')->default(0);
            $t->timestamps();
            $t->unique(['org', 'report_id']);
            $t->index('ends_at');
        });
        Schema::create('dmarc_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dmarc_report_id')->constrained()->cascadeOnDelete();
            $t->string('source_ip', 45);
            $t->string('host', 190)->nullable();
            $t->unsignedInteger('count')->default(0);
            $t->string('disposition', 20)->nullable();
            $t->string('dkim', 10)->nullable();
            $t->string('spf', 10)->nullable();
            $t->boolean('aligned')->default(false);
            $t->string('header_from', 190)->nullable();
            $t->string('dkim_domain', 190)->nullable();
            $t->string('spf_domain', 190)->nullable();
            $t->index('source_ip');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dmarc_records');
        Schema::dropIfExists('dmarc_reports');
    }
};
