<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The film of a replay was made again without a person who went out (#1941, ADR 0104): the people who run the event read it
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replays', static function (Blueprint $table) {
            $table->timestamp('made_again_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('replays', static function (Blueprint $table) {
            $table->dropColumn('made_again_at');
        });
    }
};
