<?php

use App\Actions\Communities\ExportCommunity;
use App\Actions\Users\ExportUser;
use App\ApiRoutes;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Conversations\StartsConversations;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Files\ChangesFileAddresses;
use App\Contracts\Pages\CreatesPages;
use App\Contracts\Pages\UpdatesPages;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\UpdatesPosts;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Contracts\Users\UpdatesAvatars;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\CommunityResource;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Post;
use App\Models\ResourceCapture;
use App\Models\Space;
use App\Models\Upload;
use App\Models\User;
use App\Support\MailMemberText;
use App\Support\ReportableItems;
use App\Support\ResourceImages;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;
use Tests\StorageFiles;

/*
 * A file keeps one address, wherever it is stored (#1945, ADR 0098): the texts hold the address of the instance, whoever writes
 * them, a move of a file changes nothing that a person sees, and an address that leaves the pages has its host.
 */

beforeEach(function () {
    config()->set('app.url', 'https://knowii.example.com');
    Storage::fake('public');
    Storage::fake('archive');
    config()->set('filesystems.disks.archive', ['driver' => 'local', 'root' => Storage::disk('archive')->path('')]);
    Storage::fake('local');
    Storage::fake('replays');
    $this->c = communityWithMembers();
    $space = fn (KnowiiSpaceType $type): Space => StorageFiles::space($this->c['community'], $type);
    $this->spaces = [
        'posts' => $space(KnowiiSpaceType::Discussion), 'chat' => $space(KnowiiSpaceType::Chat), 'pages' => $space(KnowiiSpaceType::Pages),
        'course' => $space(KnowiiSpaceType::Course), 'events' => $space(KnowiiSpaceType::Events), 'resources' => $space(KnowiiSpaceType::Resources),
    ];
    $this->spaces['locked'] = tap($space(KnowiiSpaceType::Pages))->update(['visibility' => KnowiiSpaceVisibility::Groups]);
});

/**
 * One text of each kind that can show an image, written as the application writes it
 *
 * @return array{post: Post, event: EventModel, lock: Space, article: CommunityResource, images: list<Upload>}
 */
