<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index on the author and the community of the posts, the comments and the chat messages (#1398, design 3.15.5). The
 * step "Write your first post or message" of the "Getting started" card asks whether a member wrote in a community, and
 * the deletion of an account sets `author_id` to null. A foreign key makes no index in PostgreSQL. No row changes.
 */
return new class extends Migration
{
    private const array TABLES = ['posts', 'comments', 'chat_messages'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, static function (Blueprint $table) {
                $table->index(['author_id', 'community_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, static function (Blueprint $table) {
                $table->dropIndex(['author_id', 'community_id']);
            });
        }
    }
};
