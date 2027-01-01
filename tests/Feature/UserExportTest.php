<?php

use App\Actions\Users\ExportUser;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Plans\EndsCommunityPlans;
use App\Contracts\Plans\GivesCommunityPlans;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiInvitationImportOutcome;
use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplayState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\InvitationImport;
use App\Models\InvitationImportRow;
use App\Models\InviteLink;
use App\Models\InviteLinkUse;
use App\Models\LessonProgress;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\MemberAlert;
use App\Models\MemberTag;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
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
use App\Models\Recording;
use App\Models\Replay;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\StorageAlert;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\ExportFolder;
use App\Support\ExportRoom;
use App\Support\InvitationGrants;
use App\Support\MemberTagAssignments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * The export of the data of a member (#1343): the copy that the privacy policy promises (section 8).
 */

/**
 * A member with a profile, an avatar, a membership, a post, a comment on the post of someone else, a chat message, a
 * reaction, a curated resource, an upload with its file, a block, a token, a session and a direct message. Another
 * member has a post and a direct message in the same community: they must stay out of the export.
 *
 * @return array{member: User, other: User, community: Community, upload: Upload, post: Post, token: string, tokenHash: string}
 */
function userExportFixture(): array
{
    Storage::fake('local');
    Storage::fake('public');

    $member = User::factory()->create(['email' => 'member@example.com', 'name' => 'Marie Member', 'email_verified_at' => now()]);
    $profile = UserProfile::factory()->create(['user_id' => $member->id, 'name' => 'Marie Member', 'headline' => 'Grows tomatoes on a balcony', 'bio' => 'I grow tomatoes', 'location' => 'Brussels', 'phone' => '+32 000 00 00']);
    $other = User::factory()->create(['email' => 'other@example.com']);
    $owner = User::factory()->create(['email' => 'owner@example.com']);

    $community = Community::factory()->create(['owner_id' => $owner->id, 'name' => 'Garden Club']);
    $community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Moderator]);
    $community->users()->attach($other, ['role' => KnowiiCommunityMemberRole::Member]);
    $community->communityInvitations()->create(['email' => 'member@example.com', 'role' => 'member']);

    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $space = Space::factory()->inGroup($group)->create();
    $chat = Space::factory()->inGroup($group)->create(['type' => 'chat']);
    $resources = Space::factory()->inGroup($group)->create(['type' => 'resources']);

    $post = Post::factory()->inSpace($space)->create(['author_id' => $member->id, 'title' => 'My tomato post', 'body' => 'How I grow tomatoes']);
    $otherPost = Post::factory()->inSpace($space)->create(['author_id' => $other->id, 'title' => 'Title of the other post', 'body' => 'Body written by the other member']);
    Comment::factory()->onPost($otherPost)->create(['author_id' => $member->id, 'body' => 'Nice words from Marie']);
    Comment::factory()->onPost($post)->create(['author_id' => $other->id, 'body' => 'A comment of the other member']);
    ChatMessage::factory()->inSpace($chat)->create(['author_id' => $member->id, 'body' => 'Hello from Marie in the chat']);
    ChatMessage::factory()->inSpace($chat)->create(['author_id' => $other->id, 'body' => 'Chat words of the other member']);
    (new Reaction(['community_id' => $community->id, 'user_id' => $member->id, 'emoji' => '👍']))->forceFill(['post_id' => $otherPost->id])->save();
    CommunityResource::factory()->create(['space_id' => $resources->id, 'curator_id' => $profile->id, 'name' => 'Seed catalog']);

    Storage::disk('public')->put('uploads/tomato.png', 'UPLOAD-BYTES');
    $upload = Upload::create([
        'community_id' => $community->id, 'user_id' => $member->id, 'disk' => 'public', 'path' => 'uploads/tomato.png',
        'mime_type' => 'image/png', 'width' => 10, 'height' => 10, 'size_bytes' => 12, 'alt' => 'A tomato',
    ]);

    $avatarPath = 'avatars/'.$member->cuid.'/face.png';
    Storage::disk('public')->put($avatarPath, 'AVATAR-BYTES');
    $member->forceFill(['avatar_path' => $avatarPath, 'avatar_disk' => 'public'])->save();

    $member->blockedUsers()->attach($other);

    $newToken = $member->createToken('Backup script', ['read']);
    DB::table('sessions')->insert([
        'id' => 'session-of-marie', 'user_id' => $member->id, 'ip_address' => '203.0.113.7', 'user_agent' => 'Firefox on Linux',
        'payload' => 'SECRET-SESSION-PAYLOAD', 'last_activity' => now()->getTimestamp(),
    ]);

    $conversation = Conversation::create(['community_id' => $community->id, 'created_by' => $member->id]);
    $conversation->participants()->attach([$member->id, $other->id]);
    foreach ([[$member, 'Marie private words'], [$other, 'Private words of the other side']] as [$author, $body]) {
        ChatMessage::factory()->state(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id, 'author_id' => $author->id, 'body' => $body])->create();
    }

    return ['member' => $member, 'other' => $other, 'community' => $community, 'upload' => $upload, 'post' => $post, 'token' => $newToken->plainTextToken, 'tokenHash' => $newToken->accessToken->token];
}

/**
 * Runs the command and reads the zip file that it prints.
 *
 * @return array<string, string> the content of each file of the zip, by name
 */
function runUserExport(User $user): array
{
    $status = Artisan::call('users:export', ['email' => $user->email]);
    expect($status)->toBe(0);

    $path = trim(Artisan::output());
    expect($path)->toEndWith('.zip')->and(file_exists($path))->toBeTrue();

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $files[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }
    $zip->close();

    return $files;
}

