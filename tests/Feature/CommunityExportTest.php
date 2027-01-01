<?php

use App\Actions\Communities\ExportCommunity;
use App\Contracts\Communities\ExportsCommunities;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiInvitationImportOutcome;
use App\Enums\KnowiiInvitationImportRefusal;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiQuizQuestionKind;
use App\Enums\KnowiiSpaceType;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\InviteLinkUse;
use App\Models\LessonProgress;
use App\Models\MemberTag;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramLink;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Quiz;
use App\Models\QuizResult;
use App\Models\Reaction;
use App\Models\Replay;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\ExportFolder;
use App\Support\ExportRoom;
use App\Support\Films\MediaDisk;
use App\Support\InvitationGrants;
use App\Support\MemberTagAssignments;
use App\Support\OpenFiles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\StorageFiles;

/*
 * The export of a community (#1353): the return of the data that the DPA promises.
 */

/**
 * A community with an owner, a member, a post, a comment, a chat message, a reaction, an upload with its file and a
 * direct message, and another community that must stay out of the export.
 *
 * @return array{community: Community, owner: User, member: User, former: User, upload: Upload, post: Post}
 */
function communityExportFixture(): array
{
    Storage::fake('local');
    Storage::fake('public');

    $owner = User::factory()->create(['email' => 'owner@example.com']);
    $member = User::factory()->create(['email' => 'member@example.com']);
    $former = User::factory()->create(['email' => 'former@example.com']);
    $community = Community::factory()->create(['owner_id' => $owner->id, 'name' => 'Export Club']);
    $community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Admin]);
    $community->communityInvitations()->create(['email' => 'invited@example.com', 'role' => 'member']);

    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $space = Space::factory()->inGroup($group)->create();
    $chat = Space::factory()->inGroup($group)->create(['type' => 'chat']);

    $post = Post::factory()->inSpace($space)->create(['author_id' => $member->id, 'body' => 'First post of the club']);
    // A person who left the community, and a deleted account
    Post::factory()->inSpace($space)->create(['author_id' => $former->id, 'body' => 'Written before leaving']);
    Post::factory()->inSpace($space)->create(['author_id' => null, 'body' => 'Written by a deleted account']);
    Comment::factory()->onPost($post)->create(['author_id' => $owner->id, 'body' => 'Welcome to the club']);
    ChatMessage::factory()->inSpace($chat)->create(['author_id' => $member->id, 'body' => 'Hello in the chat']);
    (new Reaction(['community_id' => $community->id, 'user_id' => $owner->id, 'emoji' => '👍']))->forceFill(['post_id' => $post->id])->save();

    Storage::disk('public')->put('uploads/diagram.png', 'PNG-BYTES');
    $upload = Upload::create([
        'community_id' => $community->id, 'user_id' => $member->id, 'disk' => 'public', 'path' => 'uploads/diagram.png',
        'mime_type' => 'image/png', 'width' => 10, 'height' => 10, 'size_bytes' => 9, 'alt' => 'A diagram',
    ]);

    $conversation = Conversation::create(['community_id' => $community->id, 'created_by' => $member->id]);
    $conversation->participants()->attach([$owner->id, $member->id]);
    $direct = ChatMessage::factory()->state(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id, 'author_id' => $member->id, 'body' => 'Private words between two people'])->create();
    (new Reaction(['community_id' => $community->id, 'user_id' => $owner->id, 'emoji' => '❤️']))->forceFill(['chat_message_id' => $direct->id])->save();

    // Another community: nothing of it may leak
    $other = Community::factory()->create();
    $otherSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other->id]))->create();
    Post::factory()->inSpace($otherSpace)->create(['body' => 'Secret of the other community']);

    return ['community' => $community, 'owner' => $owner, 'member' => $member, 'former' => $former, 'upload' => $upload, 'post' => $post];
}

/**
 * Runs the command and reads the zip file that it prints.
 *
 * @param  array<string, bool>  $options
 * @return array<string, string> the content of each file of the zip, by name
 */
function runCommunityExport(Community $community, bool $withDirectMessages = false, array $options = []): array
{
    $status = Artisan::call('communities:export', ['slug' => $community->slug, ...$options] + ($withDirectMessages ? ['--with-direct-messages' => true] : []));
    expect($status)->toBe(0);

    $path = trim(Artisan::output());
    expect($path)->toEndWith('.zip')->and(file_exists($path))->toBeTrue();

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);
        $files[$name] = (string) $zip->getFromIndex($index);
    }
    $zip->close();

    return $files;
}

test('the export holds the members with their email addresses, the content and the files', function () {
    $f = communityExportFixture();

    $files = runCommunityExport($f['community']);
    $community = json_decode($files['community.json'], true);
    $posts = json_decode($files['posts.json'], true);

    expect(array_keys($files))->toContain('README.txt', 'community.json', 'posts.json', 'comments.json', 'pages.json', 'chat-messages.json', 'reactions.json', 'resources.json', 'quizzes.json', 'course-materials.json', 'uploads.json')
        ->and($community['format_version'])->toBe(1)
        ->and($community['community']['cuid'])->toBe($f['community']->cuid)
        ->and($community['community']['owner'])->toBe($f['owner']->cuid)
        ->and($community['community']['dpa_accepted_at'])->toBeNull()
        ->and(array_column($community['members'], 'email'))->toBe(['owner@example.com', 'member@example.com'])
        ->and($community['members'][0]['role'])->toBe('owner')
        ->and($community['members'][1]['role'])->toBe('admin')
        ->and($community['members'][1]['user'])->toBe($f['member']->cuid)
        ->and($community['invitations'][0]['email'])->toBe('invited@example.com')
        ->and($community['space_groups'])->toHaveCount(1)
        ->and($community['spaces'])->toHaveCount(2)
        ->and($files['comments.json'])->toContain('Welcome to the club')
        ->and($files['chat-messages.json'])->toContain('Hello in the chat')
        ->and($files['reactions.json'])->toContain('👍');

    $bodies = array_column($posts['posts'], 'body');
    expect($bodies)->toContain('First post of the club', 'Written before leaving', 'Written by a deleted account');

    // A person who left comes with a username and a name, a deleted account is null
    $byBody = array_column($posts['posts'], null, 'body');
    expect($byBody['First post of the club']['author'])->toBe($f['member']->cuid)
        ->and($byBody['First post of the club'])->not->toHaveKey('author_details')
        ->and($byBody['Written before leaving']['author_details'])->toBe(['username' => $f['former']->username, 'name' => $f['former']->name])
        ->and($byBody['Written by a deleted account']['author'])->toBeNull();

    $uploads = json_decode($files['uploads.json'], true);
    $entry = 'files/uploads/'.$f['upload']->cuid.'-diagram.png';
    expect($uploads['uploads'][0]['file'])->toBe($entry)
        ->and($uploads['uploads'][0]['alt'])->toBe('A diagram')
        ->and($files[$entry])->toBe('PNG-BYTES');
});

