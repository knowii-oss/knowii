<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The date of the first item of a line that the member did not see (#1393, ADR 0084): the email holds the items from it on.
 * Null for the lines of before, and for the kinds that no email holds: they wait for no email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', static function (Blueprint $table) {
            $table->timestamp('unseen_since')->nullable()->after('read_at');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', static function (Blueprint $table) {
            $table->dropColumn('unseen_since');
        });
    }
};