test('the export holds the account, the profile, the membership, the content and the files of the member', function () {
    $f = userExportFixture();

    $files = runUserExport($f['member']);
    $account = json_decode($files['account.json'], true);
    $memberships = json_decode($files['memberships.json'], true);
    $activity = json_decode($files['activity.json'], true);

    expect(array_keys($files))->toContain('README.txt', 'account.json', 'memberships.json', 'activity.json', 'posts.json', 'comments.json', 'pages.json', 'chat-messages.json', 'direct-messages.json', 'reactions.json', 'resources.json', 'uploads.json')
        ->and($account['format_version'])->toBe(1)
        ->and($account['account']['cuid'])->toBe($f['member']->cuid)
        ->and($account['account']['email'])->toBe('member@example.com')
        ->and($account['account']['name'])->toBe('Marie Member')
        ->and($account['account']['email_verified_at'])->not->toBeNull()
        ->and($account['account'])->not->toHaveKey('session_version')
        ->and($account['account']['two_factor_authentication'])->toBeFalse()
        ->and($account['account']['show_online_status'])->toBeTrue()
        ->and($account['account']['avatar'])->toBe('files/avatar.png')
        ->and($account['profile']['headline'])->toBe('Grows tomatoes on a balcony')
        ->and($account['profile']['bio'])->toBe('I grow tomatoes')
        ->and($account['profile']['location'])->toBe('Brussels')
        ->and($account['profile']['phone'])->toBe('+32 000 00 00')
        ->and($account['profile']['field_visibility'])->toBeArray()->toHaveKey('phone')->toHaveKey('headline')
        ->and($memberships['memberships'])->toHaveCount(1)
        ->and($memberships['memberships'][0]['community'])->toBe($f['community']->cuid)
        ->and($memberships['memberships'][0]['community_slug'])->toBe($f['community']->slug)
        ->and($memberships['memberships'][0]['role'])->toBe('moderator')
        // No card: a membership from before it (#1398)
        ->and($memberships['memberships'][0])->toHaveKey('getting_started', null)
        ->and($memberships['invitations'][0]['email'])->toBe('member@example.com')
        ->and($activity['blocked_members'][0]['user'])->toBe($f['other']->cuid)
        ->and($activity['blocked_members'][0]['username'])->toBe($f['other']->username)
        ->and($activity['api_tokens'][0]['name'])->toBe('Backup script')
        ->and($activity['api_tokens'][0]['abilities'])->toBe(['read'])
        ->and($activity['sessions'][0]['ip_address'])->toBe('203.0.113.7')
        ->and($activity['sessions'][0]['browser'])->toBe('Firefox on Linux');

    $posts = json_decode($files['posts.json'], true)['posts'];
    $comments = json_decode($files['comments.json'], true)['comments'];
    expect($posts)->toHaveCount(1)
        ->and($posts[0]['cuid'])->toBe($f['post']->cuid)
        ->and($posts[0]['body'])->toBe('How I grow tomatoes')
        ->and($posts[0]['community'])->toBe($f['community']->cuid)
        ->and($posts[0])->toHaveKeys(['space', 'space_slug'])
        ->and($comments)->toHaveCount(1)
        ->and($comments[0]['body'])->toBe('Nice words from Marie')
        ->and($comments[0]['post']['title'])->toBe('Title of the other post')
        ->and($files['chat-messages.json'])->toContain('Hello from Marie in the chat')
        ->and($files['reactions.json'])->toContain('👍')
        ->and($files['resources.json'])->toContain('Seed catalog');

    $direct = json_decode($files['direct-messages.json'], true)['direct_messages'];
    expect($direct)->toHaveCount(1)
        ->and($direct[0]['body'])->toBe('Marie private words')
        ->and($direct[0]['conversation'])->not->toBeNull();

    $uploads = json_decode($files['uploads.json'], true)['uploads'];
    $entry = 'files/uploads/'.$f['upload']->cuid.'-tomato.png';
    expect($uploads[0]['file'])->toBe($entry)
        ->and($uploads[0]['alt'])->toBe('A tomato')
        ->and($files[$entry])->toBe('UPLOAD-BYTES')
        ->and($files['files/avatar.png'])->toBe('AVATAR-BYTES');
});

test('the export has nothing that another member wrote, no secret and no internal id', function () {
    $f = userExportFixture();

    $files = runUserExport($f['member']);
    $all = implode("\n", $files);

    expect($all)->not->toContain('Body written by the other member')
        ->and($all)->not->toContain('A comment of the other member')
        ->and($all)->not->toContain('Chat words of the other member')
        ->and($all)->not->toContain('Private words of the other side')
        ->and($all)->not->toContain($f['member']->password)
        ->and($all)->not->toContain('"password"')
        ->and($all)->not->toContain('two_factor_secret')
        ->and($all)->not->toContain('two_factor_recovery_codes')
        ->and($all)->not->toContain('remember_token')
        ->and($all)->not->toContain('body_html')
        ->and($all)->not->toContain('SECRET-SESSION-PAYLOAD')
        ->and($all)->not->toContain(explode('|', $f['token'])[1])
        ->and($all)->not->toContain($f['tokenHash'])
        ->and($all)->not->toContain('other@example.com');

    foreach ($files as $name => $content) {
        if (str_ends_with($name, '.json')) {
            expect(json_decode($content, true))->toBeArray()->and($content)->not->toMatch('/"(id|owner_id|community_id|user_id|post_id|space_id|author_id|curator_id|last_read_message_id)":/');
        }
    }
});

test('the export holds the lessons that the member marked as done and their quiz results, and none of another member (#1860)', function () {
    $f = userExportFixture();
    $course = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $f['community']->id]))->create(['type' => KnowiiSpaceType::Course]);
    $lesson = Page::factory()->inSpace($course)->create(['title' => 'The first lesson']);
    $quiz = Quiz::query()->create(['community_id' => $f['community']->id, 'page_id' => $lesson->id, 'pass_mark' => 70]);
    foreach ([[$f['member'], 100], [$f['other'], 40]] as [$user, $score]) {
        LessonProgress::query()->create(['user_id' => $user->id, 'community_id' => $f['community']->id, 'space_id' => $course->id, 'page_id' => $lesson->id, 'completed_at' => '2025-03-04 05:06:07']);
        QuizResult::query()->create(['user_id' => $user->id, 'quiz_id' => $quiz->id, 'community_id' => $f['community']->id, 'best_score' => $score, 'last_score' => $score, 'last_answers' => [], 'attempts' => 1]);
    }

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect($activity['lessons_done'])->toHaveCount(1)
        ->and($activity['lessons_done'][0]['page'])->toBe($lesson->cuid)
        ->and($activity['lessons_done'][0]['page_title'])->toBe('The first lesson')
        ->and($activity['lessons_done'][0]['completed_at'])->toStartWith('2025-03-04T05:06:07')
        ->and($activity['quiz_results'])->toHaveCount(1)
        ->and($activity['quiz_results'][0]['quiz'])->toBe($quiz->cuid)
        ->and($activity['quiz_results'][0]['best_score'])->toBe(100)
        ->and($files['README.txt'])->toContain('the lessons you marked as done, your quiz results');
});

