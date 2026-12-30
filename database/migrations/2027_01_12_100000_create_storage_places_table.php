<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the instance knows of each added place (#1943, ADR 0100). The places of today have no row.
 *
 * - `holds`: its group, `private-files` or `images`. The first check writes it, and it never changes.
 * - `mark`: the words that are also in the file `.knowii-place.json` of the place. Without them, nobody writes or deletes there.
 * - `opened_at`: when a check opened it.
 * - `problem`, `problem_at`, `problem_from`: the last problem that a process found, and the name of its server or container.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_places', static function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('holds', 16);
            $table->string('mark', 64)->unique();
            $table->timestamp('opened_at');
            $table->text('problem')->nullable();
            $table->timestamp('problem_at')->nullable();
            $table->string('problem_from')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_places');
    }
};
