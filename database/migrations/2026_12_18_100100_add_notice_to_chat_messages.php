<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A line of a conversation that says what happened instead of a text (ADR 0028): `left` when its author left the group
 * conversation. Null for every message. Only a conversation holds such a line, and it has no text.
 *
 * The check is added `NOT VALID`, then validated in a transaction of its own: the add takes the lock of the table for a
 * moment only, and the validation reads the rows under a lock that lets the reads and the writes of the table go on. In
 * the transaction of the migration, the lock of the add would stay until the end of the validation. Each step runs only
 * when its result is missing, so a run that stopped after the add goes on from there.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('chat_messages', 'notice')) {
                Schema::table('chat_messages', static function (Blueprint $table) {
                    $table->string('notice', 20)->nullable()->after('body_html');
                });
            }

            if (! DB::table('pg_constraint')->whereRaw("conrelid = 'chat_messages'::regclass")->where('conname', 'chat_messages_notice_check')->exists()) {
                DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_notice_check CHECK (notice IS NULL OR (notice = 'left' AND conversation_id IS NOT NULL AND body = '')) NOT VALID");
            }
        });

        // Every row holds a null notice: the validation finds no row against the check
        DB::statement('ALTER TABLE chat_messages VALIDATE CONSTRAINT chat_messages_notice_check');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chat_messages DROP CONSTRAINT IF EXISTS chat_messages_notice_check');

        Schema::table('chat_messages', static function (Blueprint $table) {
            $table->dropColumn('notice');
        });
    }
};