test('the export holds the programs that the member started and their marks, and none of another member (#1864)', function () {
    $f = userExportFixture();
    $group = SpaceGroup::factory()->create(['community_id' => $f['community']->id]);
    $open = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Pages]))->create(['title' => 'The open guide']);
    $closed = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Groups]))->create(['title' => 'The closed guide']);
    $program = Program::factory()->published()->create(['community_id' => $f['community']->id, 'title' => 'Notes that work']);
    $draft = Program::factory()->create(['community_id' => $f['community']->id, 'title' => 'The plan of the managers']);
    // What comes next (#1868): the words of the managers, also when the member cannot see that program
    foreach ([$draft, $archived = Program::factory()->archived()->create(['community_id' => $f['community']->id, 'title' => 'The old program'])] as $position => $after) {
        ProgramLink::query()->create(['community_id' => $f['community']->id, 'program_id' => $program->id, 'next_program_id' => $after->id, 'position' => $position, 'for_whom' => 'For the ones who stay']);
    }
    $stage = ProgramStage::factory()->ofProgram($program)->create(['title' => 'Collect', 'result' => 'Ten notes that lead to each other']);
    $step = ProgramStep::factory()->inStage($stage)->create(['title' => 'The video']);
    $f['community']->users()->updateExistingPivot($f['member']->id, ['role' => 'member']);
    foreach ([$f['member'], $f['other']] as $index => $user) {
        $mine = ['user_id' => $user->id, 'community_id' => $f['community']->id];
        $day = '2025-03-0'.($index + 1).' 05:06:07';
        ProgramEnrolment::query()->create([...$mine, 'program_id' => $program->id, 'started_at' => $day, 'last_activity_at' => $day, 'last_step_id' => $step->id, 'completed_at' => $day]);
        foreach ([['page_id' => $open->id], ['page_id' => $closed->id], ['program_step_id' => $step->id], ['program_stage_id' => $stage->id]] as $item) {
            ProgramMark::query()->create([...$mine, ...$item, 'marked_at' => $day]);
        }
    }
    ProgramEnrolment::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'program_id' => $draft->id, 'started_at' => now(), 'last_activity_at' => now()]);
    $next = ProgramStage::factory()->ofProgram($draft)->create(['result' => 'The next result']);
    $link = ProgramStep::factory()->inStage($next)->create(['title' => 'The next plan']);
    foreach ([['program_step_id' => $link->id], ['program_stage_id' => $next->id]] as $item) {
        ProgramMark::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, ...$item, 'marked_at' => now()]);
    }
    $lesson = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'slug' => 'the-closed-course']))->create(['title' => 'The closed lesson']);
    LessonProgress::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'space_id' => $lesson->space_id, 'page_id' => $lesson->id, 'completed_at' => now()]);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect($activity['programs'])->toHaveCount(2)
        ->and($activity['programs'][0])->toMatchArray(['community' => $f['community']->cuid, 'program' => $program->cuid, 'program_title' => 'Notes that work', 'last_step' => $step->cuid])
        ->and($activity['programs'][0]['completed_at'])->toStartWith('2025-03-01T05:06:07')
        // A draft: the words of the managers stay with them
        ->and($activity['programs'][1])->toMatchArray(['program' => $draft->cuid, 'program_title' => null, 'completed_at' => null])
        ->and(array_map(static fn (array $row): array => [$row['page'] ?? $row['step'] ?? $row['stage'], $row['title']], $activity['program_marks']))
        ->toBe([[$open->cuid, 'The open guide'], [$closed->cuid, null], [$step->cuid, 'The video'], [$stage->cuid, 'Ten notes that lead to each other'], [$link->cuid, null], [$next->cuid, null]])
        ->and(array_column($activity['program_marks'], 'space_slug'))->toBe([$open->space->slug, null])
        ->and($activity['program_marks'][1])->toMatchArray(['space' => $closed->space->cuid, 'space_slug' => null])
        // A place that the member cannot read any more: the cuid, without a word of it
        ->and($activity['lessons_done'])->toHaveCount(1)
        ->and($activity['lessons_done'][0])->toMatchArray(['space' => $lesson->space->cuid, 'space_slug' => null, 'page' => $lesson->cuid, 'page_title' => null])
        ->and($files['activity.json'])->not->toContain('The next plan')->not->toContain('The next result')->not->toContain('the-closed-course')
        ->and($files['activity.json'])->not->toContain('2025-03-02T05')->not->toContain('The plan of the managers')
        ->and(implode('', $files))->not->toContain('The old program')->not->toContain($archived->cuid)->not->toContain('For the ones who stay')
        ->and($files['README.txt'])->toContain('the programs that you started')->toContain('the stages whose result you said you have');
});

test('a free lesson that the member marked keeps its title in the export, without the slug of its closed space (#1881)', function () {
    $f = userExportFixture();
    $f['community']->users()->updateExistingPivot($f['member']->id, ['role' => 'member']);
    $f['community']->update(['visibility' => 'private']);
    $group = SpaceGroup::factory()->create(['community_id' => $f['community']->id]);
    $mine = ['user_id' => $f['member']->id, 'community_id' => $f['community']->id];
    foreach (['The free one' => true, 'The closed one' => false] as $title => $isFree) {
        $lesson = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups]))->create(['title' => $title]);
        $page = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Groups]))->create(['title' => $title]);
        Page::query()->toBase()->whereIn('id', [$lesson->id, $page->id])->update(['free_preview' => $isFree]);
        LessonProgress::query()->create([...$mine, 'space_id' => $lesson->space_id, 'page_id' => $lesson->id, 'completed_at' => now()]);
        ProgramMark::query()->create([...$mine, 'page_id' => $page->id, 'marked_at' => now()]);
    }

    $activity = json_decode(runUserExport($f['member'])['activity.json'], true);

    expect(array_column($activity['lessons_done'], 'page_title'))->toBe(['The free one', null])
        ->and(array_column($activity['program_marks'], 'title'))->toBe(['The free one', null])
        ->and([...array_column($activity['lessons_done'], 'space_slug'), ...array_column($activity['program_marks'], 'space_slug')])->toBe([null, null, null, null]);
});

