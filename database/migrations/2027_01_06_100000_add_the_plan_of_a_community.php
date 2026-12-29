<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The plan of a community (#1910, ADR 0090). No row changes here: `plans:settle` gives each community its first plan, on an instance
 * that has plans.
 *
 * - `communities.plan_key`: the plan that the reasons give now, by its key in the file of the instance. Null: no plan was ever settled.
 * - `communities.kept_plan_key` and `communities.plan_lost_on`: what worked before the plan got smaller, and the day of it.
 * - `community_plan_grants`: each plan and each exemption (the key `all`) that an administrator gave by hand, with its end. A row
 *   stays as long as its community.
 *
 * No check names a plan: the file of the instance does. The values of a check are literals: the code changes over time, a migration
 * must not.
 */
return new class extends Migration
{
    private const array CHECKS = [
        'dates' => 'ends_on >= starts_on',
        'end' => '(ended_at IS NULL) = (end_kind IS NULL)',
        'end_kind' => "end_kind IN ('last_day', 'by_hand', 'replaced')",
        // Only a person who ends it says why
        'end_reason' => "(end_reason IS NOT NULL) = (end_kind IS NOT DISTINCT FROM 'by_hand')",
    ];

    public function up(): void
    {
        Schema::table('communities', static function (Blueprint $table) {
            $table->string('plan_key', 64)->nullable();
            $table->string('kept_plan_key', 64)->nullable();
            $table->date('plan_lost_on')->nullable();
        });

        Schema::create('community_plan_grants', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
            $table->string('plan_key', 64);
            $table->string('reason', 500);
            // The delete of an account looks for its rows
            $table->foreignId('given_by_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_kind', 16)->nullable();
            $table->foreignId('ended_by_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->string('end_reason', 500)->nullable();
            $table->timestamps();
        });
        foreach (self::CHECKS as $name => $check) {
            DB::statement("ALTER TABLE community_plan_grants ADD CONSTRAINT community_plan_grants_{$name}_check CHECK ({$check})");
        }
        // The same plan runs at most once for a community
        DB::statement('CREATE UNIQUE INDEX community_plan_grants_running_unique ON community_plan_grants (community_id, plan_key) WHERE ended_at IS NULL');
    }

    public function down(): void
    {
        Schema::drop('community_plan_grants');
        Schema::table('communities', static function (Blueprint $table) {
            $table->dropColumn(['plan_key', 'kept_plan_key', 'plan_lost_on']);
        });
    }
};