test('the export is one zip file under exports/ of the local disk, named after the community', function () {
    $f = communityExportFixture();

    Artisan::call('communities:export', ['slug' => $f['community']->slug]);
    $path = trim(Artisan::output());

    expect(Storage::disk('local')->files(ExportFolder::DIRECTORY))->toHaveCount(1)
        ->and(basename($path))->toMatch('/^community-export-club-\d{8}-\d{6}\.zip$/')
        ->and($path)->toBe(Storage::disk('local')->path(ExportFolder::DIRECTORY.'/'.basename($path)));
});

test('direct messages are left out, unless the operator asks for them', function () {
    $f = communityExportFixture();

    $without = runCommunityExport($f['community']);

    expect($without)->not->toHaveKey('conversations.json')
        ->and(implode('', $without))->not->toContain('Private words between two people')
        ->and($without['reactions.json'])->not->toContain('❤️')
        ->and($without['README.txt'])->toContain('direct messages');

    $with = runCommunityExport($f['community'], true);
    $conversations = json_decode($with['conversations.json'], true);

    expect($conversations['conversations'])->toHaveCount(1)
        ->and(array_column($conversations['conversations'][0]['participants'], 'user'))->toContain($f['owner']->cuid, $f['member']->cuid)
        ->and($conversations['conversations'][0]['messages'][0]['body'])->toBe('Private words between two people')
        ->and($with['reactions.json'])->toContain('❤️')
        ->and($with['chat-messages.json'])->not->toContain('Private words between two people');
});

test('the export has no internal id, password, derived HTML or data of another community', function () {
    $f = communityExportFixture();

    $files = runCommunityExport($f['community'], true);
    $all = implode("\n", $files);

    expect($all)->not->toContain('body_html')
        ->and($all)->not->toContain($f['owner']->password)
        ->and($all)->not->toContain('"password"')
        ->and($all)->not->toContain('two_factor')
        ->and($all)->not->toContain('remember_token')
        ->and($all)->not->toContain('Secret of the other community');

    foreach ($files as $name => $content) {
        if (str_ends_with($name, '.json')) {
            expect(json_decode($content, true))->toBeArray()->and($content)->not->toMatch('/"(id|owner_id|community_id|user_id|post_id|space_id|author_id)":/');
        }
    }
});

test('the export holds the quizzes with their questions, and no progress or quiz result of a member (#1860)', function (bool $withDirectMessages) {
    $f = communityExportFixture();
    $course = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $f['community']->id]))->create(['type' => KnowiiSpaceType::Course]);
    $lesson = Page::factory()->inSpace($course)->create(['title' => 'The first lesson', 'position' => 0]);
    Page::factory()->inSpace($course)->create(['title' => 'A free lesson', 'position' => 1, 'free_preview' => true]);
    $quiz = Quiz::query()->create(['community_id' => $f['community']->id, 'page_id' => $lesson->id, 'pass_mark' => 70]);
    $question = $quiz->questions()->create(['position' => 0, 'kind' => KnowiiQuizQuestionKind::Single, 'prompt' => 'What is 2 + 2?', 'prompt_html' => '<p>What is 2 + 2?</p>']);
    $choice = $question->choices()->create(['position' => 0, 'label' => 'Four', 'is_correct' => true]);

    // Dates that nothing else of the export has: they find a progress or a result under any name
    LessonProgress::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'space_id' => $course->id, 'page_id' => $lesson->id, 'completed_at' => '2025-03-04 05:06:07']);
    $result = QuizResult::query()->create([
        'user_id' => $f['member']->id, 'quiz_id' => $quiz->id, 'community_id' => $f['community']->id, 'best_score' => 100, 'last_score' => 50,
        'last_answers' => [$question->cuid => [$choice->cuid]], 'attempts' => 3, 'passed_at' => '2025-04-05 06:07:08',
    ]);

    $files = runCommunityExport($f['community'], $withDirectMessages);

    expect($files)->not->toHaveKey('lesson-progress.json')
        ->and($files)->not->toHaveKey('quiz-results.json')
        ->and(array_column(json_decode($files['pages.json'], true)['pages'], 'free_preview', 'title'))->toBe(['The first lesson' => false, 'A free lesson' => true]);

    $quizzes = json_decode($files['quizzes.json'], true)['quizzes'];
    expect($quizzes)->toHaveCount(1)
        ->and($quizzes[0]['questions'][0]['prompt'])->toBe('What is 2 + 2?')
        ->and($quizzes[0]['questions'][0]['choices'][0]['label'])->toBe('Four');

    foreach ($files as $name => $content) {
        if (str_ends_with($name, '.json')) {
            expect($content)->not->toMatch('/"(lesson_progress|lessons_done|completed_at|quiz_results|best_score|last_score|last_answers|attempts|passed_at)":/')
                ->and($content)->not->toContain('2025-03-04')
                ->and($content)->not->toContain('2025-04-05')
                ->and($content)->not->toContain($result->cuid);
        }
    }

    expect($files['README.txt'])->toContain('The lessons that the members marked as done and their quiz results: each member finds their own in the export of their own data.')
        ->and($files['README.txt'])->not->toContain('lesson-progress.json')
        ->and($files['README.txt'])->not->toContain('quiz-results.json');
})->with(['without direct messages' => false, 'with direct messages' => true]);

