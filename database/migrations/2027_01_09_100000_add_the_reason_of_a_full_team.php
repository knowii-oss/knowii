<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A row of an import of invitations can be refused because the team of the community has no free place (#1910). The check of the
 * reasons takes one more value, and no row changes. No code writes the value yet: the version before the one that writes it can
 * read it, so an instance can go back by one version.
 *
 * The check is added `NOT VALID`, then validated in a step of its own: the reads and the writes of the table do not wait for the
 * scan. A run that stopped half way can start again. The list is a literal: the enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array BEFORE = [
        'extra_cells', 'cell_too_long', 'invalid_email', 'duplicate_in_file', 'unknown_role', 'role_not_allowed', 'access_groups_not_allowed', 'unknown_access_group',
        'ambiguous_access_group', 'tags_not_allowed', 'unknown_tag', 'too_many_tags', 'already_member', 'removed_by_manager', 'pending_invitation',
    ];

    public function up(): void
    {
        self::allow([...self::BEFORE, 'team_full']);
    }

    public function down(): void
    {
        // The code before this migration does not know the reason. The row stays refused, for its role
        self::allow(self::BEFORE, static fn () => DB::table('invitation_import_rows')->where('reason', 'team_full')->update(['reason' => 'role_not_allowed']));
    }

    /**
     * @param  list<string>  $reasons
     */
    private static function allow(array $reasons, ?Closure $before = null): void
    {
        DB::transaction(static function () use ($reasons, $before) {
            DB::statement('ALTER TABLE invitation_import_rows DROP CONSTRAINT IF EXISTS invitation_import_rows_reason_check');
            if ($before !== null) {
                $before();
            }
            DB::statement("ALTER TABLE invitation_import_rows ADD CONSTRAINT invitation_import_rows_reason_check CHECK (reason IS NULL OR reason IN ('".implode("','", $reasons)."')) NOT VALID");
        });
        DB::statement('ALTER TABLE invitation_import_rows VALIDATE CONSTRAINT invitation_import_rows_reason_check');
    }
};
