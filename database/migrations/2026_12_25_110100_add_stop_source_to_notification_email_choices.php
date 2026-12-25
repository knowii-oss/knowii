<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who stopped a notification email group (#1393, ADR 0084). `stopped_by_link_at` is the moment of a stop with the link of an
 * email, null when the member chose the state in the settings. `state_before` is the state that the undo of that stop gives
 * back, null when the group had no row (its default). The undo acts only on a stop of the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_email_choices', static function (Blueprint $table) {
            $table->timestamp('stopped_by_link_at')->nullable()->after('state');
            $table->string('state_before', 32)->nullable()->after('stopped_by_link_at');
        });

        DB::statement('ALTER TABLE notification_email_choices ADD CONSTRAINT notification_email_choices_state_before_check CHECK (state_before IS NULL OR stopped_by_link_at IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::table('notification_email_choices', static function (Blueprint $table) {
            // The check goes with its columns
            $table->dropColumn(['stopped_by_link_at', 'state_before']);
        });
    }
};
