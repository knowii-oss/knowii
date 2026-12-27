<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The storage of a community is a sum over its rows (#1909, ADR 0089): nothing counts up or down.
 *
 * - `uploads.stored_bytes`: the original and its smaller versions. Null: not measured yet (`uploads:measure`), and the size of
 *   the original counts;
 * - `community_resources.captured_images_bytes`: the images of the captured article. Null: not measured yet, for the rows of
 *   before; a new row has 0;
 * - one index for each part of the sum. The one of the images is also in the order of the size, for the list of the largest files;
 * - `storage_alerts`: one row for each message ("nearly full", "full") that still holds, for a community or, for the personal
 *   communities, for an account. A row that goes takes its notifications with it;
 * - `notifications.storage_alert_id`: the item of these notifications (ADR 0014).
 *
 * The checks and the key are added `NOT VALID`, then validated in a step of their own (the model is
 * add_notice_to_chat_messages), and the indexes of the full tables are built while the reads and the writes go on. Each step
 * runs only when its result is missing, so a run that stopped goes on from there; an index that it left half built goes first.
 * The kinds are literals: an enum changes over time, a migration must not.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string INDEX_IMAGES = 'uploads_storage_index';

    private const string INDEX_MATERIALS = 'course_materials_storage_index';

    private const string INDEX_ARTICLES = 'community_resources_storage_index';

    private const string INDEX_PERSONAL = 'communities_personal_owner_index';

    private const string INDEX_NOTIFICATIONS = 'notifications_storage_alert_unique';

    public function up(): void
    {
        DB::transaction(static function () {
            if (! Schema::hasColumn('uploads', 'stored_bytes')) {
                Schema::table('uploads', static function (Blueprint $table) {
                    $table->bigInteger('stored_bytes')->nullable();
                });
            }
            self::addConstraint('uploads', 'uploads_stored_bytes_check', 'CHECK (stored_bytes >= size_bytes)');

            if (! Schema::hasColumn('community_resources', 'captured_images_bytes')) {
                Schema::table('community_resources', static function (Blueprint $table) {
                    $table->bigInteger('captured_images_bytes')->nullable();
                });
                // After the add: the rows of before stay null
                DB::statement('ALTER TABLE community_resources ALTER COLUMN captured_images_bytes SET DEFAULT 0');
            }
            self::addConstraint('community_resources', 'community_resources_captured_images_bytes_check', 'CHECK (captured_images_bytes >= 0)');
        });
        DB::statement('ALTER TABLE uploads VALIDATE CONSTRAINT uploads_stored_bytes_check');
        DB::statement('ALTER TABLE community_resources VALIDATE CONSTRAINT community_resources_captured_images_bytes_check');

        self::addIndex(self::INDEX_IMAGES, 'INDEX', 'uploads (community_id, (coalesce(stored_bytes, size_bytes)) DESC) INCLUDE (size_bytes, stored_bytes)');
        self::addIndex(self::INDEX_MATERIALS, 'INDEX', 'course_materials (community_id) INCLUDE (size_bytes) WHERE size_bytes IS NOT NULL');
        self::addIndex(self::INDEX_ARTICLES, 'INDEX', 'community_resources (community_id) INCLUDE (captured_images_bytes) WHERE captured_images_bytes > 0');
        self::addIndex(self::INDEX_PERSONAL, 'INDEX', "communities (owner_id) WHERE visibility = 'personal'");

        DB::transaction(static function () {
            if (! Schema::hasTable('storage_alerts')) {
                Schema::create('storage_alerts', static function (Blueprint $table) {
                    $table->id();
                    $table->string('cuid')->unique();
                    $table->foreignId('community_id')->nullable()->constrained()->cascadeOnDelete();
                    $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                    $table->smallInteger('percent');
                    $table->bigInteger('used_bytes');
                    $table->bigInteger('limit_bytes');
                    $table->timestamp('created_at')->useCurrent();
                    $table->unique(['community_id', 'percent']);
                    $table->unique(['user_id', 'percent']);
                });
                DB::statement('ALTER TABLE storage_alerts ADD CONSTRAINT storage_alerts_one_target CHECK (num_nonnulls(community_id, user_id) = 1)');
                DB::statement('ALTER TABLE storage_alerts ADD CONSTRAINT storage_alerts_percent_check CHECK (percent IN (80, 100))');
            }

            if (! Schema::hasColumn('notifications', 'storage_alert_id')) {
                Schema::table('notifications', static function (Blueprint $table) {
                    $table->bigInteger('storage_alert_id')->nullable();
                });
                DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            }
            self::addConstraint('notifications', 'notifications_storage_alert_id_foreign', 'FOREIGN KEY (storage_alert_id) REFERENCES storage_alerts (id) ON DELETE CASCADE');
            self::addConstraint('notifications', 'notifications_one_item', 'CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id, storage_alert_id) = 1)');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_storage_alert_id_foreign');
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');

        // One line for each person and message: a job that runs again writes nothing twice. It also serves the cascade
        self::addIndex(self::INDEX_NOTIFICATIONS, 'UNIQUE INDEX', 'notifications (storage_alert_id, user_id) WHERE storage_alert_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::transaction(static function () {
            // The code before this migration does not know this kind
            DB::table('notifications')->where('kind', 'storage')->delete();
            DB::statement('ALTER TABLE notifications DROP CONSTRAINT IF EXISTS notifications_one_item');
            // Its key and its index go with it
            DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS storage_alert_id');
            self::addConstraint('notifications', 'notifications_one_item', 'CHECK (num_nonnulls(post_id, comment_id, chat_message_id, page_id, event_id, moderation_case_id) = 1)');
            Schema::dropIfExists('storage_alerts');

            foreach ([self::INDEX_PERSONAL, self::INDEX_ARTICLES, self::INDEX_MATERIALS, self::INDEX_IMAGES] as $index) {
                DB::statement('DROP INDEX IF EXISTS '.$index);
            }
            DB::statement('ALTER TABLE community_resources DROP COLUMN IF EXISTS captured_images_bytes');
            DB::statement('ALTER TABLE uploads DROP COLUMN IF EXISTS stored_bytes');
        });
        DB::statement('ALTER TABLE notifications VALIDATE CONSTRAINT notifications_one_item');
    }

    private static function addConstraint(string $table, string $name, string $rule): void
    {
        if (! DB::table('pg_constraint')->whereRaw('conrelid = ?::regclass', [$table])->where('conname', $name)->exists()) {
            DB::statement('ALTER TABLE '.$table.' ADD CONSTRAINT '.$name.' '.$rule.' NOT VALID');
        }
    }

    private static function addIndex(string $name, string $kind, string $rule): void
    {
        $isHalfBuilt = DB::table('pg_index')->whereRaw('indexrelid = to_regclass(?)', [$name])->where('indisvalid', false)->exists();
        if ($isHalfBuilt) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.$name);
        }
        DB::statement('CREATE '.$kind.' CONCURRENTLY IF NOT EXISTS '.$name.' ON '.$rule);
    }
};
