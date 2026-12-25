<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a member gets notification email (#1393, ADR 0084): one row per account, no row means the defaults.
 *
 * - `rhythm`: App\Enums\KnowiiNotificationEmailRhythm. The value list is a literal: an enum changes over time, a migration
 *   must not.
 * - `quiet_from` and `quiet_until`: wall times in the time zone of the account. The same value twice: no quiet hours.
 * - `paused_until`: no notification email before this moment. The prune step `email_pauses` clears a pause that is over.
 * - `user_id` is `cascadeOnDelete`: the settings live with the account and go with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_email_settings', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('rhythm', 16)->default('soon');
            $table->time('quiet_from')->default('22:00');
            $table->time('quiet_until')->default('08:00');
            $table->timestamp('paused_until')->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE notification_email_settings ADD CONSTRAINT notification_email_settings_rhythm_check CHECK (rhythm IN ('soon', 'twice_a_day', 'never'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_email_settings');
    }
};
