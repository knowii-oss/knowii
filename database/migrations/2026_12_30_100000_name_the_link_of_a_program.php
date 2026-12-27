<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The link for the people whom the door of a program does not let in is a way in (#1915). "Offer" is what a community sells
 * (ADR 0091). Only names change: the stored values stay, and the check follows its columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', static function (Blueprint $table) {
            $table->renameColumn('offer_name', 'way_in_name');
            $table->renameColumn('offer_url', 'way_in_url');
        });
        DB::statement('ALTER TABLE programs RENAME CONSTRAINT programs_offer_check TO programs_way_in_check');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE programs RENAME CONSTRAINT programs_way_in_check TO programs_offer_check');
        Schema::table('programs', static function (Blueprint $table) {
            $table->renameColumn('way_in_name', 'offer_name');
            $table->renameColumn('way_in_url', 'offer_url');
        });
    }
};
