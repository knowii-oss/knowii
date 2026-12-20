<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports and moderation cases (#1394, ADR 0081):
 *
 * - moderation_cases: one case per reported item, with a copy of the item, its author, its state and later the decision
 *   of the team. One open case per item. The item columns are `nullOnDelete` with the check "at most one": a case
 *   outlives its item, as the record of a decision (the exception to ADR 0014 that ADR 0081 writes);
 * - reports: one row per person who reported the item of a case, with the reason, the text and the statement of good
 *   faith. One report per person and case.
 *
 * Both tables are new and empty, so their checks are added in the transaction of the migration. A later column on
 * moderation_cases adds its checks `NOT VALID`, then validates them (ADR 0081, point 9). The value lists are literals:
 * the enums change over time, a migration must not.
 */
return new class extends Migration
{
    private const array ITEM_KINDS = ['post', 'comment', 'chat_message', 'direct_message', 'resource', 'profile'];

    private const array SOURCES = ['report', 'team'];

    private const array STATUSES = ['open', 'decided', 'gone', 'not_decided'];

    private const array CONTENT_ACTIONS = ['kept', 'removed', 'removed_with_replies'];

    private const array GROUNDS = ['policy_illegal', 'policy_harassment', 'policy_minors', 'policy_personal_data', 'policy_impersonation', 'policy_spam', 'policy_malware', 'policy_rights', 'community_rules'];

    private const array REASONS = ['spam', 'harassment', 'rules', 'illegal', 'other'];

    // Constants::REPORT_TEXT_MAX_LENGTH and Constants::MODERATION_NOTE_MAX_LENGTH, as numbers: a migration must not change
    private const int TEXT_MAX_LENGTH = 1000;

    public function up(): void
    {
        Schema::create('moderation_cases', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            // The cases of a community go with it
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->string('item_kind', 20);
            // The item: at most one column, null once the item is gone. The case stays: it is the record of a decision
            $table->foreignId('post_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained()->nullOnDelete();
            // A chat message of a space, or a direct message
            $table->foreignId('chat_message_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('community_resource_id')->nullable()->constrained()->nullOnDelete();
            // The profile of a member: the user
            $table->foreignId('profile_user_id')->nullable()->constrained('users')->nullOnDelete();
            // What the item was, kept when it goes: the cuid of the item, the cuid of the user for a profile
            $table->string('item_cuid');
            // The space of the item, which scopes who reads the case; null for a direct message and a profile
            $table->foreignId('space_id')->nullable()->constrained()->nullOnDelete();
            // The conversation of a direct message (slice R2c)
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            // The author at the first report: a marker clears the author of the item, not this one. A deleted account
            // leaves a case about "Deleted member"
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20)->default('report');
            $table->string('status', 20)->default('open');
            // The copy of the item at the first report, cleared when the case closes without a decision
            $table->string('content_title')->nullable();
            $table->text('content_copy')->nullable();
            $table->timestamp('content_copied_at')->nullable();
            // The decision (slice R2b)
            $table->string('content_action', 30)->nullable();
            $table->boolean('member_removed')->default(false);
            $table->string('ground', 40)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            // Set for every closed state: the retention counts from it
            $table->timestamp('closed_at')->nullable();
            // Set by the operator while a complaint or a request of an authority is open: the prune skips the case
            $table->timestamp('held_at')->nullable();
            $table->timestamps();

            // The queue of a community: its open cases, oldest first, and its closed ones
            $table->index(['community_id', 'status', 'created_at']);
            // The decisions about the content of a person
            $table->index(['author_id', 'status']);
            // The prune: the closed cases after their period
            $table->index(['status', 'closed_at']);
        });

        // One open case per item: a second report joins it
        DB::statement("CREATE UNIQUE INDEX moderation_cases_open_item_unique ON moderation_cases (community_id, item_kind, item_cuid) WHERE status = 'open'");
        // The delete of an item, a space, a conversation or an account sets its column to null here: a partial index of the
        // rows that point at something lets each delete find its cases without reading the whole table
        foreach (['post_id', 'comment_id', 'chat_message_id', 'community_resource_id', 'profile_user_id', 'space_id', 'conversation_id', 'decided_by'] as $column) {
            DB::statement("CREATE INDEX moderation_cases_{$column}_index ON moderation_cases ({$column}) WHERE {$column} IS NOT NULL");
        }

        $checks = [
            'item_kind' => 'item_kind IN ('.self::quoted(self::ITEM_KINDS).')',
            'source' => 'source IN ('.self::quoted(self::SOURCES).')',
            'status' => 'status IN ('.self::quoted(self::STATUSES).')',
            'content_action' => 'content_action IS NULL OR content_action IN ('.self::quoted(self::CONTENT_ACTIONS).')',
            'ground' => 'ground IS NULL OR ground IN ('.self::quoted(self::GROUNDS).')',
            // At most one item column (ADR 0081, the exception to ADR 0014)
            'one_item' => 'num_nonnulls(post_id, comment_id, chat_message_id, community_resource_id, profile_user_id) <= 1',
            // A set item column is the column of the kind
            'item_column' => "(item_kind = 'post' OR post_id IS NULL)"
                ." AND (item_kind = 'comment' OR comment_id IS NULL)"
                ." AND (item_kind IN ('chat_message', 'direct_message') OR chat_message_id IS NULL)"
                ." AND (item_kind = 'resource' OR community_resource_id IS NULL)"
                ." AND (item_kind = 'profile' OR profile_user_id IS NULL)",
            // An open case has no decision and is not closed; a closed one has the time of its close
            'states' => "(status = 'open' AND content_action IS NULL AND decided_at IS NULL AND closed_at IS NULL AND NOT member_removed)"
                ." OR (status = 'decided' AND content_action IS NOT NULL AND decided_at IS NOT NULL AND closed_at IS NOT NULL)"
                ." OR (status IN ('gone', 'not_decided') AND content_action IS NULL AND closed_at IS NOT NULL AND content_title IS NULL AND content_copy IS NULL)",
            // A removal names its rule
            'removal_ground' => "ground IS NOT NULL OR (NOT member_removed AND (content_action IS NULL OR content_action = 'kept'))",
            'note_length' => 'note IS NULL OR char_length(note) <= '.self::TEXT_MAX_LENGTH,
        ];
        foreach ($checks as $name => $check) {
            DB::statement("ALTER TABLE moderation_cases ADD CONSTRAINT moderation_cases_{$name}_check CHECK ({$check})");
        }

        Schema::create('reports', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            // A report has no use without its case
            $table->foreignId('moderation_case_id')->constrained()->cascadeOnDelete();
            // A deleted account leaves its reports, as "Deleted member", without their text (DeleteUser)
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 20);
            // Plain text of several lines
            $table->text('text')->nullable();
            // "I believe that this report is correct and complete": required with the reason "Against the law"
            $table->boolean('good_faith')->default(false);
            $table->timestamps();

            // One report per person and case: a second click changes nothing
            $table->unique(['moderation_case_id', 'reporter_id']);
            // "Your reports"
            $table->index(['reporter_id', 'created_at']);
            // The delete of a community (the cascade)
            $table->index('community_id');
        });

        DB::statement('ALTER TABLE reports ADD CONSTRAINT reports_reason_check CHECK (reason IN ('.self::quoted(self::REASONS).'))');
        DB::statement("ALTER TABLE reports ADD CONSTRAINT reports_good_faith_check CHECK (reason <> 'illegal' OR good_faith)");
        DB::statement('ALTER TABLE reports ADD CONSTRAINT reports_text_length_check CHECK (text IS NULL OR char_length(text) <= '.self::TEXT_MAX_LENGTH.')');
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
        Schema::dropIfExists('moderation_cases');
    }

    /**
     * @param  list<string>  $values
     */
    private static function quoted(array $values): string
    {
        $pdo = DB::getPdo();

        return implode(', ', array_map(static fn (string $value) => $pdo->quote($value), $values));
    }
};
