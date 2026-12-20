<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report keeps how many members other than the author of the item could read it at the time of the report (#1394,
 * section 10.3 of the reports design): the export of the author leaves out a report on an item that only the author and
 * the people who reported it could read, at the time of the report or today. Null for a report made before this column.
 *
 * The table is new and holds few rows, and the column is nullable without a default, so the change runs in the
 * transaction of the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', static function (Blueprint $table) {
            $table->unsignedInteger('readers_at_report')->nullable()->after('good_faith');
        });
    }

    public function down(): void
    {
        Schema::table('reports', static function (Blueprint $table) {
            $table->dropColumn('readers_at_report');
        });
    }
};
