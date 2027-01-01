<?php

use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\AccessGroupMember;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\OwnershipOffer;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\Report;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\Upload;
use App\Models\User;
use App\Support\Films\FilmMessages;
use App\Support\Films\ReplayRequests;
use App\Support\Rooms\OwnRecordings;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Route;

/*
 * Each list that a page or the API has holds rows of several spaces and of several communities. What a row needs is loaded for all of them
 * together: outside of production, a relation that is loaded one by one is an error. The test walks the routes, so a new list is in it.
 */

beforeEach(function () {
    EventFacade::fake([SpaceTreeChanged::class]);
    $this->owner = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $this->member = User::factory()->withUserProfile()->withPersonalCommunity()->create();
    $this->spaces = [];
    $line = static fn (User $to, KnowiiNotificationKind $kind, array $about) => Notification::factory()->create(['user_id' => $to->id, 'kind' => $kind, 'comment_id' => null, ...$about]);

    foreach (range(1, 2) as $_) {
        $community = Community::factory()->create(['owner_id' => $this->owner->id]);
        $community->users()->attach($this->member, ['role' => KnowiiCommunityMemberRole::Member]);
        $answered = OwnershipOffer::query()->create(['community_id' => $community->id, 'owner_id' => $this->owner->id, 'user_id' => $this->member->id, 'ends_at' => now(), 'told_at' => now()]);
        $line($this->member, KnowiiNotificationKind::OwnershipReceived, ['community_id' => $community->id, 'ownership_offer_id' => $answered->id]);
        foreach (range(1, 2) as $_) {
            $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
            $space = static fn (KnowiiSpaceType $type): Space => Space::factory()->inGroup($group)->create(['type' => $type]);
            $of = static fn (object $item): array => ['community_id' => $item->community_id, 'space_id' => $item->space_id];

            $post = Post::factory()->inSpace($space(KnowiiSpaceType::Discussion))->create(['author_id' => $this->member->id]);
            $page = Page::factory()->inSpace($space(KnowiiSpaceType::Course))->create(['author_id' => $this->owner->id]);
            $message = ChatMessage::factory()->inSpace($space(KnowiiSpaceType::Chat))->create(['author_id' => $this->owner->id]);
            $resource = CommunityResource::factory()->create(['space_id' => $space(KnowiiSpaceType::Resources)->id]);
            $events = $space(KnowiiSpaceType::Events);
            $next = Event::factory()->inSpace($events)->hostedBy($this->owner)->create();
            $filmed = Event::factory()->inSpace($events)->hostedBy($this->owner)->past()->create();
            $recorded = Event::factory()->inSpace($events)->hostedBy($this->member)->past()->create();
            foreach ([$next, $filmed] as $event) {
                EventAnswer::factory()->to($event)->of($this->member)->yes()->create();
            }

            $program = Program::factory()->published()->create(['community_id' => $community->id]);
            $program->enrolments()->create(['user_id' => $this->member->id, 'community_id' => $community->id, 'started_at' => now(), 'last_activity_at' => now()]);
            $stage = ProgramStage::factory()->ofProgram($program)->create();
            ProgramStep::factory()->inStage($stage)->toPage($page)->create();
            ProgramStep::factory()->inStage($stage)->to(KnowiiProgramStepKind::Event, $next)->create(['position' => 1]);

            $case = ModerationCase::factory()->onPost($post)->create();
            Report::factory()->on($case)->by($this->member)->create();

            foreach ([$this->owner, $this->member] as $reader) {
                Notification::factory()->forComment(Comment::factory()->onPost($post)->create(), $reader)->create();
                foreach ([[KnowiiNotificationKind::EventComment, Comment::factory()->onEvent($next)->create()], [KnowiiNotificationKind::LessonComment, Comment::factory()->onPage($page)->create()]] as [$kind, $comment]) {
                    $line($reader, $kind, ['comment_id' => $comment->id, ...$of($comment->event ?? $comment->page)]);
                }
                $line($reader, KnowiiNotificationKind::SpacePost, ['post_id' => $post->id, ...$of($post)]);
                $line($reader, KnowiiNotificationKind::SpaceChat, ['chat_message_id' => $message->id, ...$of($message)]);
                $line($reader, KnowiiNotificationKind::LessonNew, ['page_id' => $page->id, ...$of($page)]);
                $line($reader, KnowiiNotificationKind::EventNew, ['event_id' => $next->id, ...$of($next)]);
                $film = $reader->is($this->owner) ? $filmed : $recorded;
                Replay::factory()->of($film)->film()->unpublished()->create();
                $line($reader, KnowiiNotificationKind::EventRecording, ['event_id' => $film->id, ...$of($film)]);
            }
            $line($this->owner, KnowiiNotificationKind::ReportNew, ['moderation_case_id' => $case->id, 'community_id' => $community->id]);
            array_push($this->spaces, $post->space, $page->space, $message->space, $resource->space, $events);
        }
    }
});

