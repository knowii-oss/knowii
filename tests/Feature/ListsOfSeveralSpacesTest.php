<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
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
use App\Models\Replay;
use App\Models\Report;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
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

test('every list answers with rows of two communities and four spaces', function (string $reader) {
    // One space of each type: its community has a second one
    $addresses = addressesOfLists(array_slice($this->spaces, 0, 5));
    $failed = [];
    foreach ($addresses as $address) {
        $this->actingAs($this->{$reader}->fresh());
        $answer = str_contains($address, '/search') ? $this->get($address.'?q=the&query=the') : $this->get($address);
        if ($answer->getStatusCode() >= 500) {
            $failed[$address] = $answer->exception?->getMessage();
        }
    }

    expect($failed)->toBe([])->and(count($addresses))->toBeGreaterThan(100);
})->with(['owner', 'member']);

test('the lists of this test hold rows of each of its spaces', function () {
    foreach (['owner' => 4 * 9, 'member' => 4 * 8 + 2] as $reader => $count) {
        $this->actingAs($this->{$reader}->fresh());
        $lines = $this->getJson('/api/v1/notifications')->assertOk()->json('data');
        // A line whose item the person cannot read goes at a read: all of them stay
        expect(Notification::query()->where('user_id', $this->{$reader}->id)->count())->toBe($count)
            ->and(array_unique(array_column(array_column($lines, 'community'), 'cuid')))->toHaveCount(2);
    }
});
