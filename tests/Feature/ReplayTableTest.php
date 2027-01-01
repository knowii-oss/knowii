<?php

use App\Enums\KnowiiReplaySource;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What the database holds true of the replays (#1936, ADR 0096), whatever the code does, and the migration that takes the
 * links of the events there and back.
 */

function replayMigration(): object
{
    // This table came later, and names it (#1941)
    Schema::dropIfExists('replay_people');

    return require database_path('migrations/2027_01_02_100000_create_replays_table.php');
}

/** The model asks for a column that came later (#1941) */
function replayUp(object $migration): void
{
    $migration->up();
    Schema::table('replays', static fn ($table) => $table->boolean('is_next')->default(false));
}

/**
 * The column of before, on an event of before
 */
function replayOldLink(Event $event): ?string
{
    return DB::table('events')->where('id', $event->id)->value('replay_url');
}

test('the table refuses a row that says two things', function (array $values, string $check) {
    $event = Event::factory()->past()->create();
    $row = ['cuid' => 'abc', 'community_id' => $event->community_id, 'event_id' => $event->id, 'source' => 'link', 'url' => 'https://example.com', 'state' => 'ready', ...$values];

    expect(fn () => DB::transaction(fn () => DB::table('replays')->insert($row)))->toThrow(QueryException::class, "replays_{$check}_check");
})->with([
    'an unknown source' => [['source' => 'tape', 'url' => null], 'source'],
    'an unknown state' => [['state' => 'lost'], 'state'],
    'no source, and a state of a film' => [['source' => null, 'url' => null], 'none'],
    '"there is no replay" with a source' => [['state' => 'none'], 'none'],
    'a link without an address' => [['url' => null], 'link'],
    'a film with an address' => [['source' => 'file', 'state' => 'making'], 'link'],
    '"there is no replay" with an address' => [['source' => null, 'state' => 'none'], 'link'],
    'a link in a location' => [['disk' => 'replays'], 'film'],
    'a link with a size' => [['size_bytes' => 10], 'film'],
    '"there is no replay" with a size' => [['source' => null, 'url' => null, 'state' => 'none', 'size_bytes' => 10], 'film'],
    'a film that is ready and is nowhere' => [['source' => 'recording', 'url' => null], 'stored'],
    'a film that is ready without its size' => [['source' => 'recording', 'url' => null, 'disk' => 'replays', 'path' => 'a.mp4'], 'stored'],
    '"there is no replay" that is published' => [['source' => null, 'url' => null, 'state' => 'none', 'published_at' => '2027-01-01'], 'none_published'],
]);

test('the table takes a link, "there is no replay", and a film in each of its states', function () {
    Replay::factory()->create();
    Replay::factory()->unpublished()->create();
    Replay::factory()->none()->create();
    foreach (KnowiiReplaySource::cases() as $source) {
        if ($source !== KnowiiReplaySource::Link) {
            Replay::factory()->film($source)->create();
            foreach (['uploading', 'waiting', 'making', 'failed'] as $state) {
                Replay::factory()->unpublished()->create(['source' => $source, 'url' => null, 'state' => $state]);
            }
        }
    }

    expect(Replay::query()->count())->toBe(13);
});

test('an event has at most one replay, which goes with the event and the community, and stays when the person who published it leaves Knowii', function () {
    $person = User::factory()->create();
    [$first, $second] = [Replay::factory()->create(['published_by_id' => $person->id]), Replay::factory()->create()];
    expect(fn () => DB::transaction(fn () => Replay::factory()->of($first->event)->create()))->toThrow(QueryException::class, 'replays_event_id_is_next_unique');

    DB::table('users')->where('id', $person->id)->delete();
    expect($first->fresh()->published_by_id)->toBeNull()->and($first->fresh()->published_at)->not->toBeNull();

    DB::table('events')->where('id', $first->event_id)->delete();
    DB::table('communities')->where('id', $second->community_id)->delete();
    expect(Replay::query()->count())->toBe(0);
});

test('a newer film is beside the replay, at most one, from a recording, and never published (#1941)', function () {
    $event = Event::factory()->past()->create();
    $next = ['is_next' => true, 'published_at' => null, 'recordings' => ['a' => 0]];
    $film = Replay::factory()->film()->of($event);
    [$film->create(), $film->create($next)];
    expect($event->replay->is_next)->toBeFalse()->and($event->nextReplay->is_next)->toBeTrue();

    foreach ([[...$next, 'published_at' => now()], [...$next, 'recordings' => null], [...$next, 'goes_at' => now(), 'taken_out_at' => now()], [...$next, 'source' => KnowiiReplaySource::File]] as $wrong) {
        expect(fn () => DB::transaction(fn () => Replay::factory()->film()->create($wrong)))->toThrow(QueryException::class, 'replays_next_check');
    }
    expect(fn () => DB::transaction(fn () => $film->create($next)))->toThrow(QueryException::class, 'replays_event_id_is_next_unique');
});

test('down: a newer film and its line go, the replay of now stays, and up brings the place of a second one again (#1941)', function () {
    $event = Event::factory()->past()->create();
    $film = Replay::factory()->film()->of($event);
    [$now] = [$film->create(), $film->create(['is_next' => true, 'published_at' => null, 'recordings' => ['a' => 0]])];
    $line = static fn (string $about): array => ['cuid' => $about, 'user_id' => $event->host_id, 'community_id' => $event->community_id, 'event_id' => $event->id, 'kind' => 'event_recording', 'dedupe_key' => "event_recording:{$about}:{$event->id}", 'created_at' => now(), 'updated_at' => now()];
    // One line about the replay of now, one about the newer one and one about the people who did not agree: never two of one kind
    expect(DB::table('notifications')->insertOrIgnore([$line('event'), $line('goes'), $line('next'), $line('requests')]))->toBe(3);
    $migration = require database_path('migrations/2027_01_20_100000_add_the_next_film_to_replays.php');

    $migration->down();
    expect(DB::table('replays')->pluck('id')->all())->toBe([$now->id])
        ->and(DB::table('notifications')->orderBy('id')->pluck('cuid')->all())->toBe(['event', 'requests'])
        ->and(DB::table('notifications')->insertOrIgnore($line('goes')))->toBe(0)
        ->and(fn () => DB::transaction(fn () => DB::table('replays')->insert(['cuid' => 'b', 'community_id' => $event->community_id, 'event_id' => $event->id, 'source' => 'link', 'url' => 'https://example.com', 'state' => 'ready'])))->toThrow(QueryException::class, 'replays_event_id_unique');

    $migration->up();
    expect($event->replay()->sole()->id)->toBe($now->id)
        ->and($film->create(['is_next' => true, 'published_at' => null, 'recordings' => ['a' => 0]])->exists)->toBeTrue();
});

test('up: each event with a link gets a published row, a cancelled one too, and an event without a link gets none', function () {
    $migration = replayMigration();
    $migration->down();
    $told = Event::factory()->past()->create();
    $untold = Event::factory()->past()->cancelled()->create();
    [$blank, $without] = Event::factory()->past()->count(2)->create()->all();
    DB::table('events')->where('id', $told->id)->update(['replay_url' => 'https://example.com/told', 'replay_notified_at' => '2026-11-02 10:00:00', 'updated_at' => '2026-11-05 10:00:00']);
    DB::table('events')->where('id', $untold->id)->update(['replay_url' => 'https://example.com/untold', 'updated_at' => '2026-11-06 10:00:00']);
    DB::table('events')->where('id', $blank->id)->update(['replay_url' => '  ']);

    replayUp($migration);

    expect(Schema::hasColumn('events', 'replay_url'))->toBeFalse()
        ->and(Replay::query()->count())->toBe(2)
        ->and($without->fresh()->replay)->toBeNull();
    foreach ([[$told, 'told', '2026-11-02 10:00:00'], [$untold, 'untold', '2026-11-06 10:00:00']] as [$event, $word, $day]) {
        // The row itself: a cancelled event keeps its replay, and its readers do not see it
        $replay = $event->fresh()->replay;
        expect($replay?->url)->toBe('https://example.com/'.$word)
            ->and($replay->source)->toBe(KnowiiReplaySource::Link)
            ->and($replay->community_id)->toBe($event->community_id)
            ->and($replay->cuid)->toMatch('/^[a-z][a-z0-9]{23}$/')
            ->and($replay->published_at->toDateTimeString())->toBe($day)
            ->and($replay->published_by_id)->toBeNull();
    }
});

test('up: a link of an event without a day stays published', function () {
    $migration = replayMigration();
    $migration->down();
    $event = Event::factory()->past()->create();
    DB::table('events')->where('id', $event->id)->update(['replay_url' => 'https://example.com/no-day', 'replay_notified_at' => null, 'updated_at' => null]);

    replayUp($migration);

    expect($event->fresh()->publishedReplay()?->url)->toBe('https://example.com/no-day');
});

test('up: more events than one chunk', function () {
    $migration = replayMigration();
    $migration->down();
    $event = Event::factory()->past()->create();
    $row = (array) DB::table('events')->find($event->id);
    unset($row['id']);
    DB::table('events')->insert(array_map(static fn (int $n): array => [...$row, 'cuid' => 'copy'.$n, 'slug' => 'copy-'.$n, 'replay_url' => 'https://example.com/'.$n], range(1, 501)));

    replayUp($migration);

    expect(Replay::query()->count())->toBe(501)->and(Replay::query()->distinct()->count('url'))->toBe(501);
});

test('down: only the published links go back to the events, and up brings them again', function () {
    $published = Event::factory()->past()->withReplay('https://example.com/published')->create();
    $hidden = Event::factory()->past()->withReplay('https://example.com/hidden', published: false)->create();
    $none = Replay::factory()->none()->create()->event;
    $film = Replay::factory()->film()->create()->event;

    replayMigration()->down();

    expect(Schema::hasTable('replays'))->toBeFalse()
        ->and(replayOldLink($published))->toBe('https://example.com/published')
        ->and(replayOldLink($hidden))->toBeNull()
        ->and(replayOldLink($none))->toBeNull()
        ->and(replayOldLink($film))->toBeNull();

    replayUp(replayMigration());

    expect(Replay::query()->sole()->event_id)->toBe($published->id)
        ->and($published->fresh()->publishedReplay()?->url)->toBe('https://example.com/published');
});
