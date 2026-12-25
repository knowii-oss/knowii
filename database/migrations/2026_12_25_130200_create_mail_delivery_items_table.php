<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a notification email carried (#1393, ADR 0084): one row for each line of the notifications, or for each conversation,
 * with the highest comment or message that the email held. A line that is not seen takes the later replies of its thread, so
 * the next email holds only what comes after it. No text. The rows go with the row of the delivery log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_delivery_items', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('mail_delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->index()->constrained()->cascadeOnDelete();
            // The id of a comment, a chat message or a post: not a foreign key, the item can be deleted
            $table->unsignedBigInteger('through_item_id');
            $table->timestamps();

            $table->unique(['mail_delivery_id', 'notification_id']);
            $table->unique(['mail_delivery_id', 'conversation_id']);
        });

        // Exactly one (ADR 0014)
        DB::statement('ALTER TABLE mail_delivery_items ADD CONSTRAINT mail_delivery_items_one_subject CHECK (num_nonnulls(notification_id, conversation_id) = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_delivery_items');
    }
};
