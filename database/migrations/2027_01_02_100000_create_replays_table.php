<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Visus\Cuid2\Cuid2;

/**
 * The replay of an event in its own table (#1936, ADR 0096): at most one row for an event, a film or a link, with its state
 * and the day of its publication. Each link of `events.replay_url` becomes a published row, and the column goes.
 *
 * The columns of a stored film are here from the start, null for a link: `disk` is the name of the location of this film.
 */
return new class extends Migration
{
    private const int CHUNK = 500;

    private const array CHECKS = [
        'source' => "source IN ('recording', 'file', 'link')",
        'state' => "state IN ('uploading', 'waiting', 'making', 'ready', 'failed', 'none')",
        // "There is no replay" has no source, and every other row has one
        'none' => "(source IS NULL) = (state = 'none')",
        'link' => "(url IS NOT NULL) = (source IS NOT DISTINCT FROM 'link')",
        // A link and "there is no replay" are in no location
        'film' => "coalesce(source IN ('recording', 'file'), false) OR num_nonnulls(disk, path, size_bytes, duration_ms) = 0",
        'stored' => "source NOT IN ('recording', 'file') OR state <> 'ready' OR num_nonnulls(disk, path, size_bytes) = 3",
        'none_published' => "state <> 'none' OR published_at IS NULL",
    ];

    public function up(): void
    {
        Schema::create('replays', static function (Blueprint $table) {
            $table->id();
            $table->string('cuid')->unique();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('source', 16)->nullable();
            $table->string('url', 2048)->nullable();
            $table->string('state', 16);
            $table->string('disk', 64)->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->timestamp('published_at')->nullable();
            // The delete of an account looks for its rows
            $table->foreignId('published_by_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        foreach (self::CHECKS as $name => $check) {
            DB::statement("ALTER TABLE replays ADD CONSTRAINT replays_{$name}_check CHECK ({$check})");
        }
        // The delete of a community looks for its rows, and the storage of a community is a sum over them
        DB::statement('CREATE INDEX replays_community_id_index ON replays (community_id) INCLUDE (size_bytes)');

        DB::table('events')->select(['id', 'community_id', 'replay_url', 'replay_notified_at', 'updated_at'])->whereRaw("btrim(replay_url) <> ''")
            ->chunkById(self::CHUNK, static function (Collection $events): void {
                DB::table('replays')->insert($events->map(static fn (stdClass $event): array => [
                    'cuid' => (new Cuid2(24))->toString(),
                    'community_id' => $event->community_id,
                    'event_id' => $event->id,
                    'source' => 'link',
                    'url' => $event->replay_url,
                    'state' => 'ready',
                    // The members see the link today: a row without a day would hide it. The day that they were told, else the
                    // last change of the event
                    'published_at' => $event->replay_notified_at ?? $event->updated_at ?? now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->all());
            });

        Schema::table('events', static function (Blueprint $table) {
            $table->dropColumn('replay_url');
        });
    }

    /**
     * Only the published links go back: every member reads the old column. The number of the other rows is in the log
     */
    public function down(): void
    {
        Schema::table('events', static function (Blueprint $table) {
            $table->string('replay_url', 2048)->nullable();
        });
        $back = DB::update("UPDATE events SET replay_url = replays.url FROM replays WHERE replays.event_id = events.id AND replays.source = 'link' AND replays.state = 'ready' AND replays.published_at IS NOT NULL");
        Log::info('The published replay links are in the events again', ['links' => $back, 'rows_without_a_place' => DB::table('replays')->count() - $back]);

        Schema::drop('replays');
    }
};
