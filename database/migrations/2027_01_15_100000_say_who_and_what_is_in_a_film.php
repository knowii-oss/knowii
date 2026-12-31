<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who is in the film of a replay, and which recordings (#1941, ADR 0104). The place of a recording in its film was in the row of the
 * recording: now it is with the film, so an event can have a second one
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recordings', static function (Blueprint $table) {
            $table->dropColumn('film_from_ms');
        });
        Schema::table('replays', static function (Blueprint $table) {
            $table->jsonb('recordings')->nullable();
        });
        Schema::create('replay_people', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('replay_id')->constrained()->cascadeOnDelete();
            // Null: the account was deleted, and the film still shows a person
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->unique(['replay_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_people');
        Schema::table('replays', static function (Blueprint $table) {
            $table->dropColumn('recordings');
        });
        Schema::table('recordings', static function (Blueprint $table) {
            $table->unsignedBigInteger('film_from_ms')->nullable();
        });
    }
};
