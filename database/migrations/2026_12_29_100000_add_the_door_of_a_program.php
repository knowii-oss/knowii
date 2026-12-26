<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who can start a program, and the link that the others get (#1867, ADR 0085). As for a step, each foreign key of the door
 * holds the community too. A group that is deleted leaves the door, and the program stays.
 *
 * The value lists are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', static function (Blueprint $table) {
            $table->string('door', 16)->default('members');
            // The words of the link and its web address: both, or none
            $table->string('offer_name', 80)->nullable();
            $table->string('offer_url', 2048)->nullable();
        });
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_door_check CHECK (door IN ('members', 'groups'))");
        DB::statement('ALTER TABLE programs ADD CONSTRAINT programs_offer_check CHECK ((offer_name IS NULL) = (offer_url IS NULL))');

        Schema::table('access_groups', static function (Blueprint $table) {
            // For the foreign key of a door only
            $table->unique(['id', 'community_id']);
        });

        Schema::create('access_group_program', static function (Blueprint $table) {
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('access_group_id');

            $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->foreign(['access_group_id', 'community_id'])->references(['id', 'community_id'])->on('access_groups')->cascadeOnDelete();
            $table->unique(['program_id', 'access_group_id']);
            // The delete of a group looks for its programs
            $table->index('access_group_id');
        });
    }

    public function down(): void
    {
        Schema::drop('access_group_program');
        Schema::table('access_groups', static function (Blueprint $table) {
            $table->dropUnique(['id', 'community_id']);
        });
        Schema::table('programs', static function (Blueprint $table) {
            $table->dropColumn(['door', 'offer_name', 'offer_url']);
        });
    }
};
