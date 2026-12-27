<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each access keeps its reasons (#1452, ADR 0088): one row of `access_group_grants` for each reason of a person in a group.
 * `access_group_members` keeps one row for a person and a group, without its two flags: every reader of access reads it as
 * before, and nobody gains or loses an access here.
 *
 * - A flag `manual` becomes a reason `manual`, and `by_rule` a reason `rule`, from the day of the old row. The flag held the
 *   invitations, the links and the new members too, so its reason has no giver and a note that says so. Where the record of a
 *   join names a link that gives the group, and the join was at the moment of the row, the reason is `invite_link`.
 * - `community_invitations.invited_by_id`: who sent the invitation, for the reason that it gives.
 *
 * One transaction. The first lock lets the reads of `access_group_members` go on and holds its writes, so no membership is
 * written between the copy and the end of the flags. The columns go last: that lock is short. The new table is empty when its
 * checks are made, so they read no row. Its foreign keys come after the copy and the indexes: each one holds the writes of the
 * accounts, the links or the groups until the end. The values are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE access_group_members IN SHARE ROW EXCLUSIVE MODE');

        Schema::create('access_group_grants', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid');
            // The group and its community in one key: a reason never names a group of another community
            $table->unsignedBigInteger('community_id');
            $table->unsignedBigInteger('access_group_id');
            $table->unsignedBigInteger('user_id');
            $table->string('kind', 20);
            $table->unsignedBigInteger('granted_by_id')->nullable();
            $table->unsignedBigInteger('invite_link_id')->nullable();
            $table->timestampTz('starts_at')->useCurrent();
            $table->timestampTz('ends_at')->nullable();
            $table->unsignedBigInteger('changed_by_id')->nullable();
            $table->string('note', 120)->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by_id')->nullable();
            $table->timestampTz('reminded_at')->nullable();
        });
        DB::statement("ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_kind_check CHECK (kind IN ('manual', 'invitation', 'invite_link', 'new_member', 'rule'))");
        DB::statement("ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_invite_link_check CHECK (invite_link_id IS NULL OR kind = 'invite_link')");
        DB::statement('ALTER TABLE access_group_grants ADD CONSTRAINT access_group_grants_ends_at_check CHECK (ends_at IS NULL OR ends_at > starts_at)');

        DB::statement(<<<'SQL'
            INSERT INTO access_group_grants (cuid, community_id, access_group_id, user_id, kind, invite_link_id, starts_at, note)
            SELECT 'c' || left(replace(gen_random_uuid()::text, '-', ''), 23), g.community_id, m.access_group_id, m.user_id,
                CASE WHEN l.id IS NULL THEN 'manual' ELSE 'invite_link' END, l.id, m.created_at,
                CASE WHEN l.id IS NULL THEN 'Given before the reasons were kept' END
            FROM access_group_members m
            JOIN access_groups g ON g.id = m.access_group_id
            LEFT JOIN LATERAL (
                SELECT u.invite_link_id AS id
                FROM invite_link_uses u
                JOIN invite_link_access_groups lg ON lg.invite_link_id = u.invite_link_id AND lg.access_group_id = m.access_group_id
                WHERE u.user_id = m.user_id AND u.created_at BETWEEN m.created_at - interval '1 minute' AND m.created_at + interval '1 minute'
                ORDER BY u.id
                LIMIT 1
            ) l ON true
            WHERE m.manual
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO access_group_grants (cuid, community_id, access_group_id, user_id, kind, starts_at)
            SELECT 'c' || left(replace(gen_random_uuid()::text, '-', ''), 23), g.community_id, m.access_group_id, m.user_id, 'rule', m.created_at
            FROM access_group_members m
            JOIN access_groups g ON g.id = m.access_group_id
            WHERE m.by_rule
            SQL);

        Schema::table('access_group_grants', static function (Blueprint $table) {
            $table->unique('cuid');
            // The reasons of a person in a group, the ended ones too, and the delete of a group
            $table->index(['access_group_id', 'user_id']);
            $table->index(['community_id', 'user_id']);
            $table->index('user_id');
        });
        // One open reason of each kind. The index names its kinds: a purchase and a cohort get an index of their own
        DB::statement("CREATE UNIQUE INDEX access_group_grants_open_unique ON access_group_grants (access_group_id, user_id, kind) WHERE ended_at IS NULL AND kind IN ('manual', 'invitation', 'invite_link', 'new_member', 'rule')");
        // The starts and the ends that come, and the prune of the ended ones
        DB::statement('CREATE INDEX access_group_grants_starts_at_index ON access_group_grants (starts_at) WHERE ended_at IS NULL');
        DB::statement('CREATE INDEX access_group_grants_ends_at_index ON access_group_grants (ends_at) WHERE ended_at IS NULL AND ends_at IS NOT NULL');
        DB::statement('CREATE INDEX access_group_grants_ended_at_index ON access_group_grants (ended_at) WHERE ended_at IS NOT NULL');
        // The delete of an account or of a link looks for its reasons
        foreach (['granted_by_id', 'invite_link_id', 'changed_by_id', 'ended_by_id'] as $column) {
            DB::statement("CREATE INDEX access_group_grants_{$column}_index ON access_group_grants ({$column}) WHERE {$column} IS NOT NULL");
        }

        // The foreign keys after the copy and the indexes: each one holds the writes of the table that it names (the accounts,
        // the links, the groups) until the end of the transaction
        Schema::table('access_group_grants', static function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            // A deleted account or link leaves the reason, without its name
            $table->foreign('granted_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('invite_link_id')->references('id')->on('invite_links')->nullOnDelete();
            $table->foreign('changed_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('ended_by_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign(['access_group_id', 'community_id'])->references(['id', 'community_id'])->on('access_groups')->cascadeOnDelete();
        });

        Schema::table('community_invitations', static function (Blueprint $table) {
            // A deleted account leaves the invitation, without its sender
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index('invited_by_id');
        });

        DB::statement('ALTER TABLE access_group_members DROP CONSTRAINT IF EXISTS access_group_members_source_check');
        Schema::table('access_group_members', static function (Blueprint $table) {
            $table->dropColumn(['manual', 'by_rule']);
        });
    }

    public function down(): void
    {
        Schema::table('access_group_members', static function (Blueprint $table) {
            $table->boolean('manual')->default(true);
            $table->boolean('by_rule')->default(false);
        });
        // The flags of the reasons that hold. Two flags hold no more: the kind, the giver and the dates go
        DB::statement(<<<'SQL'
            UPDATE access_group_members m SET by_rule = true, manual = EXISTS (
                SELECT 1 FROM access_group_grants o
                WHERE o.access_group_id = m.access_group_id AND o.user_id = m.user_id AND o.ended_at IS NULL AND o.kind <> 'rule'
            )
            FROM access_group_grants r
            WHERE r.access_group_id = m.access_group_id AND r.user_id = m.user_id AND r.ended_at IS NULL AND r.kind = 'rule'
            SQL);
        DB::statement('ALTER TABLE access_group_members ADD CONSTRAINT access_group_members_source_check CHECK (manual OR by_rule)');

        Schema::table('community_invitations', static function (Blueprint $table) {
            $table->dropConstrainedForeignId('invited_by_id');
        });
        Schema::drop('access_group_grants');
    }
};
