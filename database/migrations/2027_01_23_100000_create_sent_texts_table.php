<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The keys of the texts that people sent (ADR 0109, App\Support\TextKey): a second try with the same key gives the text of the first one.
 *
 * - No text: `key` and `text` are codes (HMAC), and `item_cuid` is the cuid of what was saved.
 * - A key counts for 24 hours, and the prune step `sent_texts` (daily) deletes it after that: a line stays 2 days at most.
 * - No key to the item: the line goes with the account, or with its day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sent_texts', static function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('key', 64);
            $table->char('text', 64);
            $table->string('item_cuid', 32);
            $table->timestamp('created_at');

            $table->primary(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sent_texts');
    }
};
