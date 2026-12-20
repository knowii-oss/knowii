<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Locked spaces (#1421, ADR 0082):
 *
 * - spaces.show_locked: the managers show a space for access groups to the members without access, with a lock. False for
 *   every space; true only on a `groups` space (a check);
 * - space_lock_screens: one lock screen per space (a title, a Markdown text, an image and its text, the ways in);
 * - upload_usages.space_lock_screen_id: the image and the images of the text stay while the lock screen shows them
 *   (ADR 0014), so the check of one item counts the new column.
 *
 * The checks and the foreign key of `upload_usages` are added `NOT VALID`, then validated each in a step of its own, as in
 * 2026_12_18_100100_add_notice_to_chat_messages: the add takes the lock of the table for a moment only, and the validation
 * reads the rows under a lock that lets the reads and the writes of the table go on. Each step runs only when its result
 * is missing, so a run that stopped half way goes on from there.
 *
 * The value lists are literals: the code changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array UPLOAD_USAGE_ITEMS = ['post_id', 'comment_id', 'page_id', 'chat_message_id', 'event_id'];

    private const string ITEM_CHECK = 'upload_usages_one_item';

    private const string USAGE_FOREIGN_KEY = 'upload_usages_space_lock_screen_id_foreign';

    private const string SHOW_LOCKED_CHECK = 'spaces_show_locked_check';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('spaces', 'show_locked')) {
                Schema::table('spaces', static function (Blueprint $table) {
                    $table->boolean('show_locked')->default(false);
                });
            }

            if (! self::constraintExists('spaces', self::SHOW_LOCKED_CHECK)) {
                DB::statement('ALTER TABLE spaces ADD CONSTRAINT '.self::SHOW_LOCKED_CHECK." CHECK (NOT show_locked OR visibility = 'groups') NOT VALID");
            }

            if (! Schema::hasTable('space_lock_screens')) {
                Schema::create('space_lock_screens', static function (Blueprint $table) {
                    $table->id();
                    $table->string('cuid')->unique();
                    // Indexed: the export and the deletion of a community read the lock screens by community
                    $table->foreignId('community_id')->index()->constrained()->cascadeOnDelete();
                    // One lock screen per space; it goes with its space
                    $table->foreignId('space_id')->unique()->constrained()->cascadeOnDelete();
                    // Null: the name of the space
                    $table->string('title', 100)->nullable();
                    $table->text('body')->nullable();
                    $table->text('body_html')->nullable();
                    // A deleted upload removes the image, not the lock screen
                    $table->foreignId('image_upload_id')->nullable()->constrained('uploads')->nullOnDelete();
                    // Empty: a decorative image
                    $table->string('image_alt', 125)->nullable();
                    // A list of {name, text, url}, 5 at most, in their order
                    $table->jsonb('ways_in')->default('[]');
                    $table->timestamps();
                });
            }

            if (! Schema::hasColumn('upload_usages', 'space_lock_screen_id')) {
                Schema::table('upload_usages', static function (Blueprint $table) {
                    $table->unsignedBigInteger('space_lock_screen_id')->nullable();
                    $table->unique(['upload_id', 'space_lock_screen_id']);
                    $table->index('space_lock_screen_id');
                });
            }

            if (! self::constraintExists('upload_usages', self::USAGE_FOREIGN_KEY)) {
                DB::statement('ALTER TABLE upload_usages ADD CONSTRAINT '.self::USAGE_FOREIGN_KEY.' FOREIGN KEY (space_lock_screen_id) REFERENCES space_lock_screens (id) ON DELETE CASCADE NOT VALID');
            }

            // The check of one item, with the new column: replaced only when it does not name it yet
            $definition = DB::table('pg_constraint')->whereRaw("conrelid = 'upload_usages'::regclass")->where('conname', self::ITEM_CHECK)->selectRaw('pg_get_constraintdef(oid) as definition')->value('definition');
            if (! is_string($definition) || ! str_contains($definition, 'space_lock_screen_id')) {
                DB::statement('ALTER TABLE upload_usages DROP CONSTRAINT IF EXISTS '.self::ITEM_CHECK);
                DB::statement('ALTER TABLE upload_usages ADD CONSTRAINT '.self::ITEM_CHECK.' CHECK (num_nonnulls('.implode(', ', [...self::UPLOAD_USAGE_ITEMS, 'space_lock_screen_id']).') = 1) NOT VALID');
            }
        });

        // Every space has show_locked false, and every usage row names one item of before: the validations find no row
        // against them
        DB::statement('ALTER TABLE spaces VALIDATE CONSTRAINT '.self::SHOW_LOCKED_CHECK);
        DB::statement('ALTER TABLE upload_usages VALIDATE CONSTRAINT '.self::USAGE_FOREIGN_KEY);
        DB::statement('ALTER TABLE upload_usages VALIDATE CONSTRAINT '.self::ITEM_CHECK);
    }

    public function down(): void
    {
        DB::table('upload_usages')->whereNotNull('space_lock_screen_id')->delete();
        DB::statement('ALTER TABLE upload_usages DROP CONSTRAINT IF EXISTS '.self::ITEM_CHECK);
        DB::statement('ALTER TABLE upload_usages ADD CONSTRAINT '.self::ITEM_CHECK.' CHECK (num_nonnulls('.implode(', ', self::UPLOAD_USAGE_ITEMS).') = 1)');
        DB::statement('ALTER TABLE upload_usages DROP CONSTRAINT IF EXISTS '.self::USAGE_FOREIGN_KEY);
        Schema::table('upload_usages', static function (Blueprint $table) {
            $table->dropUnique(['upload_id', 'space_lock_screen_id']);
            $table->dropIndex(['space_lock_screen_id']);
            $table->dropColumn('space_lock_screen_id');
        });

        Schema::dropIfExists('space_lock_screens');

        DB::statement('ALTER TABLE spaces DROP CONSTRAINT IF EXISTS '.self::SHOW_LOCKED_CHECK);
        Schema::table('spaces', static function (Blueprint $table) {
            $table->dropColumn('show_locked');
        });
    }

    private static function constraintExists(string $table, string $name): bool
    {
        return DB::table('pg_constraint')->whereRaw('conrelid = ?::regclass', [$table])->where('conname', $name)->exists();
    }
};
