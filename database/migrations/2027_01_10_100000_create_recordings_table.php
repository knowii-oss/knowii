<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The recordings of the live rooms (#1939, ADR 0094, 0095 and 0101): one row for each recording, the proof of each yes, and the files
 * that the recorder stored. A no is in none of them.
 */
return new class extends Migration
{
    private const array CHECKS = [
        'state' => "state IN ('starting', 'running', 'stopping', 'stopped', 'lost', 'failed')",
        'end' => "(ended_at IS NULL) = (state IN ('starting', 'running', 'stopping'))",
        'stop_reason' => "stop_reason IN ('asked', 'session', 'no_host', 'disk', 'too_long', 'connection', 'recorder', 'not_started', 'answer', 'off')",
        'stops' => "(stop_reason IS NULL) = (state IN ('starting', 'running'))",
        // A recording stores from this moment on, and only one that began can be stopped or lost
        'starts' => "started_at IS NOT NULL OR state IN ('starting', 'stopping', 'failed')",
        'parts' => 'parts_deleted_at IS NULL OR size_bytes = 0',
    ];

    public function up(): void
    {
        Schema::create('recordings', static function (Blueprint $table): void {
            $table->id();
            // The name on the recorder too, in the room and as the folder of the files
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('room_session_id')->index()->constrained()->cascadeOnDelete();
            // The room that the recorder entered: the session can have another one later
            $table->string('room_name', 64);
            $table->string('state', 16);
            $table->foreignId('started_by_id')->nullable()->index()->constrained('users')->nullOnDelete();
            // The list that the recording begins with. Null: the recorder has not answered to the start yet
            $table->unsignedBigInteger('first_list')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('stop_reason', 16)->nullable();
            // When somebody took their yes back for the first time and nobody could confirm it. No name. The film ends here
            $table->timestamp('unconfirmed_at')->nullable();
            // Since when the recorder does not answer. Null: it did at the last look
            $table->timestamp('unanswered_since')->nullable();
            $table->unsignedInteger('stored_seconds')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);
            // Somebody was in the room while it recorded, without a yes at the end of their place. No name and no number
            $table->boolean('had_people_left_out')->default(false);
            // The files were compared with the proofs. Null: it has to be done, or done again
            $table->timestamp('parts_checked_at')->nullable();
            $table->timestamp('parts_deleted_at')->nullable();
            $table->timestamps();
        });
        foreach (self::CHECKS as $name => $check) {
            DB::statement("ALTER TABLE recordings ADD CONSTRAINT recordings_{$name}_check CHECK ({$check})");
        }
        // The number of each list of who may be stored: it never goes back, and nobody waits for it. It goes with the table
        DB::statement('CREATE SEQUENCE recording_list_numbers OWNED BY recordings.first_list');
        // One at a time for a session
        DB::statement('CREATE UNIQUE INDEX recordings_active_unique ON recordings (room_session_id) WHERE ended_at IS NULL');
        // The delete of a community looks for its rows, and the storage of a community is a sum over them
        DB::statement('CREATE INDEX recordings_community_id_index ON recordings (community_id) INCLUDE (size_bytes)');

        Schema::create('recording_people', static function (Blueprint $table): void {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('recording_id')->constrained()->cascadeOnDelete();
            // Null: the account was deleted. The proof stays as long as the recording
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
            // To the millisecond: a second yes after a no is another proof
            $table->timestamp('agreed_at', 3);
            $table->string('notice_version', 16);
            // The first and the last list that held the person by this yes: a track is kept only when its list is one of them, or between
            // them. A row never grows, however often people come and go
            $table->unsignedBigInteger('first_list')->default(0);
            $table->unsignedBigInteger('last_list')->default(0);
            $table->timestamps();
            $table->unique(['recording_id', 'user_id', 'agreed_at', 'notice_version']);
        });

        Schema::create('recording_tracks', static function (Blueprint $table): void {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('recording_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('kind', 16);
            $table->unsignedBigInteger('start_ms');
            $table->unsignedBigInteger('end_ms');
            $table->string('file', 32);
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();
            $table->unique(['recording_id', 'file']);
        });
        DB::statement("ALTER TABLE recording_tracks ADD CONSTRAINT recording_tracks_kind_check CHECK (kind IN ('microphone', 'camera', 'screen', 'screen_sound'))");
        DB::statement('ALTER TABLE recording_tracks ADD CONSTRAINT recording_tracks_times_check CHECK (start_ms <= end_ms)');
    }

    public function down(): void
    {
        Schema::drop('recording_tracks');
        Schema::drop('recording_people');
        Schema::drop('recordings');
    }
};