/**
 * The addresses of every GET route that names nothing, or a community, or a space of it
 *
 * @param  list<Space>  $spaces
 * @return list<string>
 */
function addressesOfLists(array $spaces): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        // The signed addresses, the tools of a developer and the health of the server are no lists
        if (! in_array('GET', $route->methods(), true) || array_diff($route->parameterNames(), ['community', 'space', 'communitySlug', 'spaceSlug']) !== [] || preg_match('#^(_|docs/|up$|mail/|auth/)#', $route->uri()) === 1) {
            continue;
        }
        foreach ($spaces as $space) {
            $found[] = '/'.ltrim(strtr($route->uri(), [
                '{community}' => $space->community->cuid, '{space}' => $space->cuid, '{communitySlug}' => $space->community->slug, '{spaceSlug}' => $space->slug,
            ]), '/');
        }
    }

    return array_values(array_unique($found));
}

/**
 * The lists that answered with an error of the server to this reader, with the reason of each
 *
 * @param  list<string>  $addresses
 * @return array<string, string|null>
 */
function listsThatFail(array $addresses, ?User $reader): array
{
    $failed = [];
    foreach ($addresses as $address) {
        newBrowser();
        if ($reader !== null) {
            test()->actingAs($reader->fresh());
        }
        $answer = str_contains($address, '/search') ? test()->get($address.'?q=the&query=the') : test()->get($address);
        if ($answer->getStatusCode() >= 500) {
            $failed[$address] = $answer->exception?->getMessage();
        }
    }

    return $failed;
}

/**
 * In each of two communities, three events spaces that everybody reads and three that an access group of the member opens. Each has an event
 * with an open live room, an image in its chat, and a recording to which the member said yes, and a film for the member as the host. And a
 * replay that shows the member, one about which they told the host that they did not agree, and one that is gone
 *
 * @return list<Space>
 */
function spacesWithLiveRooms(User $owner, User $member): array
{
    $spaces = [];
    foreach (range(1, 2) as $_) {
        $community = Community::factory()->create(['owner_id' => $owner->id]);
        $community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
        $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Founders']);
        AccessGroupMember::query()->create(['access_group_id' => $group->id, 'user_id' => $member->id]);
        foreach ([...array_fill(0, 3, KnowiiSpaceVisibility::Public), ...array_fill(0, 3, KnowiiSpaceVisibility::Groups)] as $visibility) {
            $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Events, 'visibility' => $visibility]);
            if ($visibility === KnowiiSpaceVisibility::Groups) {
                $space->accessGroups()->attach($group);
            }
            $event = Event::factory()->inSpace($space)->hostedBy($owner)->withRoom()->create();
            $session = RoomSession::factory()->of($event)->create();
            $recording = Recording::factory()->ended()->create(['room_session_id' => $session->id]);
            RecordingPerson::query()->forceCreate(['community_id' => $community->id, 'recording_id' => $recording->id, 'user_id' => $member->id, 'agreed_at' => now(), 'notice_version' => 'v1', 'first_list' => 1, 'last_list' => 3]);
            $message = ChatMessage::factory()->inSessionOf($event)->create(['author_id' => $owner->id]);
            $draft = Event::factory()->inSpace($space)->hostedBy($owner)->draft()->create();
            foreach (['chat_message_id' => $message, 'event_id' => $draft] as $column => $item) {
                Upload::query()->create([
                    'community_id' => $community->id, 'user_id' => $owner->id, 'disk' => 'public', 'path' => "uploads/{$item->cuid}.webp", 'mime_type' => 'image/webp',
                    'width' => 10, 'height' => 10, 'size_bytes' => 1, 'stored_bytes' => 9000, 'alt' => 'A tree', 'sizes' => [],
                ])->usages()->create([$column => $item->id]);
            }
            Notification::factory()->create(['user_id' => $member->id, 'kind' => KnowiiNotificationKind::Mention, 'comment_id' => null, 'chat_message_id' => $message->id, 'community_id' => $community->id, 'space_id' => $space->id]);
            // A film of an event that the member hosts
            $filmed = Event::factory()->inSpace($space)->hostedBy($member)->past()->create();
            Replay::factory()->of($filmed)->film()->unpublished()->create();
            Notification::factory()->create(['user_id' => $member->id, 'kind' => KnowiiNotificationKind::EventRecording, 'comment_id' => null, 'event_id' => $filmed->id, 'community_id' => $community->id, 'space_id' => $space->id]);
            $replays = array_map(static fn (): Event => Event::factory()->inSpace($space)->hostedBy($owner)->past()->create(), range(1, 2));
            [$shown, $asked] = array_map(static fn (Event $one): Replay => Replay::factory()->of($one)->film()->create(['size_bytes' => 1]), $replays);
            $shown->people()->create(['user_id' => $member->id]);
            $asked->event->openReplayRequests()->create(['community_id' => $community->id, 'user_id' => $member->id, 'replay' => (string) ReplayRequests::about($asked), 'due_at' => now()->addDays(3)]);
            Notification::factory()->create(['user_id' => $owner->id, 'kind' => KnowiiNotificationKind::EventRecording, 'comment_id' => null, 'event_id' => $asked->event_id, 'community_id' => $community->id, 'space_id' => $space->id, 'dedupe_key' => FilmMessages::KEY_OF_REQUESTS.$asked->event_id]);
            Notification::factory()->create(['user_id' => $member->id, 'kind' => KnowiiNotificationKind::ReplayGone, 'comment_id' => null, 'event_id' => $shown->event_id, 'community_id' => $community->id]);
            $spaces[] = $space;
        }
    }

    return $spaces;
}

