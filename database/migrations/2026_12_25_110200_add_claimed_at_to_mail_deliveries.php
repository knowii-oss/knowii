<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The moment when the job of a notification mail claimed its row, after the last check (#1393, ADR 0084). The weekly budget
 * of an account and its two emails a day count this moment. Null for account mail, and for a mail that was never claimed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_deliveries', static function (Blueprint $table) {
            $table->timestamp('claimed_at')->nullable()->after('provider_email_id');
            $table->index(['user_id', 'claimed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('mail_deliveries', static function (Blueprint $table) {
            // The index goes with its column
            $table->dropColumn('claimed_at');
        });
    }
};
