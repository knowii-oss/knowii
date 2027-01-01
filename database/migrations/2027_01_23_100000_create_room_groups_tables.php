<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The small groups of a live session (#2048, ADR 0106): its rounds, their groups, and who belongs in which one. All of it is a state of the
// open session: the rows go when the session ends. A recording can stop for the groups.
return new class extends Migration
{
    private const string REASONS = "'asked', 'session', 'no_host', 'disk', 'too_long', 'connection', 'recorder', 'not_started', 'answer', 'off'";

    public function up(): void
    {
        Schema::create('room_rounds', static function (Blueprint $table): void {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('room_session_id')->index()->constrained()->cascadeOnDelete();
            $table->timestamp('closes_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX room_rounds_open_unique ON room_rounds (room_session_id) WHERE closed_at IS NULL');

        Schema::create('room_groups', static function (Blueprint $table): void {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('room_round_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('room_name', 64)->unique();
            $table->timestamps();
            $table->unique(['room_round_id', 'position']);
        });

        Schema::create('room_group_people', static function (Blueprint $table): void {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('room_round_id')->constrained()->cascadeOnDelete();
            $table->foreignId('room_group_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['room_round_id', 'user_id']);
        });

        self::takeReasons(self::REASONS.", 'groups'");
    }

    public function down(): void
    {
        DB::table('recordings')->where('stop_reason', 'groups')->update(['stop_reason' => 'asked']);
        self::takeReasons(self::REASONS);
        array_map(Schema::dropIfExists(...), ['room_group_people', 'room_groups', 'room_rounds']);
    }

    private static function takeReasons(string $reasons): void
    {
        DB::statement('ALTER TABLE recordings DROP CONSTRAINT recordings_stop_reason_check');
        DB::statement("ALTER TABLE recordings ADD CONSTRAINT recordings_stop_reason_check CHECK (stop_reason IN ({$reasons}))");
    }
};