function addressTexts(Closure $textOf): array
{
    ['community' => $community, 'owner' => $owner, 'member' => $member, 'admin' => $admin] = test()->c;
    $spaces = test()->spaces;
    $images = [StorageFiles::image($member, $community), StorageFiles::image($member, $community)];
    $cover = StorageFiles::image($admin, $community);
    $body = $textOf($images);

    $post = app(CreatesPosts::class)->create($member, $spaces['posts'], ['title' => 'Our trip', 'body' => 'First words']);
    $post = app(UpdatesPosts::class)->update($member, $post, ['body' => $body]);
    app(CreatesPosts::class)->create($member, $spaces['posts'], ['title' => 'Another trip', 'body' => $body]);
    $comment = app(CreatesComments::class)->create($admin, $post, ['body' => $body]);
    app(UpdatesComments::class)->update($admin, $comment, ['body' => 'Changed. '.$body]);
    $message = app(CreatesChatMessages::class)->create($member, $spaces['chat'], ['body' => $body]);
    app(UpdatesChatMessages::class)->update($member, $message, ['body' => 'Changed. '.$body]);
    app(StartsConversations::class)->start($member, $community, ['participant_cuids' => [$admin->cuid], 'body' => $body]);
    $page = app(CreatesPages::class)->create($owner, $spaces['pages'], ['title' => 'The map', 'body' => $body]);
    app(UpdatesPages::class)->update($owner, $page, ['body' => 'Changed. '.$body]);
    // A question holds no upload, and it can show an image of an article
    $article = (string) preg_replace('~uploads/[^)`]+~', 'community-resources/abc/images/1.webp', $body);
    $lesson = app(CreatesPages::class)->create($owner, $spaces['course'], ['title' => 'Lesson', 'body' => $body, 'kind' => KnowiiPageKind::Page->value]);
    app(SavesQuizzes::class)->save($owner, $lesson, ['pass_mark' => 80, 'questions' => [
        ['kind' => 'single', 'prompt' => 'Which one? '.$article, 'explanation' => $article, 'choices' => [['label' => 'A', 'correct' => false], ['label' => 'B', 'correct' => true]]],
    ]]);
    $event = app(CreatesEvents::class)->create($admin, $spaces['events'], [
        'title' => 'Office hour', 'body' => $body, 'cover_upload_cuid' => $cover->cuid, 'location_visibility' => 'members',
        'starts_at' => now('Europe/Brussels')->addDays(3)->toIso8601String(), 'ends_at' => now('Europe/Brussels')->addDays(3)->addHour()->toIso8601String(), 'time_zone' => 'Europe/Brussels',
    ]);
    app(SetsEventStates::class)->setState($admin, $event, ['state' => 'published']);
    app(DuplicatesEvents::class)->duplicate($owner, $event);
    $past = StorageFiles::event($community, $spaces['events']);
    app(UpdatesEvents::class)->update($owner, $past, ['body' => $body, 'notes' => $body]);
    $lock = $spaces['locked'];
    app(UpdatesSpaceLockScreens::class)->update($owner, $lock, ['show_locked' => true, 'title' => 'The course', 'body' => $body, 'image_upload_cuid' => $images[1]->cuid, 'image_alt' => 'The harbour', 'ways_in' => []]);
    $article = StorageFiles::article($spaces['resources'], 2);
    ResourceImages::store($article->resource, StorageFiles::png(), StorageFiles::png());
    app(ReportsContent::class)->report($admin, $community, ['item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'spam']);
    app(ReportsContent::class)->report($member, $community, ['item_kind' => 'event', 'item_cuid' => $event->cuid, 'reason' => 'spam']);

    return ['post' => $post->fresh(), 'event' => $event->fresh(), 'lock' => $lock, 'article' => $article->fresh(), 'images' => $images];
}

/**
 * The gallery, the link and the code of a text that names two images, with the start of the address
 */
function addressGallery(string $start): Closure
{
    return static fn (array $images): string => "Our trip\n\n![The market]({$start}{$images[0]->path})\n![The harbour]({$start}{$images[1]->path})\n\n[The file]({$start}{$images[0]->path}) and `{$start}{$images[1]->path}`";
}

/**
 * The columns of the whole database that hold this text
 *
 * @return list<string>
 */
function addressColumnsWith(string $text): array
{
    $columns = DB::select("select c.table_name, c.column_name from information_schema.columns c join information_schema.tables t using (table_schema, table_name)
        where c.table_schema = current_schema() and t.table_type = 'BASE TABLE' and c.data_type in ('text', 'character varying', 'json', 'jsonb', 'tsvector')");
    expect(count($columns))->toBeGreaterThan(300);

    return array_values(array_filter(
        array_map(static fn (object $column): string => $column->table_name.'.'.$column->column_name, $columns),
        static function (string $name) use ($text): bool {
            [$table, $column] = explode('.', $name);

            return DB::selectOne("select exists (select 1 from \"{$table}\" where \"{$column}\"::text like ?) as found", ['%'.$text.'%'])->found;
        },
    ));
}

test('no text is stored with an address of before, whoever writes it', function (string $start) {
    addressTexts(addressGallery($start));
    ResourceCapture::query()->sole()->update(['markdown' => '![x]('.$start.'community-resources/abc/images/1.webp)']);

    expect(addressColumnsWith('/storage/'))->toBe([])
        ->and(addressColumnsWith('/files/'))->toEqualCanonicalizing([
            'posts.body', 'posts.body_html', 'comments.body', 'comments.body_html', 'chat_messages.body', 'chat_messages.body_html', 'pages.body', 'pages.body_html',
            'events.body', 'events.body_html', 'events.notes', 'events.notes_html', 'space_lock_screens.body', 'space_lock_screens.body_html',
            'quiz_questions.prompt', 'quiz_questions.prompt_html', 'quiz_questions.explanation', 'quiz_questions.explanation_html', 'resource_captures.markdown', 'moderation_cases.content_copy',
        ]);
})->with(['a path' => ['/storage/'], 'with the host' => ['https://knowii.example.com/storage/']]);

test('each table with the HTML of a text is in the change of the addresses', function () {
    $tables = DB::table('information_schema.columns')->whereRaw('table_schema = current_schema()')->where('column_name', 'like', '%\_html')->distinct()->pluck('table_name')->all();

    expect(array_keys(app(ChangesFileAddresses::class)->change(dryRun: true)))->toEqualCanonicalizing([...$tables, 'resource_captures', 'moderation_cases']);
});

test('the preview of a text shows its images at the address of the instance', function () {
    $image = StorageFiles::image($this->c['member'], $this->c['community']);

    $html = $this->actingAs($this->c['member'])->postJson('api/v1/markdown/preview', ['markdown' => "![A photo](/storage/{$image->path})"])->assertOk()->json('data.html');

    expect($html)->toContain('src="'.$image->url().'"')->toContain('srcset="'.$image->sizeUrl(640).' 640w')->not->toContain('/storage/');
});

test('no code of the application asks a disk for an address, or writes the one of before', function () {
    $found = [];
    foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes'), resource_path('views')]) as $file) {
        $code = $file->getContents();
        if (preg_match('~Storage::(?:disk\([^)]*\)->)?(?:url|temporaryUrl)\(|\$(?:disk|storage|filesystem)\??->(?:url|temporaryUrl)\(|open\([^)]*\)\??->(?:url|temporaryUrl)\(|[\'"]/?storage/|asset\(.storage~', $code) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    // A course file is private: its address holds for five minutes, and no text has it
    expect($found)->toBe(['Support/CourseMaterials.php']);
});

/*
 * A move: the file and the disk of its row change, and nothing else
 */

function addressMoveAll(): void
{
    foreach (Storage::disk('public')->allFiles() as $path) {
        Storage::disk('archive')->put($path, (string) Storage::disk('public')->get($path));
        Storage::disk('public')->delete($path);
    }
    DB::table('uploads')->update(['disk' => 'archive']);
    DB::table('users')->whereNotNull('avatar_path')->update(['avatar_disk' => 'archive']);
    DB::table('resources')->whereNotNull('cover_image_path')->update(['cover_image_disk' => 'archive', 'favicon_disk' => 'archive']);
    DB::table('community_resources')->whereNotNull('captured_images_disk')->update(['captured_images_disk' => 'archive']);
}

/**
 * What a person reads: the pages and the API, as the owner of the community
 *
 * @param  array{post: Post, event: EventModel, lock: Space, article: CommunityResource, images: list<Upload>}  $texts
 * @return array<string, string>
 */
function addressReads(array $texts): array
{
    $community = test()->c['community'];
    $api = static fn (string $route, Space $space, array $more = []): string => ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_SPACE => $space->cuid, ...$more]);
    $spaces = test()->spaces;
    test()->actingAs(User::query()->findOrFail(test()->c['owner']->id));
    $json = static fn (string $path): string => json_encode(test()->getJson($path)->assertOk()->json('data'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $page = static fn (string $name, array $with): string => json_encode(test()->get(route($name, ['communitySlug' => $community->slug, ...$with]))->assertOk()->inertiaPage()['props'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return [
        'the list of posts' => $json($api(ApiRoutes::COMMUNITY_SPACE_POSTS, $spaces['posts'])),
        'a post' => $page('posts.show', ['spaceSlug' => $spaces['posts']->slug, 'postSlug' => $texts['post']->slug]),
        'an event with its cover' => $json($api(ApiRoutes::COMMUNITY_SPACE_EVENT, $spaces['events'], [ApiRoutes::PARAM_EVENT => $texts['event']->cuid])),
        'a lock screen' => $json(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $texts['lock']->cuid])),
        'the cover and the icon of a resource' => $json($api(ApiRoutes::COMMUNITY_SPACE_RESOURCES, $spaces['resources'])),
        'an article' => $page('resources.show', ['spaceSlug' => $spaces['resources']->slug, 'resourceSlug' => $texts['article']->slug]),
        'an avatar' => $json('api/v1/communities/'.$community->cuid.'/members'),
    ];
}

/**
 * @return list<string> The addresses of files in a text
 */
function addressesIn(string $text): array
{
    preg_match_all('~/files/[A-Za-z0-9/-]+\.[a-z]+~', $text, $matches);

    return array_values(array_unique($matches[0]));
}

test('a file that moves to another disk keeps its address and its bytes, everywhere', function () {
    app(UpdatesAvatars::class)->update($this->c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    $texts = addressTexts(addressGallery('/files/'));
    $bytes = static function (string $address): string {
        // The web server sends the files of the public disk: the file itself stands for its answer
        $path = substr($address, strlen('/files/'));

        return Storage::disk('public')->exists($path) ? (string) Storage::disk('public')->get($path) : test()->get($address)->assertOk()->streamedContent();
    };
    $words = static fn (): array => MailMemberText::ofHtml($texts['post']->fresh()->body_html, 500)->paragraphs;
    $calendar = fn (): string => (string) $this->get(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->spaces['events']->cuid, ApiRoutes::PARAM_EVENT => $texts['event']->cuid]))->assertOk()->getContent();
    $exports = fn (): array => [addressFilesOf(app(ExportCommunity::class)->export($this->c['community']->fresh())), addressFilesOf(app(ExportUser::class)->export($this->c['member']->fresh()))];
    $this->freezeSecond();

    $reads = addressReads($texts);
    $before = [$words(), $calendar(), $exports()];
    $files = [];
    foreach ($reads as $place => $read) {
        expect(addressesIn($read))->not->toBe([], $place);
        foreach (addressesIn($read) as $address) {
            $files[$address] = md5($bytes($address));
        }
    }
    // The original and both smaller versions of the images of the gallery, the cover of the event, the avatar, the cover, the icon and two images of the article
    expect(count($files))->toBeGreaterThanOrEqual(3 * 2 + 1 + 1 + 2 + 2);

    addressMoveAll();

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and(addressReads($texts))->toBe($reads)
        ->and([$words(), $calendar(), $exports()])->toBe($before)
        ->and(array_map(static fn (string $address): string => md5($bytes($address)), array_combine(array_keys($files), array_keys($files))))->toBe($files);
});

/**
 * @return array<string, string> The files of an export
 */
function addressFilesOf(string $path): array
{
    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }
    $zip->close();

    return $files;
}

/*
 * The places where a text leaves the pages of the instance
 */

test('an address in an export has its host, and the export says which file it is', function (Closure $export) {
    $texts = addressTexts(addressGallery('/files/'));

    $files = addressFilesOf($export($this->c));

    $posts = $files['posts.json'];
    $address = 'https://knowii.example.com/files/'.$texts['images'][0]->path;
    expect($posts)->toContain("![The market]({$address})")->toContain('`https://knowii.example.com/files/'.$texts['images'][1]->path.'`')
        ->and($files['README.txt'])->toContain('An image in a text has its address on https://knowii.example.com.')
        ->and(array_values(array_filter(array_keys($files), static fn (string $name): bool => str_starts_with($name, 'files/uploads/'.$texts['images'][0]->cuid))))->toHaveCount(1);
    foreach ($files as $name => $content) {
        if (str_ends_with($name, '.json')) {
            // No path without its host, and the names of the files of the export stay
            expect(preg_match('~(?<!example\.com)/files/(?:uploads|community-resources)/~', $content))->toBe(0, $name)
                ->and($content)->not->toContain('knowii.example.comfiles');
        }
    }
})->with([
    'a community' => [fn (array $c): string => app(ExportCommunity::class)->export($c['community']->fresh())],
    'an account' => [fn (array $c): string => app(ExportUser::class)->export($c['member']->fresh())],
]);

test('an email and a calendar file hold the words of a text, and no address of an image', function () {
    $texts = addressTexts(static fn (array $images): string => "Our trip\n\n![The market]({$images[0]->url()})\n![The harbour]({$images[1]->url()})\n\n[The file]({$images[0]->url()}) is here");
    $calendar = (string) $this->actingAs($this->c['member'])->get(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->spaces['events']->cuid, ApiRoutes::PARAM_EVENT => $texts['event']->cuid]))->assertOk()->getContent();
    $email = implode("\n", MailMemberText::ofHtml($texts['post']->body_html, 500)->paragraphs);

    expect($email)->toContain('Our trip')->toContain('The file is here')->not->toContain('/files/')
        ->and($calendar)->toContain('Our trip')->not->toContain('/files/');
});

