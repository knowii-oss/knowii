<?php

use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/*
 * Who reads a text (#1581): the sentence next to a field says what the policies decide. WARNING: the table of cases is the one
 * of readers.spec.ts, which asks the function that makes the sentence. A rule that changes on one side fails here or there.
 */

/**
 * @return array<string, array{text: string, community: array{0: string, 1: string}, space: array{0: string, 1: string}, says: string, reads: list<string>, free?: string, pass_mark?: int, answered?: bool, state?: string, host?: string, show_locked?: bool, groups_of?: string}>
 */
function rdtCases(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/readers.json'), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * One person for each reader of the table. A personal community has its owner only: the application lets nobody else in
 *
 * @return array{0: Community, 1: AccessGroup, 2: array<string, User|null>}
 */
function rdtPeople(string $visibility, string $joinPolicy): array
{
    $people = ['visitor' => null];
    foreach (['account', 'member', 'member with access', 'moderator without access', 'admin', 'owner'] as $name) {
        $people[$name] = User::factory()->withUserProfile()->create();
    }
    $community = Community::factory()->create([
        'owner_id' => $people['owner']->id,
        'visibility' => KnowiiCommunityVisibility::from($visibility),
        'join_policy' => KnowiiCommunityJoinPolicy::from($joinPolicy),
    ]);
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Staff']);

    if ($community->visibility !== KnowiiCommunityVisibility::Personal) {
        $community->users()->attach($people['member'], ['role' => KnowiiCommunityMemberRole::Member]);
        $community->users()->attach($people['member with access'], ['role' => KnowiiCommunityMemberRole::Member]);
        $community->users()->attach($people['moderator without access'], ['role' => KnowiiCommunityMemberRole::Moderator]);
        $community->users()->attach($people['admin'], ['role' => KnowiiCommunityMemberRole::Admin]);
        $group->members()->attach($people['member with access']);
    }

    return [$community, $group, $people];
}

/**
 * The model whose `view` decides who reads the text of the case
 *
 * @param  array<string, User|null>  $people
 */
function rdtItem(array $case, Space $space, array $people): Model
{
    $lesson = static function () use ($case, $space, $people): Page {
        $page = Page::factory()->inSpace($space)->create(['free_preview' => isset($case['free'])]);
        if (isset($case['pass_mark'])) {
            lessonQuiz($page, $case['pass_mark']);
        }
        // A result of a person who is not a member opens nothing
        foreach (($case['answered'] ?? false) ? ['account', 'member', 'member with access'] : [] as $name) {
            lessonQuizAnswered($page, $people[$name]);
        }

        return $page;
    };

    $event = static fn (): Event => Event::factory()->inSpace($space)->hostedBy($people[$case['host'] ?? 'owner'])->create([
        'state' => KnowiiEventState::from($case['state']),
    ]);

    return match ($case['text']) {
        'post' => Post::factory()->inSpace($space)->create(),
        'resource' => CommunityResource::factory()->create(['space_id' => $space->id]),
        // A message has no policy of its own for a read: the API asks its space
        'chat message' => ChatMessage::factory()->inSpace($space)->create()->space,
        'page' => $lesson(),
        'comment of a post' => Comment::factory()->onPost(Post::factory()->inSpace($space)->create())->create(),
        'comment of a resource' => Comment::factory()->create([
            'post_id' => null,
            'community_id' => $space->spaceGroup->community_id,
            'community_resource_id' => CommunityResource::factory()->create(['space_id' => $space->id])->id,
        ]),
        'comment of an event' => Comment::factory()->onEvent($event())->create(),
        'comment of a lesson', 'comment of a page' => Comment::factory()->onPage($lesson())->create(),
        'event' => $event(),
    };
}

test('the people of the table read the text, and nobody else', function (array $case) {
    [$community, $group, $people] = rdtPeople(...$case['community']);
    [$type, $visibility] = $case['space'];
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create([
        'type' => KnowiiSpaceType::from($type),
        'visibility' => KnowiiSpaceVisibility::from($visibility),
        'show_locked' => $case['show_locked'] ?? false,
    ]);
    if ($space->visibility === KnowiiSpaceVisibility::Groups) {
        (($case['groups_of'] ?? 'space') === 'space' ? $space : $space->spaceGroup)->accessGroups()->attach($group);
    }
    $item = rdtItem($case, $space, $people);

    // The person and the item as the database holds them now: a model keeps the relations that it read before
    $reads = array_keys(array_filter($people, static fn (?User $person): bool => Gate::forUser($person === null ? null : User::query()->findOrFail($person->id))
        ->allows('view', $item::query()->findOrFail($item->getKey()))));

    expect($reads)->toBe($case['reads'])
        // "and anyone can join" is true exactly for an open community
        ->and($case['says'] === 'members_and_open')->toBe($community->isOpen() && str_starts_with($case['says'], 'members'));
})->with(static fn (): array => array_map(static fn (array $case): array => [$case], rdtCases()));

test('the table has a case for each visibility of a community and of a space', function () {
    $pairs = collect(rdtCases())->where('text', 'post')->map(static fn (array $case): string => $case['community'][0].' '.$case['space'][1]);

    foreach (KnowiiCommunityVisibility::cases() as $community) {
        foreach (KnowiiSpaceVisibility::cases() as $space) {
            expect($pairs)->toContain($community->value.' '.$space->value);
        }
    }
});
