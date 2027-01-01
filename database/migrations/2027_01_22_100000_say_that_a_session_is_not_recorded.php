<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Not this time" (#1939): the people who run a session say that they do not record it, although the event plans a replay. It is about the
 * session, and no name is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_sessions', static function (Blueprint $table): void {
            $table->timestamp('recording_skipped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('room_sessions', static function (Blueprint $table): void {
            $table->dropColumn('recording_skipped_at');
        });
    }
};