/*
 * The change of the stored texts
 */

/**
 * The texts as a version of before stored them
 */
function addressTextsOfBefore(): void
{
    addressTexts(addressGallery('https://knowii.example.com/files/'));
    app(ChangesFileAddresses::class)->change(back: true);
}

/**
 * @return array<string, string> Each table of the texts, all its columns
 */
function addressRows(): array
{
    $rows = [];
    foreach (array_keys(app(ChangesFileAddresses::class)->change(dryRun: true)) as $table) {
        $rows[$table] = json_encode(DB::table($table)->orderBy('id')->get(), JSON_THROW_ON_ERROR);
    }

    return $rows;
}

test('the command gives the stored texts the addresses of now, and the way back gives the same bytes', function () {
    addressTextsOfBefore();
    $this->travel(5)->minutes();
    $before = addressRows();
    expect(addressColumnsWith('/files/'))->toBe([])->and(count(addressColumnsWith('/storage/')))->toBe(20);
    Event::fake();

    $this->artisan('files:addresses', ['--dry-run' => true])->expectsTable(['Texts', 'Changed', 'To do'], [
        ['posts', 0, 2], ['comments', 0, 1], ['chat_messages', 0, 2], ['pages', 0, 2], ['events', 0, 3], ['space_lock_screens', 0, 1], ['quiz_questions', 0, 1], ['resource_captures', 0, 1], ['moderation_cases', 0, 2],
    ])->assertSuccessful();
    expect(addressRows())->toBe($before);

    $this->artisan('files:addresses')->expectsTable(['Texts', 'Changed', 'Left'], [
        ['posts', 2, 0], ['comments', 1, 0], ['chat_messages', 2, 0], ['pages', 2, 0], ['events', 3, 0], ['space_lock_screens', 1, 0], ['quiz_questions', 1, 0], ['resource_captures', 1, 0], ['moderation_cases', 2, 0],
    ])->assertSuccessful();
    // Only the addresses: every date and every other column is as before
    expect(array_map(static fn (string $rows): string => str_replace('\/storage\/', '\/files\/', $rows), $before))->toBe(addressRows())
        ->and(addressColumnsWith('/storage/'))->toBe([]);

    // Again finds nothing
    expect(array_sum(array_column(app(ChangesFileAddresses::class)->change(), 'changed')))->toBe(0);
    Event::assertNothingDispatched();

    $this->artisan('files:addresses', ['--back' => true])->assertSuccessful();
    expect(addressRows())->toBe($before);
});