test('the marks on an event, a resource and a whole space have a title only while the member can read them (#1865)', function () {
    $f = userExportFixture();
    $group = SpaceGroup::factory()->create(['community_id' => $f['community']->id]);
    $f['community']->users()->updateExistingPivot($f['member']->id, ['role' => 'member']);
    $mine = ['user_id' => $f['member']->id, 'community_id' => $f['community']->id];
    $expected = [];
    foreach (['open' => KnowiiSpaceVisibility::Members, 'closed' => KnowiiSpaceVisibility::Groups] as $word => $visibility) {
        $space = static fn (KnowiiSpaceType $type): Space => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => $visibility, 'name' => 'The '.$word.' '.$type->value]);
        $event = Event::factory()->inSpace($space(KnowiiSpaceType::Events))->hostedBy($f['other'])->create(['title' => 'The '.$word.' hour']);
        $resource = CommunityResource::factory()->create(['space_id' => $space(KnowiiSpaceType::Resources)->id, 'name' => 'The '.$word.' book']);
        $chat = $space(KnowiiSpaceType::Chat);
        foreach ([['event_id' => $event->id], ['community_resource_id' => $resource->id], ['space_id' => $chat->id]] as $item) {
            ProgramMark::query()->create([...$mine, ...$item, 'marked_at' => now()]);
        }
        $isOpen = $word === 'open';
        array_push($expected,
            [$event->cuid, null, false, $event->space->cuid, $isOpen ? 'The open hour' : null],
            [null, $resource->cuid, false, $resource->space->cuid, $isOpen ? 'The open book' : null],
            [null, null, true, $chat->cuid, $isOpen ? 'The open chat' : null],
        );
    }
    // A draft again: the event is for its host
    $draft = Event::factory()->inSpace(Space::query()->where('name', 'The open events')->sole())->hostedBy($f['other'])->create(['title' => 'The draft hour', 'state' => KnowiiEventState::Draft]);
    ProgramMark::query()->create([...$mine, 'event_id' => $draft->id, 'marked_at' => now()]);
    $expected[] = [$draft->cuid, null, false, $draft->space->cuid, null];
    $lesson = Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course]))->create();
    $program = Program::factory()->published()->create(['community_id' => $f['community']->id]);
    ProgramEnrolment::query()->create([...$mine, 'program_id' => $program->id, 'started_at' => now(), 'last_activity_at' => now(), 'last_page_id' => $lesson->id]);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect(array_map(static fn (array $row): array => [$row['event'], $row['resource'], $row['is_whole_space'], $row['space'], $row['title']], $activity['program_marks']))->toBe($expected)
        ->and($activity['programs'][0]['last_lesson'])->toBe($lesson->cuid)
        ->and($files['activity.json'])->not->toContain('The closed')->not->toContain('The draft');
});

test('the export is one zip file under exports/ of the local disk, named after the username', function () {
    $f = userExportFixture();
    // The file name holds the current second: keep the clock still, or a slow run fails (#1471)
    $this->freezeTime();

    Artisan::call('users:export', ['email' => 'member@example.com']);
    $path = trim(Artisan::output());

    expect(Storage::disk('local')->files(ExportFolder::DIRECTORY))->toHaveCount(1)
        ->and(basename($path))->toBe('user-'.$f['member']->username.'-'.now()->format('Ymd-His').'.zip')
        ->and($path)->toBe(Storage::disk('local')->path(ExportFolder::DIRECTORY.'/'.basename($path)));
});

test('the export is logged with the cuid of the member, not with the content', function () {
    $f = userExportFixture();
    Log::spy();

    runUserExport($f['member']);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'User exported' && $context === ['user' => $f['member']->cuid])->once();
});

test('the command says when no account has the email address, and writes nothing', function () {
    Storage::fake('local');

    $this->artisan('users:export', ['email' => 'nobody@example.com'])->expectsOutputToContain('No account has this email address.')->assertFailed();

    expect(Storage::disk('local')->files(ExportFolder::DIRECTORY))->toBeEmpty();
});

test('a member without a profile, avatar or content gets an export too', function () {
    Storage::fake('local');
    $user = User::factory()->create(['email' => 'empty@example.com']);

    $files = runUserExport($user);
    $account = json_decode($files['account.json'], true);

    expect($account['account']['avatar'])->toBeNull()
        ->and($account['profile'])->toBe([])
        ->and(json_decode($files['posts.json'], true)['posts'])->toBe([]);
});

test('the export of a member without a headline holds the key with null, and the choice for it (#1688)', function () {
    Storage::fake('local');
    $user = User::factory()->withUserProfile()->create();
    $user->profile->forceFill(['field_visibility' => ['headline' => false]])->save();

    $account = json_decode(runUserExport($user)['account.json'], true);

    expect($account['format_version'])->toBe(1)
        ->and($account['profile'])->toHaveKey('headline')
        ->and($account['profile']['headline'])->toBeNull()
        ->and($account['profile']['field_visibility']['headline'])->toBeFalse()
        ->and(array_search('headline', array_keys($account['profile']), true))->toBe(array_search('username', array_keys($account['profile']), true) + 1);
});

test('retention:prune deletes an old user export and keeps a recent one', function () {
    Storage::fake('local');
    foreach (['user-old-20260101-000000.zip' => 8, 'user-new-20260101-000000.zip' => 6] as $name => $days) {
        Storage::disk('local')->put('exports/'.$name, 'zip');
        touch(Storage::disk('local')->path('exports/'.$name), now()->subDays($days)->getTimestamp());
    }

    $this->artisan('retention:prune')->assertSuccessful();

    expect(Storage::disk('local')->exists('exports/user-old-20260101-000000.zip'))->toBeFalse()
        ->and(Storage::disk('local')->exists('exports/user-new-20260101-000000.zip'))->toBeTrue();
});

test('the export action is behind its contract', function () {
    expect(app(ExportsUsers::class))->toBeInstanceOf(ExportUser::class);
});

test('the export lists the comments of the member on events with the cuid and the title of the event (#1516)', function () {
    $f = userExportFixture();
    $events = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => 'events']);
    $event = Event::factory()->inSpace($events)->hostedBy($f['other'])->create(['title' => 'Harvest office hour']);
    $comment = Comment::factory()->onEvent($event)->create(['author_id' => $f['member']->id, 'body' => 'Thank you for the harvest tips']);

    $files = runUserExport($f['member']);
    $row = collect(json_decode($files['comments.json'], true)['comments'])->firstWhere('cuid', $comment->cuid);

    expect($row)->toMatchArray([
        'post' => null,
        'resource' => null,
        'event' => ['cuid' => $event->cuid, 'title' => 'Harvest office hour'],
        'space' => $events->cuid,
        'body' => 'Thank you for the harvest tips',
    ])->and($files['README.txt'])->toContain('your comments (Markdown) on posts, resources, events, lessons and pages');
});

test('the export lists the comments of the member on lessons with the cuid and the title of the lesson, also behind a quiz (#1440)', function () {
    $f = userExportFixture();
    $course = Space::factory()->inGroup(SpaceGroup::query()->where('community_id', $f['community']->id)->firstOrFail())->create(['type' => 'course']);
    $lesson = Page::factory()->inSpace($course)->create(['title' => 'The harvest', 'author_id' => $f['other']->id]);
    lessonQuiz($lesson);
    $comment = Comment::factory()->onPage($lesson)->create(['author_id' => $f['member']->id, 'body' => 'Which tool do you use?']);
    Comment::factory()->onPage($lesson)->create(['author_id' => $f['other']->id, 'body' => 'The words of another member']);

    $files = runUserExport($f['member']);
    $row = collect(json_decode($files['comments.json'], true)['comments'])->firstWhere('cuid', $comment->cuid);

    expect($row)->toMatchArray(['post' => null, 'resource' => null, 'event' => null, 'page' => ['cuid' => $lesson->cuid, 'title' => 'The harvest'], 'space' => $course->cuid, 'body' => 'Which tool do you use?'])
        ->and(implode('', $files))->not->toContain('The words of another member');
});

