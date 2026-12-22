<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ItemDeleteRights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * `can_delete` of the messages of a page (#1394, slice R5 of the reports design): the answer of ChatMessagePolicy::delete,
 * for a whole page with a fixed number of queries.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Chat, 'visibility' => KnowiiSpaceVisibility::Public]);
});

test('can_delete is the answer of the policy, for each reader and each author', function (bool $deleteContent) {
    $this->c['community']->update(['moderator_permissions' => [...$this->c['community']->moderatorPermissions(), 'delete_content' => $deleteContent]]);
    // Two people of each role: nobody deletes the message of a person of the same rank
    foreach (['admin' => KnowiiCommunityMemberRole::Admin, 'moderator' => KnowiiCommunityMemberRole::Moderator, 'member' => KnowiiCommunityMemberRole::Member] as $name => $role) {
        $second = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($second, ['role' => $role]);
        $this->c['second '.$name] = $second;
    }
    $people = array_filter($this->c, static fn ($person): bool => $person instanceof User);
    $messages = [];
    foreach ($people as $name => $author) {
        $messages[$name] = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $author->id]);
    }
    $messages['a deleted account'] = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => null]);
    $messages['a marker'] = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->c['member']->id, 'deleted_at' => now()]);

    foreach ($people as $name => $reader) {
        $reader = User::query()->findOrFail($reader->id);
        $page = ChatMessage::query()->whereIn('id', array_map(static fn (ChatMessage $message): int => $message->id, $messages))->get();
        ItemDeleteRights::attach($reader, $page);
        foreach ($messages as $author => $message) {
            expect($page->firstWhere('id', $message->id)?->canDelete)
                ->toBe(Gate::forUser($reader)->allows('delete', ChatMessage::query()->findOrFail($message->id)), $name.' on the message of '.$author);
        }
    }
})->with(['the moderators delete content' => true, 'the moderators do not' => false]);

test('a direct message: its author only, never the team', function () {
    $conversation = Conversation::query()->create(['community_id' => $this->c['community']->id, 'created_by' => $this->c['member']->id]);
    $conversation->participants()->attach([$this->c['member']->id, $this->c['owner']->id]);
    ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $this->c['community']->id, 'author_id' => $this->c['member']->id]);
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_CONVERSATION => $conversation->cuid]);

    $this->actingAs($this->c['member'])->getJson($path)->assertOk()->assertJsonPath('data.0.can_delete', true);
    $this->actingAs($this->c['owner'])->getJson($path)->assertOk()->assertJsonPath('data.0.can_delete', false);
});

test('every answer with a message of a chat space holds can_delete', function () {
    $message = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->c['member']->id]);
    ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->c['admin']->id, 'parent_id' => $message->id]);
    $path = fn (string $route, array $more = []) => ApiRoutes::path($route, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ...$more]);
    $one = [ApiRoutes::PARAM_MESSAGE => $message->cuid];
    $this->actingAs($this->c['moderator']);

    $this->getJson($path(ApiRoutes::COMMUNITY_SPACE_MESSAGES))->assertOk()->assertJsonPath('data.0.can_delete', true);
    $this->getJson($path(ApiRoutes::COMMUNITY_SPACE_MESSAGE, $one))->assertOk()->assertJsonPath('data.can_delete', true);
    $this->getJson($path(ApiRoutes::COMMUNITY_SPACE_MESSAGE_THREAD, $one))->assertOk()
        ->assertJsonPath('data.message.can_delete', true)
        ->assertJsonPath('data.replies.0.can_delete', false);
    $this->postJson($path(ApiRoutes::COMMUNITY_SPACE_MESSAGES), ['body' => 'Mine'])->assertCreated()->assertJsonPath('data.can_delete', true);
});

test('the number of queries is the same for 2 and for 20 authors', function () {
    $count = function (int $authors): int {
        $messages = ChatMessage::factory()->inSpace($this->space)->count($authors)->create(['author_id' => fn () => User::factory()]);
        $page = ChatMessage::query()->whereIn('id', $messages->pluck('id'))->get();
        $reader = User::query()->findOrFail($this->c['moderator']->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        ItemDeleteRights::attach($reader, $page);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($count(20))->toBe($count(2));
});