test('a run that stops goes on at the next one', function () {
    $post = Post::factory()->inSpace($this->spaces['posts'])->create(['author_id' => $this->c['member']->id]);
    // Three parts of rows, and one row far away
    $ids = [$post->id, $post->id + 1000, $post->id + 2500, $post->id + 2501];
    foreach (array_slice($ids, 1) as $id) {
        Post::factory()->inSpace($this->spaces['posts'])->create(['id' => $id, 'author_id' => $this->c['member']->id]);
    }
    DB::table('posts')->update(['body' => '![x](/storage/uploads/c/2026/12/a.webp)', 'body_html' => '<img src="/storage/uploads/c/2026/12/a.webp" />']);
    $updates = 0;
    $stops = true;
    DB::beforeExecuting(static function (string $query) use (&$updates, &$stops): void {
        if (str_starts_with($query, 'UPDATE posts') && ++$updates === 2 && $stops) {
            $stops = false;
            throw new RuntimeException('The database stopped');
        }
    });
    $done = static fn (): array => DB::table('posts')->where('body', 'like', '%/files/%')->where('body_html', 'like', '%/files/%')->orderBy('id')->pluck('id')->all();

    expect(fn () => app(ChangesFileAddresses::class)->change())->toThrow(RuntimeException::class, 'The database stopped')
        ->and($done())->toBe([$ids[0]]);

    expect(app(ChangesFileAddresses::class)->change()['posts'])->toBe(['changed' => 3, 'left' => 0])
        ->and($done())->toBe($ids);
});

