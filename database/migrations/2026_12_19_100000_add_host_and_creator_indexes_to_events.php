<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index on the host and on the creator of an event (ADR 0053 point 5). A foreign key makes no index in PostgreSQL,
 * and these columns are read by account: the member export, the prune of the "new event" lines after a block, and the
 * deletion of an account (`nullOnDelete` sets them to null). The migration changes no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->index('host_id');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->dropIndex(['host_id']);
            $table->dropIndex(['created_by']);
        });
    }
};