test('the export is logged with the community, not with its content', function () {
    $f = communityExportFixture();
    Log::spy();

    runCommunityExport($f['community']);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'Community exported' && $context['community'] === $f['community']->cuid)->once();
});

test('the command says when no community has the slug', function () {
    Storage::fake('local');

    $this->artisan('communities:export', ['slug' => 'nobody-home'])->expectsOutputToContain('No community has this slug.')->assertFailed();
});

test('the export action is behind its contract', function () {
    expect(app(ExportsCommunities::class))->toBeInstanceOf(ExportCommunity::class);
});

test('the export holds the events with their Markdown, never their HTML or their internal id (#1513)', function () {
    $f = communityExportFixture();
    $events = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Events]);
    $event = Event::factory()->inSpace($events)->hostedBy($f['member'])->create([
        'title' => 'Weekly review office hour',
        'body' => 'Bring **your** questions',
        'body_html' => '<p>Bring <strong>your</strong> questions</p>',
        'starts_at' => '2027-03-23 16:00:00',
        'ends_at' => '2027-03-23 17:00:00',
        'place' => 'Room 2',
        'cover_upload_id' => $f['upload']->id,
    ]);

    $files = runCommunityExport($f['community']);
    $rows = json_decode($files['events.json'], true)['events'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['cuid'])->toBe($event->cuid)
        ->and($rows[0]['space'])->toBe($events->cuid)
        ->and($rows[0]['host'])->toBe($f['member']->cuid)
        ->and($rows[0]['body'])->toBe('Bring **your** questions')
        ->and($rows[0]['starts_at'])->toBe('2027-03-23T16:00:00+00:00')
        ->and($rows[0]['time_zone'])->toBe('Europe/Brussels')
        ->and($rows[0]['place'])->toBe('Room 2')
        ->and($rows[0]['state'])->toBe('published')
        ->and($rows[0]['cover_upload'])->toBe($f['upload']->cuid)
        ->and($rows[0])->not->toHaveKey('body_html')
        ->and($rows[0])->not->toHaveKey('id')
        ->and($files['README.txt'])->toContain('events.json');
});

test('the export holds the limit of places and the replay choice of an event, and no answer of a member (#1515)', function () {
    $f = communityExportFixture();
    $events = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Events]);
    $event = Event::factory()->inSpace($events)->hostedBy($f['member'])->create(['capacity' => 40, 'replay_expected' => true]);
    $answer = EventAnswer::factory()->to($event)->of($f['member'])->replay()->create();

    $files = runCommunityExport($f['community']);
    $rows = json_decode($files['events.json'], true)['events'];

    expect($rows[0]['capacity'])->toBe(40)
        ->and($rows[0]['replay_expected'])->toBeTrue()
        ->and(array_keys($files))->not->toContain('event-answers.json');
    foreach ($files as $name => $contents) {
        // Not `toContain`: a failure would print the whole file
        expect(str_contains($contents, $answer->cuid))->toBeFalse($name)
            ->and(str_contains($contents, 'event_answers'))->toBeFalse($name)
            ->and(str_contains($contents, '"answer"'))->toBeFalse($name);
    }
});

test('the export holds the replay link and the notes of an event, the notes in Markdown (#1516)', function () {
    $f = communityExportFixture();
    $events = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Events]);
    Event::factory()->inSpace($events)->hostedBy($f['member'])->past()->withReplay('https://replays.example.com/the-review')->create([
        'notes' => 'The **slides**',
        'notes_html' => '<p>The <strong>slides</strong></p>',
    ]);

    $files = runCommunityExport($f['community']);
    $row = json_decode($files['events.json'], true)['events'][0];

    expect($row['replay_url'])->toBe('https://replays.example.com/the-review')
        ->and($row['replay_state'])->toBe('ready')
        ->and($row['replay_published_at'])->not->toBeNull()
        ->and($row['notes'])->toBe('The **slides**')
        ->and($row)->not->toHaveKey('notes_html')
        ->and($files['README.txt'])->toContain('their replay (its link, its state and the date of its publication; for a stored film its source, its size in bytes, its length in milliseconds and its file; for a film that shows a person who went out, and that is not in this export, the day on which it is deleted; never who is in it or who went out) and their notes (Markdown)');
});

/**
 * The community of the fixture with two stored films (#1937), and the one of another community
 *
 * @return array{community: Community, events: list<Event>, films: list<Replay>}
 */
function communityExportFilms(): array
{
    Storage::fake('replays');
    $community = communityExportFixture()['community'];
    $events = [StorageFiles::event($community), StorageFiles::event($community)];
    $films = [StorageFiles::film($events[0], 20), StorageFiles::film($events[1], 10, ['published_at' => null, 'published_by_id' => null])];
    StorageFiles::film(StorageFiles::event(Community::factory()->create()));

    return ['community' => $community, 'events' => $events, 'films' => $films];
}