test('the command fails when a text of before came during its run', function () {
    $post = Post::factory()->inSpace($this->spaces['posts'])->create(['author_id' => $this->c['member']->id]);
    DB::beforeExecuting(static function (string $query) use ($post): void {
        if (str_starts_with($query, 'select count(*) as "aggregate" from "posts"')) {
            DB::statement("UPDATE posts SET body = '![x](/storage/uploads/c/2026/12/a.webp)' WHERE id = {$post->id}");
        }
    });

    $this->artisan('files:addresses')->expectsOutputToContain('1 rows came during the run')->assertFailed();
});

test('the way back stops when a row names another disk', function (string $table, array $values) {
    app(UpdatesAvatars::class)->update($this->c['member'], ['file' => UploadedFile::fake()->image('me.png', 300, 300)]);
    addressTexts(addressGallery('/files/'));
    $before = addressRows();
    DB::table($table)->whereNotNull(array_key_first($values))->update($values);

    $this->artisan('files:addresses', ['--back' => true])->expectsOutputToContain('Nothing is changed')->assertFailed();

    expect(addressRows())->toBe($before);
})->with([
    'an upload' => ['uploads', ['disk' => 'archive']],
    'an avatar' => ['users', ['avatar_disk' => 'archive']],
    'a cover' => ['resources', ['cover_image_disk' => 'archive']],
    'an icon' => ['resources', ['favicon_disk' => 'archive']],
    'an article' => ['community_resources', ['captured_images_disk' => 'archive']],
]);