test('every list answers with rows of two communities and four spaces', function (string $reader) {
    // One space of each type: its community has a second one
    $addresses = addressesOfLists(array_slice($this->spaces, 0, 5));

    expect(listsThatFail($addresses, $this->{$reader}))->toBe([])->and(count($addresses))->toBeGreaterThan(100);
})->with(['owner', 'member']);

test('every list answers with rows of spaces that everybody reads and that an access group opens, with their live rooms', function (?string $reader) {
    roomsConfigured();
    $spaces = spacesWithLiveRooms($this->owner, $this->member);
    $since = now()->subDays(3)->toIso8601ZuluString();
    $addresses = [...addressesOfLists([$spaces[0], $spaces[3]]), '/api/v1/notifications?level=2', "/api/v1/communities/{$spaces[0]->community->cuid}/catch-up?since={$since}"];

    expect(listsThatFail($addresses, $reader === null ? null : $this->{$reader}))->toBe([]);
})->with(['owner', 'member', 'a visitor' => [null]]);

test('the lists of the live rooms hold rows of each of these spaces', function () {
    roomsConfigured();
    $spaces = spacesWithLiveRooms($this->owner, $this->member);
    $community = $spaces[0]->community;
    $count = function (?User $reader, string $address, string $rows): int {
        newBrowser();

        return count(($reader === null ? $this : $this->actingAs($reader->fresh()))->getJson($address)->assertOk()->json($rows));
    };

    expect($count(null, "/api/v1/communities/{$community->cuid}/events", 'data'))->toBe(3)
        ->and($count($this->member, "/api/v1/communities/{$community->cuid}/events", 'data'))->toBe(6)
        // The first page of the 12 yeses and the 12 replays about which they told the host
        ->and($count($this->member, '/api/v1/user/recordings', 'data'))->toBe(OwnRecordings::PER_PAGE)
        ->and($count($this->owner, "/api/v1/communities/{$community->cuid}/storage", 'data.largest_files'))->toBe(Constants::MAX_LARGEST_FILES);

    newBrowser();
    $this->actingAs($this->member->fresh())->get('/user/profile')->assertInertia(fn ($page) => $page->has('ownReplays', 12)->where('openReplayRequests', 12)->etc());
    newBrowser();
    $lines = $this->actingAs($this->owner->fresh())->getJson('/api/v1/notifications')->assertOk()->json('data');
    expect(count(array_filter($lines, static fn (array $line): bool => str_contains((string) $line['message'], 'did not agree'))))->toBe(12);
});

test('the lists of this test hold rows of each of its spaces', function () {
    foreach (['owner' => 4 * 9, 'member' => 4 * 8 + 2] as $reader => $count) {
        $this->actingAs($this->{$reader}->fresh());
        $lines = $this->getJson('/api/v1/notifications')->assertOk()->json('data');
        // A line whose item the person cannot read goes at a read: all of them stay
        expect(Notification::query()->where('user_id', $this->{$reader}->id)->count())->toBe($count)
            ->and(array_unique(array_column(array_column($lines, 'community'), 'cuid')))->toHaveCount(2);
    }
});
