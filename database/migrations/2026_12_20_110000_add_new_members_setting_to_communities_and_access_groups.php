<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The setting "New members" of a community (#1398, ADR 0083): the mark "Every new member gets this group" on an access
 * group, and the landing space of the community. Nothing is marked and no space is chosen for the communities of today:
 * nothing changes until a manager chooses.
 *
 * The mark is a boolean with a constant default: PostgreSQL stores the default in the catalog and rewrites no row. A
 * deleted group takes its mark with it. The landing space is emptied when its space is deleted (`nullOnDelete`): the new
 * members then land on the community home. No index on `landing_space_id`: the table has one row per community.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_groups', static function (Blueprint $table) {
            $table->boolean('for_new_members')->default(false);
        });
        Schema::table('communities', static function (Blueprint $table) {
            $table->foreignId('landing_space_id')->nullable()->constrained('spaces')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->dropConstrainedForeignId('landing_space_id');
        });
        Schema::table('access_groups', static function (Blueprint $table) {
            $table->dropColumn('for_new_members');
        });
    }
};