test('the export names the stored films with their size, and holds them only with its option (#1937)', function () {
    ['community' => $community, 'events' => $events, 'films' => $films] = communityExportFilms();

    $files = runCommunityExport($community);
    $rows = collect(json_decode($files['events.json'], true)['events'])->keyBy('cuid');
    expect($rows[$events[0]->cuid])->toMatchArray(['replay_url' => null, 'replay_source' => 'recording', 'replay_size_bytes' => 20 * 1024, 'replay_duration_ms' => 3_600_000, 'replay_file' => null])
        ->and(collect($files)->keys()->filter(fn (string $name): bool => str_contains($name, 'replays')))->toBeEmpty()
        ->and($files['README.txt'])->toContain('6. The stored films of the replays: events.json has the size of each one.')->not->toContain('files/replays/');

    $this->travel(1)->minutes();
    $files = runCommunityExport($community, options: ['--with-films' => true]);
    $rows = collect(json_decode($files['events.json'], true)['events'])->keyBy('cuid');
    expect(collect($files)->keys()->filter(fn (string $name): bool => str_starts_with($name, 'files/replays/'))->values()->all())
        ->toEqualCanonicalizing(["files/replays/{$events[0]->cuid}.mp4", "files/replays/{$events[1]->cuid}.mp4"]);
    foreach ($events as $index => $event) {
        expect($files[$rows[$event->cuid]['replay_file']])->toBe(Storage::disk('replays')->get((string) $films[$index]->path));
    }
    // A film is packed as it is: to compress it takes long and wins nothing
    $zip = new ZipArchive;
    expect($zip->open(collect(Storage::disk('local')->allFiles('exports'))->map(Storage::disk('local')->path(...))->sortBy(fn (string $path): int => (int) filesize($path))->last()))->toBeTrue()
        ->and($zip->statName("files/replays/{$events[0]->cuid}.mp4")['comp_method'] ?? null)->toBe(ZipArchive::CM_STORE);
    expect($files['README.txt'])->toContain('files/replays/: the stored films of the replays')->not->toContain('6. The stored films')->not->toContain('These events have a film');
});

test('a film that is not on the server any more is named in the export, and the others are there (#1937)', function () {
    ['community' => $community, 'events' => $events, 'films' => $films] = communityExportFilms();
    Storage::disk('replays')->delete((string) $films[0]->path);

    $files = runCommunityExport($community, options: ['--with-films' => true]);

    expect($files)->toHaveKey("files/replays/{$events[1]->cuid}.mp4")->not->toHaveKey("files/replays/{$events[0]->cuid}.mp4")
        ->and($files['README.txt'])->toContain('These events have a film that was deleted, or that the server could not read: '.$events[0]->cuid."\n");
});

test('a film that goes while the export runs does not stop it (#1937)', function () {
    ['community' => $community, 'events' => $events, 'films' => $films] = communityExportFilms();
    $isRead = false;
    DB::listen(function ($query) use (&$isRead, $films): void {
        // The first request after the one that read the replays: another person deletes a film
        if ($isRead) {
            Storage::disk('replays')->delete((string) $films[0]->path);
        }
        $isRead = $isRead || str_contains($query->sql, '"replays"."event_id"');
    });

    $files = runCommunityExport($community, options: ['--with-films' => true]);

    expect($files)->toHaveKey("files/replays/{$events[1]->cuid}.mp4")->not->toHaveKey("files/replays/{$events[0]->cuid}.mp4")
        ->and($files['README.txt'])->toContain('These events have a film that was deleted, or that the server could not read: '.$events[0]->cuid."\n");
});

test('an export takes the room for more films than a process of Linux may open at its start (#1937)', function () {
    ['community' => $community, 'events' => $events] = communityExportFilms();
    foreach (range(1, 58) as $_) {
        StorageFiles::film(StorageFiles::event($community), 1);
    }
    ['soft openfiles' => $soft, 'hard openfiles' => $hard] = posix_getrlimit();
    $hard = is_numeric($hard) ? (int) $hard : POSIX_RLIMIT_INFINITY;
    posix_setrlimit(POSIX_RLIMIT_NOFILE, count((array) scandir('/proc/self/fd')) + 20, $hard);

    try {
        $files = runCommunityExport($community, options: ['--with-films' => true]);
    } finally {
        posix_setrlimit(POSIX_RLIMIT_NOFILE, is_numeric($soft) ? (int) $soft : POSIX_RLIMIT_INFINITY, $hard);
    }

    expect(array_filter(array_keys($files), fn (string $name): bool => str_starts_with($name, 'files/replays/')))->toHaveCount(60)
        ->and($files)->toHaveKey("files/replays/{$events[0]->cuid}.mp4")
        ->and($files['README.txt'])->not->toContain('These events have a film');
});

test('an export stops at a film that is there and cannot be opened, and names its event (#1937)', function () {
    ['community' => $community] = communityExportFilms();
    foreach (range(1, 58) as $_) {
        StorageFiles::film(StorageFiles::event($community), 1);
    }
    // The room is not taken: the limit is reached in the middle of the films
    $this->partialMock(OpenFiles::class, fn ($files) => $files->shouldReceive('limits')->andReturn([PHP_INT_MAX, PHP_INT_MAX]));
    ['soft openfiles' => $soft, 'hard openfiles' => $hard] = posix_getrlimit();
    $hard = is_numeric($hard) ? (int) $hard : POSIX_RLIMIT_INFINITY;
    posix_setrlimit(POSIX_RLIMIT_NOFILE, count((array) scandir('/proc/self/fd')) + 40, $hard);

    try {
        expect(fn () => runCommunityExport($community, options: ['--with-films' => true]))
            ->toThrow(RuntimeException::class, 'Cannot read the film of the event ');
    } finally {
        posix_setrlimit(POSIX_RLIMIT_NOFILE, is_numeric($soft) ? (int) $soft : POSIX_RLIMIT_INFINITY, $hard);
    }
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
});

test('an export that the server may not open so many films for says what to do, and writes nothing (#1937)', function () {
    ['community' => $community] = communityExportFilms();
    $this->partialMock(OpenFiles::class, fn ($files) => $files->shouldReceive('limits')->andReturn([100, 257]));

    $this->artisan('communities:export', ['slug' => $community->slug, '--with-films' => true])
        ->expectsOutput('This work opens 258 files at the same time, and this server allows 257. Raise this limit first, for example with "ulimit -n 258" as root in the same terminal.')
        ->assertFailed();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
    $this->artisan('communities:export', ['slug' => $community->slug])->assertSuccessful();
});

