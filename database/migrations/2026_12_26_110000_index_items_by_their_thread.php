<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The next item of a line of the notifications (`App\Support\NotificationLines`) is the first or the last one of its post or
 * its space, by id: the database reads it from the index, for each line. The delete of a comment looks for its replies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', static function (Blueprint $table): void {
            $table->index(['post_id', 'id']);
            $table->index('parent_id');
        });
        Schema::table('posts', static function (Blueprint $table): void {
            $table->index(['space_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('comments', static function (Blueprint $table): void {
            $table->dropIndex(['post_id', 'id']);
            $table->dropIndex(['parent_id']);
        });
        Schema::table('posts', static function (Blueprint $table): void {
            $table->dropIndex(['space_id', 'id']);
        });
    }
};
