<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Space;
use App\Models\SpaceGroup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

// A space without a space group in the request (#1575): the first space of a community takes one request

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class]);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
});

function spaceWithoutGroup(array $overrides = []): array
{
    return ['name' => 'General', 'type' => 'discussion', 'visibility' => 'members', 'posting_policy' => 'members', ...$overrides];
}

test('the first space of a community makes the first space group', function () {
    $answer = $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), spaceWithoutGroup())
        ->assertCreated()
        ->assertJsonPath('data.slug', 'general');

    $group = $this->community->spaceGroups()->sole();
    expect($group->name)->toBe('Spaces')
        ->and($group->position)->toBe(0)
        ->and($answer->json('data.space_group_cuid'))->toBe($group->cuid);

    // The space and its group are one change of the navigation
    Event::assertDispatchedTimes(SpaceTreeChanged::class, 1);
});

test('the space goes to the end of the first group of the navigation when there is one', function () {
    $second = SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 2]);
    $first = SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 1]);
    Space::factory()->inGroup($first)->create(['position' => 4]);

    $space = app(CreatesSpaces::class)->create($this->c['admin'], $this->community, spaceWithoutGroup());

    expect($space->space_group_id)->toBe($first->id)
        ->and($space->position)->toBe(5)
        ->and($second->spaces()->count())->toBe(0)
        ->and($this->community->spaceGroups()->count())->toBe(2);
});

test('two first spaces at once make one group: the community is locked before its groups are read', function () {
    $outside = DB::transactionLevel();
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps, $outside) {
        $sql = strtolower($query->sql);
        $where = DB::transactionLevel() > $outside ? '' : ' outside';
        if (preg_match('/from "communities" where .* for no key update$/', $sql) === 1) {
            $steps[] = 'lock the community'.$where;
        } elseif (preg_match('/^select \* from "space_groups"/', $sql) === 1) {
            $steps[] = 'read the groups'.$where;
        } elseif (preg_match('/^insert into "(space_groups|spaces)"/', $sql, $found) === 1) {
            $steps[] = 'write '.$found[1].$where;
        }
    });

    app(CreatesSpaces::class)->create($this->c['owner'], $this->community, spaceWithoutGroup());

    expect(array_slice($steps, 0, 4))->toBe(['lock the community', 'read the groups', 'write space_groups', 'write spaces']);
});

test('a refused space leaves no group behind', function (array $overrides) {
    try {
        app(CreatesSpaces::class)->create($this->c['owner'], $this->community, spaceWithoutGroup($overrides));
        $this->fail('The space was created');
    } catch (ValidationException) {
        expect($this->community->spaceGroups()->count())->toBe(0)
            ->and($this->community->spaces()->count())->toBe(0);
    }
})->with([
    'no name' => [['name' => '']],
    'an unknown type' => [['type' => 'forum']],
    'comments in a chat' => [['type' => 'chat', 'comments_enabled' => true]],
]);

test('a space for access groups names its space group: the groups of that space group open it (ADR 0041)', function () {
    SpaceGroup::factory()->create(['community_id' => $this->community->id]);

    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), spaceWithoutGroup(['visibility' => 'groups']))
        ->assertStatus(400)
        ->assertJsonPath('errors.space_group_cuid.0', 'Choose the space group of a space for access groups');

    expect($this->community->spaces()->count())->toBe(0);
});

test('an empty or an unknown space group is refused, never replaced', function (?string $group) {
    SpaceGroup::factory()->create(['community_id' => $this->community->id]);

    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), spaceWithoutGroup(['space_group_cuid' => $group]))
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['space_group_cuid']]);

    expect($this->community->spaces()->count())->toBe(0);
})->with(['null' => [null], 'empty' => [''], 'unknown' => ['nogroup']]);

test('a change of a space without a space group leaves it where it is', function () {
    SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 0]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 1]);
    $space = Space::factory()->inGroup($group)->create();

    app(UpdatesSpaces::class)->update($this->c['owner'], $space, ['name' => 'Renamed', 'visibility' => 'members']);

    expect($space->fresh()->space_group_id)->toBe($group->id);
});

test('a person who cannot manage the spaces makes no group', function (string $role) {
    try {
        app(CreatesSpaces::class)->create($this->c[$role], $this->community, spaceWithoutGroup());
        $this->fail('The space was created');
    } catch (AuthorizationException) {
        expect($this->community->spaceGroups()->count())->toBe(0);
    }
})->with(['moderator', 'member', 'outsider']);

test('the limit of spaces holds without a space group', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $row = Space::factory()->inGroup($group)->create()->getAttributes();
    unset($row['id']);
    foreach (array_chunk(range(2, Constants::MAX_SPACES_PER_COMMUNITY), 100) as $numbers) {
        Space::query()->insert(array_map(static fn (int $number): array => [...$row, 'cuid' => 'space'.$number, 'slug' => 'space-'.$number], $numbers));
    }

    $this->actingAs($this->c['owner'])
        ->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACES, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), spaceWithoutGroup())
        ->assertStatus(422)
        ->assertJsonPath('category', 'business');
    expect($this->community->spaces()->count())->toBe(Constants::MAX_SPACES_PER_COMMUNITY);
});