test('the export lists the notifications of the member without any text or name of another member (#1474)', function () {
    $f = userExportFixture();
    $replier = $f['other'];
    $post = Post::query()->where('author_id', $f['member']->id)->firstOrFail();
    $comment = Comment::factory()->onPost($post)->create(['author_id' => $replier->id, 'body' => 'Secret words of the replier']);
    Notification::factory()->forComment($comment, $f['member'], $replier)->create(['kind' => 'post_comment', 'seen_at' => now()]);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect($activity['notifications'])->toHaveCount(1)
        ->and($activity['notifications'][0]['kind'])->toBe('post_comment')
        ->and($activity['notifications'][0]['community'])->toBe($f['community']->cuid)
        ->and($activity['notifications'][0]['comment'])->toBe($comment->cuid)
        ->and($activity['notifications'][0]['post'])->toBeNull()
        ->and($activity['notifications'][0]['seen_at'])->not->toBeNull()
        ->and($activity['notifications'][0]['read_at'])->toBeNull()
        ->and($activity['notifications'][0])->not->toHaveKey('actor')
        ->and(json_encode($activity['notifications']))->not->toContain('Secret words')->not->toContain($replier->username)->not->toContain($replier->name)
        ->and($files['README.txt'])->toContain('your notifications');
});

test('the export gives the numbers of a line about a full storage (#1909)', function () {
    $f = userExportFixture();
    $numbers = ['percent' => StorageAlert::NEARLY_FULL, 'used_bytes' => 81, 'limit_bytes' => 100];
    $alert = StorageAlert::query()->create(['community_id' => $f['community']->id, ...$numbers]);
    Notification::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'kind' => KnowiiNotificationKind::Storage, 'storage_alert_id' => $alert->id, 'dedupe_key' => 'storage:'.$alert->id]);

    $lines = json_decode(runUserExport($f['member'])['activity.json'], true)['notifications'];

    expect(collect($lines)->where('kind', 'storage')->sole()['storage'])->toBe($numbers)
        // Only a line about the members has their numbers
        ->and(collect($lines)->every(static fn (array $line): bool => ! array_key_exists('member_places', $line)))->toBeTrue();
});

test('the export gives the numbers of a line about a community that is nearly full (#1910)', function () {
    $f = userExportFixture();
    $numbers = ['percent' => MemberAlert::NEARLY_FULL, 'used' => 8, 'most' => 10];
    $alert = MemberAlert::query()->create(['community_id' => $f['community']->id, ...$numbers]);
    Notification::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'kind' => KnowiiNotificationKind::MemberPlaces, 'member_alert_id' => $alert->id, 'dedupe_key' => 'member_places:'.$alert->id]);

    $lines = json_decode(runUserExport($f['member'])['activity.json'], true)['notifications'];

    expect(collect($lines)->where('kind', 'member_places')->sole()['member_places'])->toBe($numbers);
});

test('the export names the report and the decision of the lines about a decision, and the email of each (#1480)', function () {
    $f = userExportFixture();
    $post = Post::query()->where('author_id', $f['member']->id)->firstOrFail();
    $decision = ModerationCase::factory()->onPost($post)->decided(KnowiiModerationContentAction::Removed, $f['other'])->create();
    Report::factory()->on($decision)->by($f['other'])->create();
    $case = ModerationCase::factory()->kept($f['other'])->create(['content_title' => 'Secret words of the author']);
    $report = Report::factory()->on($case)->by($f['member'])->create();
    app(Notifies::class)->notifyModeration([$decision->id, $case->id]);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);
    $lines = collect($activity['notifications'])->keyBy('kind');

    expect($lines['moderation_decision'])->toMatchArray(['moderation_decision' => $decision->cuid, 'report' => null, 'post' => null])
        ->and($lines['report_result'])->toMatchArray(['report' => $report->cuid, 'moderation_decision' => null, 'post' => null])
        ->and(collect($activity['mail_deliveries'])->whereIn('kind', ['moderation_decision', 'report_result'])->pluck('notifications')->flatten()->sort()->values()->all())
        ->toBe($lines->pluck('cuid')->sort()->values()->all())
        // Never the case of a report that the member sent, a text, or the person who reported or decided
        ->and(json_encode([$activity['notifications'], $activity['mail_deliveries']]))->not->toContain($case->cuid)->not->toContain('Secret words')->not->toContain($f['other']->cuid)
        ->and($files['README.txt'])->toContain('with the report that you sent or the decision about you');
});

test('the export names a line about a new report without its case (#1480)', function () {
    $f = userExportFixture();
    $case = ModerationCase::factory()->onProfile($f['other'], $f['community'])->create();
    $report = Report::factory()->on($case)->create();
    $line = Notification::factory()->forCase($case, $f['member'], KnowiiNotificationKind::ReportNew)->create();

    $files = runUserExport($f['member']);
    $rows = collect(json_decode($files['activity.json'], true)['notifications'])->where('kind', 'report_new')->values();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['cuid' => $line->cuid, 'community' => $f['community']->cuid, 'report' => null, 'moderation_decision' => null, 'post' => null]);
    foreach ([$case->cuid, $report->cuid, $f['other']->cuid, $report->reporter?->cuid] as $hidden) {
        expect(json_encode($rows))->not->toContain((string) $hidden);
    }
    expect($files['README.txt'])->toContain('only the community for a new report that you could decide on');
});

test('the export names the notifications that an email held (#1393)', function () {
    $f = userExportFixture();
    $post = Post::query()->where('author_id', $f['member']->id)->firstOrFail();
    $comment = Comment::factory()->onPost($post)->create(['author_id' => $f['other']->id]);
    $line = Notification::factory()->forComment($comment, $f['member'], $f['other'])->create(['kind' => 'post_comment']);
    $delivery = MailDelivery::query()->create(['kind' => KnowiiMailKind::RepliesAndMentions, 'user_id' => $f['member']->id, 'status' => KnowiiMailDeliveryStatus::Sent]);
    MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'notification_id' => $line->id, 'through_item_id' => $comment->id]);
    $message = waitingMessage($f['member'], $f['other']);
    MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'conversation_id' => $message->conversation_id, 'through_item_id' => $message->id]);

    $files = runUserExport($f['member']);
    $row = collect(json_decode($files['activity.json'], true)['mail_deliveries'])->firstWhere('cuid', $delivery->cuid);

    expect($row['notifications'] ?? null)->toBe([$line->cuid])
        ->and($row['conversations'] ?? null)->toBe([$message->conversation->cuid])
        ->and($files['README.txt'])->toContain('the identifiers of the notifications and the conversations that it held');
});

