<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where each email got to: pending, sent, failed, then delivered, bounced, complained or rejected once SES reports.
 * Rows from before this column were only written after a successful hand-off, so they are all "sent".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sent_emails', function (Blueprint $table) {
            $table->string('status', 16)->nullable()->index();
            $table->text('error')->nullable();
        });

        DB::table('sent_emails')->whereNull('status')->update(['status' => 'sent']);
    }

    public function down(): void
    {
        Schema::table('sent_emails', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'error']);
        });
    }
};
