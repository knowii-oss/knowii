<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A line of a conversation that says what happened instead of a text (ADR 0028): `left` when its author left the group
 * conversation. Null for every message. Only a conversation holds such a line, and it has no text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', static function (Blueprint $table) {
            $table->string('notice', 20)->nullable()->after('body_html');
        });

        DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_notice_check CHECK (notice IS NULL OR (notice = 'left' AND conversation_id IS NOT NULL AND body = ''))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chat_messages DROP CONSTRAINT IF EXISTS chat_messages_notice_check');

        Schema::table('chat_messages', static function (Blueprint $table) {
            $table->dropColumn('notice');
        });
    }
};