test('the export lists the follows and the levels of the member without any text or name of another member (#1475)', function () {
    $f = userExportFixture();
    $other = $f['other'];
    $mine = Post::query()->where('author_id', $f['member']->id)->firstOrFail();
    $theirs = Post::query()->where('author_id', $other->id)->firstOrFail();
    $chat = Space::query()->where('community_id', $f['community']->id)->where('type', 'chat')->firstOrFail();
    $space = Space::query()->where('community_id', $f['community']->id)->where('type', 'discussion')->firstOrFail();
    $root = ChatMessage::factory()->inSpace($chat)->create(['author_id' => $other->id]);
    NotificationFollow::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'post_id' => $mine->id, 'state' => 'following', 'reason' => 'wrote']);
    NotificationFollow::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'post_id' => $theirs->id, 'state' => 'muted', 'reason' => 'manual']);
    NotificationFollow::query()->create(['user_id' => $f['member']->id, 'community_id' => $f['community']->id, 'chat_message_id' => $root->id, 'state' => 'stopped', 'reason' => 'manual']);
    NotificationFollow::query()->create(['user_id' => $other->id, 'community_id' => $f['community']->id, 'post_id' => $mine->id, 'state' => 'following', 'reason' => 'manual']);
    NotificationSpaceLevel::query()->create(['user_id' => $f['member']->id, 'space_id' => $space->id, 'level' => 'none']);
    NotificationSpaceLevel::query()->create(['user_id' => $other->id, 'space_id' => $space->id, 'level' => 'all']);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect($activity['notification_follows'])->toHaveCount(3)
        ->and(collect($activity['notification_follows'])->firstWhere('post', $mine->cuid))->toMatchArray(['state' => 'following', 'reason' => 'wrote', 'community' => $f['community']->cuid, 'chat_message' => null])
        ->and(collect($activity['notification_follows'])->firstWhere('post', $theirs->cuid)['state'])->toBe('muted')
        ->and(collect($activity['notification_follows'])->firstWhere('chat_message', $root->cuid))->toMatchArray(['state' => 'stopped', 'post' => null])
        ->and($activity['notification_levels'])->toHaveCount(1)
        ->and($activity['notification_levels'][0])->toMatchArray(['level' => 'none', 'community' => $f['community']->cuid, 'space' => $space->cuid])
        ->and(json_encode([$activity['notification_follows'], $activity['notification_levels']]))->not->toContain($other->username)->not->toContain($other->name)->not->toContain('Body written by the other member')
        ->and($files['README.txt'])->toContain('the threads that you follow or muted');
});

test('the export lists every member tag of the member, of both visibilities, and no other person (#1389)', function () {
    $f = userExportFixture();
    $shown = MemberTag::factory()->forMembers()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Founder', 'color' => 'purple']);
    $hidden = MemberTag::factory()->forManagers()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Onboarded']);
    $foreign = MemberTag::factory()->forMembers()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Other only']);
    MemberTagAssignments::add($shown, $f['member']);
    MemberTagAssignments::add($hidden, $f['member']);
    MemberTagAssignments::add($shown, $f['other']);
    MemberTagAssignments::add($foreign, $f['other']);

    $files = runUserExport($f['member']);
    $memberships = json_decode($files['memberships.json'], true);
    $tags = collect($memberships['member_tags'])->keyBy('name');

    expect(array_keys($memberships))->toContain('member_tags')
        ->and(array_search('member_tags', array_keys($memberships), true))->toBe(array_search('access_groups', array_keys($memberships), true) + 1)
        ->and($tags->keys()->sort()->values()->all())->toBe(['Qxexport Founder', 'Qxexport Onboarded'])
        ->and($tags['Qxexport Onboarded']['visibility'])->toBe('managers')
        ->and($tags['Qxexport Founder']['visibility'])->toBe('members')
        ->and($tags['Qxexport Founder']['cuid'])->toBe($shown->cuid)
        ->and($tags['Qxexport Founder']['community'])->toBe($f['community']->cuid)
        ->and($tags['Qxexport Founder']['community_slug'])->toBe($f['community']->slug)
        ->and($tags['Qxexport Founder']['tagged_at'])->not->toBeNull()
        ->and(array_keys($tags['Qxexport Founder']))->toBe(['cuid', 'name', 'visibility', 'community', 'community_slug', 'tagged_at'])
        ->and(json_encode($memberships['member_tags']))->not->toContain($f['other']->username)->not->toContain($f['other']->cuid)->not->toContain('Other only')
        ->and($files['README.txt'])->toContain('the tags that the managers of a community put on you');
});

test('the export lists the invitations sent to the address, with their groups and tags by name, for an address with capitals too (#1390)', function () {
    $f = userExportFixture();
    $member = $f['member'];
    $member->forceFill(['email' => 'Member@Example.com'])->save();
    $group = AccessGroup::query()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Paid']);
    $hidden = MemberTag::factory()->forManagers()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Onboarded']);
    $invitation = $f['community']->communityInvitations()->sole();
    InvitationGrants::attach($invitation, [$group], [$hidden]);
    $f['community']->communityInvitations()->create(['email' => 'someone-else@example.com', 'role' => 'member']);

    $files = runUserExport($member);
    $invitations = json_decode($files['memberships.json'], true)['invitations'];

    expect($invitations)->toHaveCount(1)
        ->and($invitations[0]['email'])->toBe('member@example.com')
        ->and($invitations[0]['access_groups'])->toBe([['cuid' => $group->cuid, 'name' => 'Qxexport Paid']])
        ->and($invitations[0]['member_tags'])->toBe([['cuid' => $hidden->cuid, 'name' => 'Qxexport Onboarded']])
        ->and($invitations[0]['hidden_from_member_list'])->toBeFalse()
        ->and($files['README.txt'])->toContain('the invitations sent to your email address (with the access groups and the member tags that each gives when you join, whether it hides you from the member lists when you join, and whether our mail provider reported that the invitation email could not be delivered)');
});

