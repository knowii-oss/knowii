<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts with something that waits for a notification email (#1393, ADR 0084): one row for each account, with the
 * moment when the planner looks at it again. No content: what waits is read from the notifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_mail_waits', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            // One row per account: a new line of the account joins the row that waits
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamp('due_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_mail_waits');
    }
};
