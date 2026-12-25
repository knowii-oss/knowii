<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Stop all email from this community" (#1393, ADR 0084): one row for each community whose notification email a member
 * stopped. No row means that the community sends email, with the other choices of the member.
 *
 * The row goes with the account and with the community (cascade), and when the member leaves the community
 * (App\Actions\Notifications\PruneNotifications::forMember).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_email_community_stops', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'community_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_email_community_stops');
    }
};