test('the migration changes the stored texts, and its way back gives the ones of before', function () {
    addressTextsOfBefore();
    $before = addressRows();
    $migration = require database_path('migrations/2027_01_07_100000_give_the_texts_the_addresses_of_the_instance.php');

    $migration->up();
    expect(addressColumnsWith('/storage/'))->toBe([])->and($migration->withinTransaction)->toBeFalse();

    $migration->down();
    expect(addressRows())->toBe($before);
});

test('a reported event is not changed by the change of its addresses', function () {
    addressTextsOfBefore();
    $changed = static function (): bool {
        $case = ModerationCase::query()->where('item_kind', 'event')->sole();

        return ReportableItems::find($case->community, KnowiiReportItemKind::Event, $case->item_cuid)->changedSince($case->content_title, $case->content_copy, $case->content_copied_at);
    };
    expect($changed())->toBeFalse();

    app(ChangesFileAddresses::class)->change();

    expect($changed())->toBeFalse();
});

test('a reported resource or profile is not changed by the change of an address in its copy', function () {
    $address = 'https://knowii.example.com/storage/uploads/c/2026/12/a.webp';
    $resource = CommunityResource::factory()->create(['space_id' => $this->spaces['resources']->id, 'curator_id' => null, 'description' => "See {$address}"]);
    $this->c['member']->profile->forceFill(['bio' => "My picture: {$address}", 'field_visibility' => ['bio' => true]])->save();
    app(ReportsContent::class)->report($this->c['admin'], $this->c['community'], ['item_kind' => 'resource', 'item_cuid' => $resource->cuid, 'reason' => 'spam']);
    app(ReportsContent::class)->report($this->c['admin'], $this->c['community'], ['item_kind' => 'profile', 'item_cuid' => $this->c['member']->cuid, 'reason' => 'spam']);
    $changed = static fn (): array => ModerationCase::query()->with('community')->orderBy('id')->get()->map(
        static fn (ModerationCase $case): ?bool => ReportableItems::find($case->community, $case->item_kind, $case->item_cuid)?->changedSince($case->content_title, $case->content_copy, $case->content_copied_at),
    )->all();
    expect($changed())->toBe([false, false]);

    app(ChangesFileAddresses::class)->change();
    expect($changed())->toBe([false, false]);

    app(ChangesFileAddresses::class)->change(back: true);
    expect($changed())->toBe([false, false]);

    // Other words are a change
    $resource->update(['description' => 'Other words']);
    expect($changed())->toBe([true, false]);
});

test('the change leaves out a column that the database does not have yet', function () {
    // As the migration on a new database, before the migration of a later column
    addressTextsOfBefore();
    Schema::table('pages', static fn (Blueprint $table) => $table->dropColumn(['body_html']));
    DB::statement('drop table space_lock_screens cascade');

    $counts = app(ChangesFileAddresses::class)->change();

    expect($counts['pages'])->toBe(['changed' => 2, 'left' => 0])->and($counts)->not->toHaveKey('space_lock_screens');
});

test('an image that a text shows is in use, with the address of before and the one of now', function (string $start) {
    ['images' => $images] = addressTexts(addressGallery($start));
    // In each kind of text on its own, so that no kind hides the one that is missing
    $rows = array_map(static fn (object $row): array => array_diff_key((array) $row, array_flip(['id', 'upload_id', 'created_at', 'updated_at'])), DB::table('upload_usages')->where('upload_id', $images[0]->id)->get()->all());
    expect(array_count_values(array_merge(...array_map(static fn (array $row): array => array_keys(array_filter($row)), $rows))))
        ->toEqual(['post_id' => 2, 'comment_id' => 1, 'chat_message_id' => 2, 'page_id' => 2, 'event_id' => 3, 'space_lock_screen_id' => 1]);
    $unused = StorageFiles::image($this->c['member'], $this->c['community']);
    $this->travel(400)->days();

    $this->artisan('uploads:prune')->assertSuccessful();

    expect(Upload::query()->whereKey($unused->id)->exists())->toBeFalse()
        ->and(Upload::query()->whereKey(array_column($images, 'id'))->count())->toBe(2);
    foreach ($images as $image) {
        Storage::disk('public')->assertExists([$image->path, $image->sizePath(640), $image->sizePath(1280)]);
    }
})->with(['/storage/', 'https://knowii.example.com/storage/', '/files/', 'https://knowii.example.com/files/']);
