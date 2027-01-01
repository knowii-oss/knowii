<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "I did not agree" (#1941, ADR 0104, point 11): what a person who is in a replay without a yes asks the people who run the event
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_requests', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('replay', 16);
            $table->unsignedInteger('at_ms')->nullable();
            $table->text('sentence')->nullable();
            $table->timestamp('due_at');
            $table->unsignedSmallInteger('told')->default(0);
            $table->timestamp('answered_at')->nullable();
            $table->string('answer')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });
        // One open request of a person about an event
        DB::statement('CREATE UNIQUE INDEX replay_requests_open_unique ON replay_requests (event_id, user_id) WHERE answered_at IS NULL');
        DB::statement('CREATE INDEX replay_requests_due_index ON replay_requests (due_at) WHERE answered_at IS NULL');
        // WARNING: aligned with App\Enums\KnowiiReplayAnswer. "not_in_it" without a reason: a restore lost the words of the team (ApplyRemovals)
        DB::statement("ALTER TABLE replay_requests ADD CONSTRAINT replay_requests_answer_check CHECK ((answered_at IS NULL AND answer IS NULL AND reason IS NULL)
            OR (answered_at IS NOT NULL AND answer IS NOT NULL AND answer IN ('taken_out', 'not_in_it', 'gone') AND (reason IS NULL OR answer = 'not_in_it') AND at_ms IS NULL AND sentence IS NULL))");
        // A person has one line for a kind and an event, whatever its key is. Only the line about the people who did not agree is beside the one
        // about the film. WARNING: aligned with FilmMessages::KEY_OF_REQUESTS
        DB::statement('DROP INDEX notifications_event_unique');
        DB::statement("CREATE UNIQUE INDEX notifications_event_unique ON notifications (user_id, kind, event_id, (dedupe_key LIKE 'event\_recording:requests:%')) WHERE event_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::table('notifications')->where('dedupe_key', 'like', 'event_recording:requests:%')->delete();
        DB::statement('DROP INDEX notifications_event_unique');
        DB::statement('CREATE UNIQUE INDEX notifications_event_unique ON notifications (user_id, kind, event_id) WHERE event_id IS NOT NULL');
        Schema::dropIfExists('replay_requests');
    }
};
