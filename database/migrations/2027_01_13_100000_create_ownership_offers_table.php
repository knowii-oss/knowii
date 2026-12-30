<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner of a community asks a member to become its owner (#1910, ADR 0035): one question for a community. The row goes with the answer,
 * with the community and with each of the two accounts, and the daily deletion takes a question that ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ownership_offers', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->unique()->constrained()->cascadeOnDelete();
            // Who asks: the owner of that moment
            $table->foreignId('owner_id')->index()->constrained('users')->cascadeOnDelete();
            // Who is asked
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->boolean('accept_member_role')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('ends_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ownership_offers');
    }
};