test('an export needs two times the space of the images and of the course files, and the space of the films only with them (#1937)', function (bool $withFilms) {
    ['community' => $community] = communityExportFilms();
    $material = StorageFiles::material($community->owner, StorageFiles::space($community, KnowiiSpaceType::Course));
    // No export has a film with a last day (#1941), so it needs no space for it
    StorageFiles::film(StorageFiles::event($community), 50, ['published_at' => null, 'published_by_id' => null, 'taken_out_at' => now(), 'goes_at' => now()->addWeek()]);
    // The image of the fixture has 9 bytes, and the two other films have 30 KB
    $needs = 2 * (9 + (int) $material->size_bytes) + ($withFilms ? 30 * 1024 : 0);
    $stays = $withFilms ? MediaDisk::MIN_FREE_BYTES : ExportRoom::STAYS_FREE_BYTES;
    $free = $stays + $needs - 1;
    $this->partialMock(ExportRoom::class, function ($room) use (&$free): void {
        $room->shouldReceive('freeBytes')->andReturnUsing(function () use (&$free): int {
            return $free;
        });
    });

    $this->artisan('communities:export', ['slug' => $community->slug, '--with-films' => $withFilms])
        ->expectsOutput(sprintf(ExportRoom::NO_ROOM, ByteSizes::inWords($needs), $withFilms ? '15 GB' : '1 GB'))->assertFailed();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
    $free++;
    $this->artisan('communities:export', ['slug' => $community->slug, '--with-films' => $withFilms])->assertSuccessful();
})->with(['with films' => true, 'without films' => false]);

test('the export holds the comments on events with the cuid of their event (#1516)', function () {
    $f = communityExportFixture();
    $events = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Events]);
    $event = Event::factory()->inSpace($events)->hostedBy($f['member'])->create();
    $comment = Comment::factory()->onEvent($event)->create(['author_id' => $f['member']->id, 'body' => 'Thank you for the **session**']);

    $files = runCommunityExport($f['community']);
    $row = collect(json_decode($files['comments.json'], true)['comments'])->firstWhere('cuid', $comment->cuid);

    expect($row)->toMatchArray(['post' => null, 'resource' => null, 'event' => $event->cuid, 'body' => 'Thank you for the **session**'])
        ->and($files['README.txt'])->toContain('the comments on posts, on resources, on events and on lessons and pages');
});

test('the export holds the comments on lessons with the cuid of their lesson, and the two switches of the comments (#1440)', function () {
    $f = communityExportFixture();
    $course = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Course]);
    $lesson = Page::factory()->inSpace($course)->create(['comments_closed' => true]);
    $comment = Comment::factory()->onPage($lesson)->create(['author_id' => $f['member']->id, 'body' => 'A **question**']);

    $files = runCommunityExport($f['community']);
    $of = fn (string $name, string $cuid, ?string $file = null) => collect(json_decode($files[($file ?? $name).'.json'], true)[$name])->firstWhere('cuid', $cuid);

    expect($of('comments', $comment->cuid))->toMatchArray(['post' => null, 'resource' => null, 'event' => null, 'page' => $lesson->cuid, 'body' => 'A **question**'])
        ->and($of('spaces', $course->cuid, 'community')['comments_enabled'])->toBeTrue()
        ->and($of('pages', $lesson->cuid)['comments_closed'])->toBeTrue();
});

test('the export holds the member tags of both visibilities with the cuids of their members, and none of another community (#1389)', function () {
    $f = communityExportFixture();
    $founder = MemberTag::factory()->forMembers()->create(['community_id' => $f['community']->id, 'name' => 'Founder', 'color' => 'purple']);
    $onboarded = MemberTag::factory()->forManagers()->create(['community_id' => $f['community']->id, 'name' => 'Onboarded']);
    MemberTagAssignments::add($founder, $f['owner']);
    MemberTagAssignments::add($founder, $f['member']);
    MemberTagAssignments::add($onboarded, $f['member']);
    MemberTag::factory()->forMembers()->create(['name' => 'Qxelsewhere']);

    $files = runCommunityExport($f['community']);
    $community = json_decode($files['community.json'], true);
    $tags = collect($community['member_tags'])->keyBy('name');

    expect(array_search('member_tags', array_keys($community), true))->toBe(array_search('access_groups', array_keys($community), true) + 1)
        ->and($tags->keys()->sort()->values()->all())->toBe(['Founder', 'Onboarded'])
        ->and(array_keys($tags['Founder']))->toBe(['cuid', 'name', 'color', 'visibility', 'members', 'created_at'])
        ->and($tags['Founder']['cuid'])->toBe($founder->cuid)
        ->and($tags['Founder']['color'])->toBe('purple')
        ->and($tags['Founder']['visibility'])->toBe('members')
        ->and(collect($tags['Founder']['members'])->sort()->values()->all())->toBe(collect([$f['owner']->cuid, $f['member']->cuid])->sort()->values()->all())
        ->and($tags['Onboarded']['visibility'])->toBe('managers')
        ->and($tags['Onboarded']['members'])->toBe([$f['member']->cuid])
        ->and($files['community.json'])->not->toContain('Qxelsewhere')
        ->and($files['README.txt'])->toContain('member tags');
});

test('each invitation of the export holds the cuids of the access groups and the member tags that it gives at the join (#1390)', function () {
    $f = communityExportFixture();
    $group = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Paid']);
    $tag = MemberTag::factory()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Founder']);
    InvitationGrants::attach($f['community']->communityInvitations()->sole(), [$group], [$tag]);

    $files = runCommunityExport($f['community']);
    $community = json_decode($files['community.json'], true);

    expect($community['invitations'][0]['access_groups'])->toBe([$group->cuid])
        ->and($community['invitations'][0]['member_tags'])->toBe([$tag->cuid])
        ->and($community['invitations'][0]['hidden_from_member_list'])->toBeFalse()
        ->and($files['README.txt'])->toContain('invitations (with who sent each one, the access groups and the member tags that it gives at the join, for how many days it gives the groups (`access_days`, empty without an end), and whether it hides the person from the member lists at the join)');
});

