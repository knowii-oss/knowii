<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The state of the "Getting started" card of a member in a community (#1398, ADR 0083): `open`, `hidden` or `done`. Null
 * means no card: the members from before, and the former owner after a transfer. No row changes. The state is personal
 * data of the member and goes with the membership.
 *
 * The check is added `NOT VALID`, then validated outside the transaction of the add, so the lock of the add is short.
 * Each step runs only when its result is missing, so a run that stopped after the add goes on from there.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('community_members', 'getting_started')) {
                Schema::table('community_members', static function (Blueprint $table) {
                    $table->text('getting_started')->nullable();
                });
            }

            if (! DB::table('pg_constraint')->whereRaw("conrelid = 'community_members'::regclass")->where('conname', 'community_members_getting_started_check')->exists()) {
                DB::statement("ALTER TABLE community_members ADD CONSTRAINT community_members_getting_started_check CHECK (getting_started IN ('open', 'hidden', 'done')) NOT VALID");
            }
        });

        // Every row holds null: the validation finds no row against the check
        DB::statement('ALTER TABLE community_members VALIDATE CONSTRAINT community_members_getting_started_check');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE community_members DROP CONSTRAINT IF EXISTS community_members_getting_started_check');
        Schema::table('community_members', static function (Blueprint $table) {
            $table->dropColumn('getting_started');
        });
    }
};