test('the export says when an invitation or a row of an import carries the choice to hide the member (#1396)', function () {
    $f = userExportFixture();
    $f['community']->communityInvitations()->sole()->forceFill(['hidden_from_member_list' => true])->save();
    $import = InvitationImport::factory()->done()->create(['community_id' => $f['community']->id, 'user_id' => $f['other']->id]);
    InvitationImportRow::factory()->outcome(KnowiiInvitationImportOutcome::Sent)->create(['invitation_import_id' => $import->id, 'row_number' => 2, 'email' => 'member@example.com', 'hidden_from_member_list' => true]);

    $memberships = json_decode(runUserExport($f['member'])['memberships.json'], true);

    expect($memberships['invitations'][0]['hidden_from_member_list'])->toBeTrue()
        ->and($memberships['invitation_import_rows'][0]['hidden_from_member_list'])->toBeTrue();
});

test('the export lists the rows of the imports of invitations with the address of the member, in any case, and nothing of another person (#1390)', function () {
    $f = userExportFixture();
    $f['member']->forceFill(['email' => 'Member@Example.com'])->save();
    $import = InvitationImport::factory()->done()->create(['community_id' => $f['community']->id, 'user_id' => $f['other']->id]);
    InvitationImportRow::factory()->outcome(KnowiiInvitationImportOutcome::Sent)->create(['invitation_import_id' => $import->id, 'row_number' => 2, 'email' => 'member@example.com', 'sent_at' => now()]);
    InvitationImportRow::factory()->create(['invitation_import_id' => $import->id, 'row_number' => 3, 'email' => 'someone-else@example.com']);

    $files = runUserExport($f['member']);
    $memberships = json_decode($files['memberships.json'], true);
    $keys = array_keys($memberships);
    $rows = $memberships['invitation_import_rows'];

    expect(array_search('invitation_import_rows', $keys, true))->toBe(array_search('invitations_sent', $keys, true) + 1)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['email'])->toBe('member@example.com')
        ->and($rows[0]['outcome'])->toBe('sent')
        ->and($rows[0]['community'])->toBe($f['community']->cuid)
        ->and(array_keys($rows[0]))->toBe(['community', 'community_slug', 'email', 'hidden_from_member_list', 'outcome', 'reason', 'created_at', 'sent_at'])
        ->and(json_encode($rows))->not->toContain('someone-else')->not->toContain($f['other']->cuid)
        ->and($files['README.txt'])->toContain('the rows of the imports of invitations from a file with your address');
});

test('the export lists the invitation emails that the account sent, with the community and the time, and none of another account (#1390)', function () {
    $f = userExportFixture();
    DB::table('invitation_mails')->insert([
        ['community_id' => $f['community']->id, 'user_id' => $f['member']->id, 'created_at' => '2026-11-18 10:00:00'],
        // The community is gone: the row stays for the cap of the account
        ['community_id' => null, 'user_id' => $f['member']->id, 'created_at' => '2026-11-18 11:00:00'],
        ['community_id' => $f['community']->id, 'user_id' => $f['other']->id, 'created_at' => '2026-11-18 12:00:00'],
    ]);

    $files = runUserExport($f['member']);
    $activity = json_decode($files['activity.json'], true);

    expect($activity['invitation_mails'])->toBe([
        ['community' => $f['community']->cuid, 'created_at' => '2026-11-18T10:00:00+00:00'],
        ['community' => null, 'created_at' => '2026-11-18T11:00:00+00:00'],
    ])
        ->and($files['README.txt'])->toContain('your sessions, the invitation emails that you sent in the last days (the community and the time), and the record of each email that we sent you');
});

test('the export lists the joins of the member through an invite link, with the name of the link, after the join blocks, and never its token (#1391)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    $f = userExportFixture();
    $link = InviteLink::factory()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Course buyers']);
    $foreign = InviteLink::factory()->create(['community_id' => $f['community']->id, 'name' => 'Qxexport Other link']);
    InviteLinkUse::query()->create(['invite_link_id' => $link->id, 'user_id' => $f['member']->id]);
    InviteLinkUse::query()->create(['invite_link_id' => $foreign->id, 'user_id' => $f['other']->id]);

    $files = runUserExport($f['member']);
    $memberships = json_decode($files['memberships.json'], true);
    $keys = array_keys($memberships);

    expect(array_search('invite_link_uses', $keys, true))->toBe(array_search('ownership_offers', $keys, true) + 1)
        ->and($memberships['invite_link_uses'])->toBe([[
            'community' => $f['community']->cuid,
            'community_slug' => $f['community']->slug,
            'invite_link' => $link->cuid,
            'invite_link_name' => 'Qxexport Course buyers',
            'joined_at' => '2026-11-23T10:00:00+00:00',
        ]])
        ->and(implode("\n", $files))->not->toContain($link->token)->not->toContain($link->token_hash)->not->toContain('Qxexport Other link')
        ->and($files['README.txt'])->toContain('the invite links through which you joined a community');
});

test('the export holds the state of the "Getting started" card of each community, and the community export does not (#1398)', function () {
    $f = userExportFixture();
    DB::table('community_members')->where('user_id', $f['member']->id)->update(['getting_started' => 'hidden']);

    $files = runUserExport($f['member']);

    expect(json_decode($files['memberships.json'], true)['memberships'][0]['getting_started'])->toBe('hidden')
        ->and($files['README.txt'])->toContain('the state of your "Getting started" card in each (`getting_started`: open, hidden by you, or done; empty without a card)');

    expect(Artisan::call('communities:export', ['slug' => $f['community']->slug]))->toBe(0);
    $zip = new ZipArchive;
    expect($zip->open(trim(Artisan::output())))->toBeTrue()->and($zip->numFiles)->toBeGreaterThan(1);
    for ($index = 0; $index < $zip->numFiles; $index++) {
        expect((string) $zip->getFromIndex($index))->not->toContain('getting_started');
    }
    $zip->close();
});