test('a pending invitation of the export says when it carries the choice to hide the person; the rows of an import do not (#1396)', function () {
    $f = communityExportFixture();
    $f['community']->communityInvitations()->sole()->forceFill(['hidden_from_member_list' => true])->save();
    $import = InvitationImport::factory()->done()->create(['community_id' => $f['community']->id, 'user_id' => $f['owner']->id]);
    InvitationImportRow::factory()->outcome(KnowiiInvitationImportOutcome::Sent)->create(['invitation_import_id' => $import->id, 'row_number' => 2, 'email' => 'qx-hidden@example.com', 'hidden_from_member_list' => true]);

    $community = json_decode(runCommunityExport($f['community'])['community.json'], true);

    expect($community['invitations'][0]['hidden_from_member_list'])->toBeTrue()
        ->and($community['invitation_imports'][0]['rows'][0])->not->toHaveKey('hidden_from_member_list');
});

test('the export holds the imports of invitations with their rows, after the invitations (#1390)', function () {
    $f = communityExportFixture();
    $import = InvitationImport::factory()->done()->create(['community_id' => $f['community']->id, 'user_id' => $f['owner']->id]);
    InvitationImportRow::factory()->refused(KnowiiInvitationImportRefusal::UnknownTag, 'Nope')->create(['invitation_import_id' => $import->id, 'row_number' => 3, 'email' => 'qx-row@example.com', 'member_tag_names' => ['Nope']]);
    InvitationImportRow::factory()->outcome(KnowiiInvitationImportOutcome::Sent)->create(['invitation_import_id' => $import->id, 'row_number' => 2, 'email' => 'qx-sent@example.com']);
    InvitationImport::factory()->create(['community_id' => Community::factory()->create()->id]);

    $files = runCommunityExport($f['community']);
    $community = json_decode($files['community.json'], true);
    $keys = array_keys($community);

    expect(array_search('invitation_imports', $keys, true))->toBe(array_search('invitations', $keys, true) + 1)
        ->and($community['invitation_imports'])->toHaveCount(1)
        ->and($community['invitation_imports'][0]['cuid'])->toBe($import->cuid)
        ->and($community['invitation_imports'][0]['state'])->toBe('done')
        ->and($community['invitation_imports'][0]['started_by'])->toBe($f['owner']->cuid)
        ->and($community['invitation_imports'][0]['rows'])->toBe([
            ['row_number' => 2, 'email' => 'qx-sent@example.com', 'role' => 'member', 'access_groups' => [], 'member_tags' => [], 'outcome' => 'sent', 'reason' => null],
            ['row_number' => 3, 'email' => 'qx-row@example.com', 'role' => 'member', 'access_groups' => [], 'member_tags' => ['Nope'], 'outcome' => 'refused', 'reason' => 'unknown_tag'],
        ])
        ->and($files['README.txt'])->toContain('the imports of invitations from a file with their rows');
});

test('the export holds the invite links after the member tags, with what they give and who joined, and no token, hash or address anywhere (#1391)', function () {
    $f = communityExportFixture();
    $this->travelTo(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    $group = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Cohort']);
    $tag = MemberTag::factory()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Buyer']);
    $link = InviteLink::factory()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Course buyers', 'max_uses' => 100, 'expires_at' => '2026-11-30T10:00:00Z']);
    $link->accessGroups()->attach($group->id);
    $link->memberTags()->attach($tag->id);
    $link->forceFill(['uses_count' => 3])->save();
    InviteLinkUse::query()->create(['invite_link_id' => $link->id, 'user_id' => $f['member']->id]);
    $elsewhere = InviteLink::factory()->create(['community_id' => Community::factory()->create()->id, 'name' => 'Qxelsewhere link']);

    $files = runCommunityExport($f['community']);
    $community = json_decode($files['community.json'], true);
    $keys = array_keys($community);

    expect(array_search('invite_links', $keys, true))->toBe(array_search('member_tags', $keys, true) + 1)
        ->and($community['invite_links'])->toBe([[
            'cuid' => $link->cuid,
            'name' => 'Qxexport Course buyers',
            'status' => 'active',
            'active' => true,
            'expires_at' => '2026-11-30T10:00:00+00:00',
            'max_uses' => 100,
            'uses_count' => 3,
            'access_groups' => [$group->cuid],
            'access_days' => null,
            'member_tags' => [$tag->cuid],
            'created_at' => '2026-11-23T10:00:00+00:00',
            'uses' => [['user' => $f['member']->cuid, 'joined_at' => '2026-11-23T10:00:00+00:00']],
        ]])
        ->and($files['README.txt'])->toContain('invite links (the name, the state');
    foreach ($files as $name => $content) {
        expect($content)->not->toContain($link->token)
            ->not->toContain($link->token_hash)
            ->not->toContain('/invite/')
            ->not->toContain($elsewhere->token)
            ->not->toContain('Qxelsewhere');
    }
});

test('the export holds the switch of each space and the lock screens, as settings of the community (#1421, ADR 0082)', function () {
    $f = communityExportFixture();
    $group = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Paid members']);
    $course = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $f['community']->id]))->create(['type' => KnowiiSpaceType::Course, 'visibility' => 'groups']);
    $course->accessGroups()->attach($group);
    app(UpdatesSpaceLockScreens::class)->update($f['owner'], $course->fresh(), [
        'show_locked' => true,
        'title' => 'The advanced course',
        'body' => '**Six weeks**',
        'image_upload_cuid' => $f['upload']->cuid,
        'image_alt' => 'A diagram of the course',
        'ways_in' => [['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']],
    ]);

    $files = runCommunityExport($f['community']);
    $spaces = array_column(json_decode($files['community.json'], true)['spaces'], 'show_locked', 'cuid');
    $lockScreens = json_decode($files['lock-screens.json'], true)['lock_screens'];

    expect($spaces[$course->cuid])->toBeTrue()
        ->and(array_values(array_diff_key($spaces, [$course->cuid => true])))->each->toBeFalse()
        ->and($lockScreens)->toHaveCount(1)
        ->and(array_keys($lockScreens[0]))->toBe(['cuid', 'space', 'title', 'body', 'image_upload', 'image_alt', 'ways_in', 'created_at', 'updated_at'])
        ->and($lockScreens[0]['space'])->toBe($course->cuid)
        ->and($lockScreens[0]['body'])->toBe('**Six weeks**')
        ->and($lockScreens[0]['image_upload'])->toBe($f['upload']->cuid)
        ->and($lockScreens[0]['ways_in'])->toBe([['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course']])
        // The export holds no derived HTML
        ->and($files['lock-screens.json'])->not->toContain('<strong>')
        ->and($files['README.txt'])->toContain('lock-screens.json: ');
});

