<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lesson or a page that every member of the community reads, also without access to its space (#1881, ADR 0086). A section
 * heading is never one.
 *
 * The check is added `NOT VALID`, then validated in a transaction of its own, so the lock of the add does not stay until the
 * end of the validation (the model is add_notice_to_chat_messages). Each step runs only when its result is missing, so a run
 * that stopped goes on from there.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('pages', 'free_preview')) {
                Schema::table('pages', static function (Blueprint $table) {
                    $table->boolean('free_preview')->default(false);
                });
            }

            if (! DB::table('pg_constraint')->whereRaw("conrelid = 'pages'::regclass")->where('conname', 'pages_free_preview_check')->exists()) {
                DB::statement("ALTER TABLE pages ADD CONSTRAINT pages_free_preview_check CHECK (kind = 'page' OR NOT free_preview) NOT VALID");
            }
        });

        // Every row holds false: the validation finds no row against the check
        DB::statement('ALTER TABLE pages VALIDATE CONSTRAINT pages_free_preview_check');

        // The few free ones of a space: its lock page, its limit and the list of the community
        DB::statement('CREATE INDEX IF NOT EXISTS pages_free_preview_index ON pages (space_id) WHERE free_preview');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS pages_free_preview_index');
        DB::statement('ALTER TABLE pages DROP CONSTRAINT IF EXISTS pages_free_preview_check');

        Schema::table('pages', static function (Blueprint $table) {
            $table->dropColumn('free_preview');
        });
    }
};
