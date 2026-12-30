<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each community has a place for its images, one for the files of its courses and one for its films (#1943, ADR 0100). The communities
 * that exist get the places that their files have today.
 *
 * The defaults stay: the version of before writes a community without these columns, and an update that fails goes back to it. The
 * names are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->string('images_place', 64)->default('public');
            $table->string('course_files_place', 64)->default('local');
            $table->string('films_place', 64)->default('replays');
        });
    }

    public function down(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->dropColumn(['images_place', 'course_files_place', 'films_place']);
        });
    }
};