test('the export holds the setting of new members: the landing space in the head and the mark of each access group (#1398, ADR 0083)', function () {
    $f = communityExportFixture();
    $free = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Free tier', 'for_new_members' => true]);
    $paid = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Paid members']);

    $before = json_decode(runCommunityExport($f['community'])['community.json'], true);

    $welcome = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $f['community']->id]))->create();
    $f['community']->update(['landing_space_id' => $welcome->id]);
    $files = runCommunityExport($f['community']);
    $after = json_decode($files['community.json'], true);

    expect($before['community']['landing_space'])->toBeNull()
        ->and($after['community']['landing_space'])->toBe($welcome->cuid)
        ->and(array_column($after['access_groups'], 'for_new_members', 'cuid'))->toBe([$free->cuid => true, $paid->cuid => false])
        ->and($files['README.txt'])->toContain('the landing space of new members')
        ->and($files['README.txt'])->toContain('whether every new member gets each');
});

test('the export holds the programs with their whole path, a draft and a step without its target too (#1862)', function () {
    $f = communityExportFixture();
    $pages = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => KnowiiSpaceType::Pages]);
    $page = Page::factory()->inSpace($pages)->create(['title' => 'The guide']);
    $gold = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Gold']);
    $published = Program::factory()->published()->forGroups($gold)->create(['community_id' => $f['community']->id, 'title' => 'Notes that work', 'outcome' => 'Ten notes', 'description' => 'For a start', 'way_in_name' => 'See what Gold gives you', 'way_in_url' => 'https://example.com/gold']);
    $stage = ProgramStage::factory()->ofProgram($published)->create(['result' => 'Your first note']);
    $steps = [
        ProgramStep::factory()->inStage($stage)->toPage($page)->create(['position' => 0, 'minutes' => 10]),
        ProgramStep::factory()->inStage($stage)->create(['position' => 1, 'url' => 'https://example.com/video', 'title' => 'The video', 'required' => false, 'only_if' => 'Only if you use a tablet']),
        ProgramStep::factory()->inStage($stage)->toPage(null)->create(['position' => 2, 'title' => 'An older guide']),
    ];
    $chat = Space::factory()->inGroup($pages->spaceGroup)->create(['type' => KnowiiSpaceType::Chat]);
    $event = Event::factory()->inSpace(Space::factory()->inGroup($pages->spaceGroup)->create(['type' => KnowiiSpaceType::Events]))->create();
    $resource = CommunityResource::factory()->create(['space_id' => Space::factory()->inGroup($pages->spaceGroup)->create(['type' => KnowiiSpaceType::Resources])->id]);
    foreach ([[KnowiiProgramStepKind::Space, $chat], [KnowiiProgramStepKind::Event, $event], [KnowiiProgramStepKind::Resource, $resource]] as $index => [$kind, $target]) {
        $steps[] = ProgramStep::factory()->inStage($stage)->to($kind, $target)->create(['position' => 3 + $index, 'title' => null, 'minutes' => null]);
    }
    $none = ['page' => null, 'space' => null, 'event' => null, 'resource' => null, 'url' => null, 'title' => null, 'minutes' => null, 'required' => true, 'only_if' => null];
    $draft = Program::factory()->create(['community_id' => $f['community']->id, 'title' => 'Still a draft', 'position' => 1]);
    ProgramLink::query()->create(['community_id' => $f['community']->id, 'program_id' => $published->id, 'next_program_id' => $draft->id, 'position' => 0, 'for_whom' => 'If you want an answer']);
    Program::factory()->published()->create(['title' => 'Secret of the other community']);

    $files = runCommunityExport($f['community']);
    $rows = json_decode($files['programs.json'], true)['programs'];

    $dates = fn (string $value): string => CarbonImmutable::parse($value)->toIso8601String();
    expect(array_column($rows, 'state', 'title'))->toBe(['Notes that work' => 'published', 'Still a draft' => 'draft'])
        ->and($rows[1]['stages'])->toBe([])
        ->and($rows[0])->toEqual([
            'cuid' => $published->cuid, 'title' => 'Notes that work', 'slug' => $published->slug, 'emoji' => null, 'outcome' => 'Ten notes', 'description' => 'For a start',
            'state' => 'published', 'position' => 0, 'start_here_for' => null,
            'door' => 'groups', 'access_groups' => [$gold->cuid], 'way_in_name' => 'See what Gold gives you', 'way_in_url' => 'https://example.com/gold',
            'next_programs' => [['program' => $draft->cuid, 'for_whom' => 'If you want an answer']],
            'published_at' => $dates($published->published_at), 'created_at' => $dates($published->created_at), 'updated_at' => $dates($published->updated_at),
            'cohorts' => [],
            'stages' => [[
                'cuid' => $stage->cuid, 'title' => null, 'text' => null, 'result' => 'Your first note',
                'steps' => [
                    [...$none, 'cuid' => $steps[0]->cuid, 'kind' => 'page', 'page' => $page->cuid, 'minutes' => 10, 'created_at' => $dates($steps[0]->created_at)],
                    [...$none, 'cuid' => $steps[1]->cuid, 'kind' => 'link', 'url' => 'https://example.com/video', 'title' => 'The video', 'required' => false, 'only_if' => 'Only if you use a tablet', 'created_at' => $dates($steps[1]->created_at)],
                    [...$none, 'cuid' => $steps[2]->cuid, 'kind' => 'page', 'title' => 'An older guide', 'created_at' => $dates($steps[2]->created_at)],
                    [...$none, 'cuid' => $steps[3]->cuid, 'kind' => 'space', 'space' => $chat->cuid, 'created_at' => $dates($steps[3]->created_at)],
                    [...$none, 'cuid' => $steps[4]->cuid, 'kind' => 'event', 'event' => $event->cuid, 'created_at' => $dates($steps[4]->created_at)],
                    [...$none, 'cuid' => $steps[5]->cuid, 'kind' => 'resource', 'resource' => $resource->cuid, 'created_at' => $dates($steps[5]->created_at)],
                ],
            ]],
        ])
        ->and($files['README.txt'])->toContain('programs.json: ')
        ->and($files['programs.json'])->not->toContain('Secret of the other community');

    // What a member did in a program is not in the file of the owner (#1864)
    $member = $f['community']->users()->firstOrFail();
    $mine = ['user_id' => $member->id, 'community_id' => $f['community']->id];
    ProgramEnrolment::query()->create([...$mine, 'program_id' => Program::query()->where('title', 'Notes that work')->sole()->id, 'started_at' => '2021-02-03 04:05:06', 'last_activity_at' => '2021-02-03 04:05:06']);
    ProgramMark::query()->create([...$mine, 'page_id' => $page->id, 'marked_at' => '2021-02-03 04:05:06']);
    foreach (runCommunityExport($f['community']) as $name => $content) {
        expect(str_contains($content, '2021-02-03'))->toBeFalse($name);
    }
});