test('the export of an administrator lists the plans that they gave or ended, without what another administrator wrote (#1910)', function () {
    $f = userExportFixture();
    plansConfigured();
    config()->set('communities.reserved_names_owners', [$f['member']->email, $f['other']->email]);
    CarbonImmutable::setTestNow('2027-03-01 10:00:00');
    $given = app(GivesCommunityPlans::class)->give($f['member'], $f['community'], ['plan' => 'oak', 'reason' => 'Mine to give', 'until' => '2027-06-30']);
    $ended = app(GivesCommunityPlans::class)->give($f['other'], $f['community'], ['plan' => 'birch', 'reason' => 'Written by the other']);
    app(GivesCommunityPlans::class)->give($f['other'], $f['community'], ['plan' => 'forest', 'reason' => 'Only of the other']);
    app(EndsCommunityPlans::class)->end($f['other'], $given, ['reason' => 'Ended by the other']);
    app(EndsCommunityPlans::class)->end($f['member'], $ended, ['reason' => 'Mine to end']);

    $files = runUserExport($f['member']);
    $place = ['community' => $f['community']->cuid, 'community_slug' => $f['community']->slug];
    expect(json_decode($files['activity.json'], true)['plans_given_or_ended'])->toBe([
        ['cuid' => $given->cuid, ...$place, 'plan' => 'oak', 'starts_on' => '2027-03-01', 'ends_on' => '2027-06-30', 'given_by_you' => true, 'reason' => 'Mine to give', 'ended_by_you' => false, 'ended_at' => null, 'end_reason' => null],
        ['cuid' => $ended->cuid, ...$place, 'plan' => 'birch', 'starts_on' => '2027-03-01', 'ends_on' => null, 'given_by_you' => false, 'reason' => null, 'ended_by_you' => true, 'ended_at' => '2027-03-01T10:00:00+00:00', 'end_reason' => 'Mine to end'],
    ])
        ->and($files['README.txt'])->toContain('the plans that you gave to a community or ended as an administrator of this site');
});

test('the export of a person who never gave a plan has no word about one, also on an instance with plans (#1910)', function () {
    $f = userExportFixture();
    plansConfigured();
    app(GivesCommunityPlans::class)->giveFromTheServer($f['community'], ['plan' => 'oak', 'reason' => 'From the server']);

    foreach (runUserExport($f['member']) as $name => $content) {
        expect(preg_match('/(?<![a-z0-9])plans?(?![a-z0-9])|_plan|plan_|\boak\b/i', $content))->toBe(0, $name);
    }
});

test('the export lists the recordings that the member said yes to, and none without one (#1939)', function () {
    $f = userExportFixture();
    foreach (runUserExport($f['member']) as $name => $content) {
        expect(str_contains($content, 'recording'))->toBeFalse($name);
    }

    $yes = Recording::factory()->create();
    $yes->people()->create(['community_id' => $yes->community_id, 'user_id' => $f['member']->id, 'agreed_at' => CarbonImmutable::parse('2027-01-12T18:00:05Z'), 'notice_version' => '1-30']);
    $yes->people()->create(['community_id' => $yes->community_id, 'user_id' => $f['other']->id, 'agreed_at' => now(), 'notice_version' => '1-30']);
    $notMine = Recording::factory()->create();
    $notMine->people()->create(['community_id' => $notMine->community_id, 'user_id' => $f['other']->id, 'agreed_at' => now(), 'notice_version' => '1-30']);

    // Somebody else is in the film of it (#1941)
    $film = Replay::factory()->of($yes->event)->film()->create(['recordings' => [$yes->cuid => 0]]);
    $film->people()->create(['user_id' => $f['other']->id]);

    $rows = json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'];
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['cuid' => $yes->cuid, 'event' => $yes->event->cuid, 'you_agreed_at' => '2027-01-12T18:00:05+00:00', 'notice_version' => '1-30', 'in_the_replay' => false, 'taken_out_at' => null, 'taken_out_by_the_team' => false]);
    $film->people()->create(['user_id' => $f['member']->id]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0]['in_the_replay'])->toBeTrue();
    // A newer one that is not published yet is another answer
    $film->update(['is_next' => true, 'published_at' => null]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0])->toMatchArray(['in_the_replay' => false, 'in_a_newer_replay' => true]);
    $film->update(['is_next' => false]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0])->toMatchArray(['in_the_replay' => true, 'in_a_newer_replay' => false]);
    // While it is made again, nobody is in it
    $film->update(['state' => KnowiiReplayState::Waiting, 'waiting_since' => now()]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0]['in_the_replay'])->toBeFalse();
    $film->update(['state' => KnowiiReplayState::Ready]);
    // A session that is not in the film. The second list knows the recording, and nothing of it is in the film
    foreach ([['another' => 0], [$yes->cuid => null]] as $list) {
        $film->update(['recordings' => $list]);
        expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0]['in_the_replay'])->toBeFalse();
    }
    // They went out of a film that the team keeps, or it is made again
    $film->update(['recordings' => [$yes->cuid => 0]]);
    $yes->people()->where('user_id', $f['member']->id)->update(['taken_out_at' => now(), 'taken_out_by_team' => true]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0])->toMatchArray(['in_the_replay' => false, 'taken_out_by_the_team' => true]);
    $yes->people()->update(['taken_out_at' => null]);
    $film->update(['state' => 'waiting', 'disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null]);
    expect(json_decode(runUserExport($f['member'])['activity.json'], true)['recordings'][0]['in_the_replay'])->toBeFalse();
});

test('the export of an account needs two times the space of the images and of the avatar', function () {
    ['member' => $member, 'other' => $other] = userExportFixture();
    // The image of another person is not in the export
    Upload::query()->where('user_id', $member->id)->firstOrFail()->replicate()->forceFill(['cuid' => Str::random(24), 'user_id' => $other->id, 'size_bytes' => 4096])->save();
    // 12 bytes each
    $free = ExportRoom::STAYS_FREE_BYTES + 2 * 24 - 1;
    $this->partialMock(ExportRoom::class, function ($room) use (&$free): void {
        $room->shouldReceive('freeBytes')->andReturnUsing(function () use (&$free): int {
            return $free;
        });
    });

    $this->artisan('users:export', ['email' => $member->email])->expectsOutput(sprintf(ExportRoom::NO_ROOM, '1 KB', '1 GB'))->assertFailed();
    expect(Storage::disk('local')->allFiles('exports'))->toBe([]);
    $free++;
    $this->artisan('users:export', ['email' => $member->email])->assertSuccessful();
});

test('the space for an export is the one of the disk where it works', function () {
    // Another file system, on each Linux
    $folder = '/dev/shm/knowii-export-room-'.Str::random(8);
    mkdir($folder);
    config()->set('filesystems.disks.local.root', $folder);
    Storage::forgetDisk('local');
    try {
        $free = (int) app(ExportRoom::class)->freeBytes();
        $here = (int) disk_free_space($folder);
        $root = (int) disk_free_space('/');
    } finally {
        rmdir($folder);
    }

    expect($free)->toBeGreaterThan(0)->and(abs($free - $here))->toBeLessThan(abs($free - $root));
})->skip(fn (): bool => ! is_dir('/dev/shm') || stat('/dev/shm')['dev'] === stat('/')['dev'], 'needs a second file system');

test('an export starts when the disk does not say its free space', function () {
    ['member' => $member] = userExportFixture();
    $this->partialMock(ExportRoom::class, fn ($room) => $room->shouldReceive('freeBytes')->andReturn(null));

    $this->artisan('users:export', ['email' => $member->email])->assertSuccessful();
});
