<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The choice "hidden from the member list" that the import of an audience file carries (#1396, ADR 0079, ADR 0063
 * decision 24): the row of an import keeps it until the confirm, and the invitation keeps it until the join, which hides
 * the person. False for every row of today and for every other invitation.
 *
 * A boolean with a constant default: PostgreSQL stores the default in the catalog and rewrites no row, so each table is
 * locked for a moment only, whatever its size. The columns go with their rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_invitations', static function (Blueprint $table) {
            $table->boolean('hidden_from_member_list')->default(false);
        });
        Schema::table('invitation_import_rows', static function (Blueprint $table) {
            $table->boolean('hidden_from_member_list')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('invitation_import_rows', static function (Blueprint $table) {
            $table->dropColumn('hidden_from_member_list');
        });
        Schema::table('community_invitations', static function (Blueprint $table) {
            $table->dropColumn('hidden_from_member_list');
        });
    }
};
