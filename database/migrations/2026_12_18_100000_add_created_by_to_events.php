<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An event records who created it (ADR 0053 point 5): the account that sent the create or the duplicate. Only the owner
 * and the admins of the community read it. A deleted account keeps the event without a creator (`nullOnDelete`), as it
 * keeps the event without a host (ADR 0024). The events that exist get their host: before this column, a member could
 * name another host, and the host is the best value that is known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('host_id')->constrained('users')->nullOnDelete();
        });

        DB::table('events')->whereNull('created_by')->update(['created_by' => DB::raw('host_id')]);
    }

    public function down(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
