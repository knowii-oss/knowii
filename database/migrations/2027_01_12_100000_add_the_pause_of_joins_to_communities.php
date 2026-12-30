<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Until when nobody new can join a community by themselves (#1910, ADR 0044, "Who can join", point 8). Null, or a moment that is over: no
 * pause. The version of before does not read this column
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->timestamp('joins_paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->dropColumn('joins_paused_until');
        });
    }
};