test('the export holds the plan of the community and the plans that were given by hand, and never who gave them (#1910)', function () {
    $f = communityExportFixture();
    plansConfigured();
    Community::query()->whereKey($f['community']->id)->update(['plan_key' => 'acorn']);
    $administrator = User::factory()->create(['email' => 'ada-the-administrator@knowii.test', 'username' => 'ada-the-administrator', 'name' => 'Ada of the instance']);
    config()->set('communities.reserved_names_owners', [$administrator->email]);
    CarbonImmutable::setTestNow('2027-03-01 10:00:00');
    $oak = app(GivesCommunityPlans::class)->give($administrator, $f['community'], ['plan' => 'oak', 'reason' => 'A friend of the site']);
    $birch = app(GivesCommunityPlans::class)->give($administrator, $f['community'], ['plan' => 'birch', 'reason' => 'A smaller one', 'until' => '2027-06-30']);
    CarbonImmutable::setTestNow('2027-03-10 12:00:00');
    app(EndsCommunityPlans::class)->end($administrator, $oak, ['reason' => 'The help is over']);
    $files = runCommunityExport($f['community']->refresh());
    $community = json_decode($files['community.json'], true);

    expect(array_intersect_key($community['community'], array_flip(['plan', 'plan_of_before', 'plan_of_before_kept_since'])))->toBe([
        'plan' => ['key' => 'birch', 'name' => 'Birch'],
        'plan_of_before' => ['key' => 'oak', 'name' => 'Oak'],
        'plan_of_before_kept_since' => '2027-03-10',
    ])
        ->and($community['plans_given'])->toBe([
            ['cuid' => $oak->cuid, 'plan' => ['key' => 'oak', 'name' => 'Oak'], 'reason' => 'A friend of the site', 'starts_on' => '2027-03-01', 'ends_on' => null, 'ended_at' => '2027-03-10T12:00:00+00:00', 'end_kind' => 'by_hand', 'end_reason' => 'The help is over'],
            ['cuid' => $birch->cuid, 'plan' => ['key' => 'birch', 'name' => 'Birch'], 'reason' => 'A smaller one', 'starts_on' => '2027-03-01', 'ends_on' => '2027-06-30', 'ended_at' => null, 'end_kind' => null, 'end_reason' => null],
        ])
        ->and($files['README.txt'])->toContain('the plans that the team of the site gave to it by hand');
    foreach ($files as $name => $content) {
        expect(str_contains($content, 'ada-the-administrator') || str_contains($content, 'Ada of the instance') || str_contains($content, $administrator->cuid))->toBeFalse($name);
    }

    // What was given stays in the export of an instance whose file is gone, without a name that nobody knows any more
    config()->set('plans', null);
    $community = json_decode(runCommunityExport($f['community']->refresh())['community.json'], true);
    expect($community['community']['plan'])->toBe(['key' => 'birch', 'name' => null])
        ->and(array_column($community['plans_given'], 'cuid'))->toBe([$oak->cuid, $birch->cuid]);
});

test('the export of a community that never got a plan by hand holds the plan of everybody (#1910)', function () {
    $f = communityExportFixture();
    plansConfigured();
    Community::query()->whereKey($f['community']->id)->update(['plan_key' => 'acorn']);
    $community = json_decode(runCommunityExport($f['community']->refresh())['community.json'], true);

    expect($community['community']['plan'])->toBe(['key' => 'acorn', 'name' => 'Acorn'])->and($community['community']['plan_of_before'])->toBeNull()->and($community['plans_given'])->toBe([]);
});
