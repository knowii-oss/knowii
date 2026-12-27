<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What comes next (#1868, ADR 0085): the programs that the managers name after a program, with the words that say for whom each
 * one is. Both keys hold the community, so the two programs are of one community. Two programs can come after each other: no
 * code follows the links by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('program_links', static function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('next_program_id');
            $table->unsignedSmallInteger('position');
            $table->string('for_whom', 160);

            $table->foreign(['program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->foreign(['next_program_id', 'community_id'])->references(['id', 'community_id'])->on('programs')->cascadeOnDelete();
            $table->unique(['program_id', 'next_program_id']);
            // The delete of a program looks for the lists that hold it
            $table->index('next_program_id');
        });
        DB::statement('ALTER TABLE program_links ADD CONSTRAINT program_links_itself_check CHECK (next_program_id <> program_id)');
    }

    public function down(): void
    {
        Schema::drop('program_links');
    }
};
