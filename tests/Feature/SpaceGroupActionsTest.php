<?php

use App\Constants;
use App\Contracts\SpaceGroups\CreatesSpaceGroups;
use App\Contracts\SpaceGroups\DeletesSpaceGroups;
use App\Contracts\SpaceGroups\ReordersSpaceGroups;
use App\Contracts\SpaceGroups\UpdatesSpaceGroups;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class]);
    $this->c = communityWithMembers();
});

test('owners and admins create space groups at the end of the navigation', function (string $role) {
    $creator = app(CreatesSpaceGroups::class);

    $first = $creator->create($this->c[$role], $this->c['community'], ['name' => 'Start Here']);
    $second = $creator->create($this->c[$role], $this->c['community'], ['name' => '  Learn  ']);

    expect($first->position)->toBe(0)
        ->and($second->position)->toBe(1)
        ->and($second->name)->toBe('Learn')
        ->and($this->c['community']->spaceGroups()->pluck('name')->all())->toBe(['Start Here', 'Learn']);

    Event::assertDispatched(SpaceTreeChanged::class, fn (SpaceTreeChanged $event) => $event->communityCuid === $this->c['community']->cuid);
})->with(['owner', 'admin']);

test('moderators, members and outsiders cannot create space groups', function (string $role) {
    app(CreatesSpaceGroups::class)->create($this->c[$role], $this->c['community'], ['name' => 'Start Here']);
})->with(['moderator', 'member', 'outsider'])->throws(AuthorizationException::class);

test('a space group needs a valid name', function (string $name) {
    app(CreatesSpaceGroups::class)->create($this->c['owner'], $this->c['community'], ['name' => $name]);
})->with([
    'too short' => 'a',
    'too long' => str_repeat('a', Constants::MAX_LENGTH_SPACE_GROUP_NAME + 1),
])->throws(ValidationException::class);

test('a community has a limited number of space groups', function () {
    SpaceGroup::factory()->count(Constants::MAX_SPACE_GROUPS_PER_COMMUNITY)->create(['community_id' => $this->c['community']->id]);

    app(CreatesSpaceGroups::class)->create($this->c['owner'], $this->c['community'], ['name' => 'One too many']);
})->throws(BusinessException::class);

test('admins rename space groups', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id, 'name' => 'Old']);

    app(UpdatesSpaceGroups::class)->update($this->c['admin'], $group, ['name' => 'New']);

    expect($group->fresh()->name)->toBe('New');
});

test('members cannot rename space groups', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);

    app(UpdatesSpaceGroups::class)->update($this->c['member'], $group, ['name' => 'New']);
})->throws(AuthorizationException::class);

test('an empty space group can be deleted', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);

    app(DeletesSpaceGroups::class)->delete($this->c['owner'], $group);

    expect($group->fresh())->toBeNull();
});

test('a space group with spaces cannot be deleted', function () {
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    Space::factory()->inGroup($group)->create();

    app(DeletesSpaceGroups::class)->delete($this->c['owner'], $group);
})->throws(BusinessException::class);

test('a space that comes at the same moment stays, and its group too', function (string $how) {
    withoutTestTransaction(function () use ($how): void {
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id]);
        [$group, $other] = SpaceGroup::factory()->count(2)->create(['community_id' => $community->id])->all();
        $space = $how === 'new' ? null : Space::factory()->inGroup($other)->create();

        $answer = changesAtTheSameMoment(
            static fn () => $space === null
                ? app(CreatesSpaces::class)->create($owner, $community, ['name' => 'Shop', 'type' => KnowiiSpaceType::Link->value, 'url' => 'https://example.com/shop', 'visibility' => KnowiiSpaceVisibility::Members->value, 'space_group_cuid' => $group->cuid])
                : app(UpdatesSpaces::class)->update($owner, $space, ['space_group_cuid' => $group->cuid]),
            static function () use ($owner, $group): string {
                try {
                    app(DeletesSpaceGroups::class)->delete($owner->fresh(), SpaceGroup::query()->findOrFail($group->id));
                } catch (BusinessException $e) {
                    return $e->getMessage();
                }

                return 'deleted';
            },
            '/from "communities" .* for no key update$/',
        );

        expect($answer)->toBe('Move or delete the spaces of this group before you delete it')->and($group->spaces()->count())->toBe(1);
    });
})->with(['new', 'moved']);

test('a space that moves into a group while it is deleted stays in its own group, and the group is an error of the field', function () {
    withoutTestTransaction(function (): void {
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id]);
        [$group, $own] = SpaceGroup::factory()->count(2)->create(['community_id' => $community->id])->all();
        $space = Space::factory()->inGroup($own)->create();

        $answer = changesAtTheSameMoment(
            static fn () => app(DeletesSpaceGroups::class)->delete($owner, $group),
            static function () use ($owner, $space, $group): string {
                try {
                    app(UpdatesSpaces::class)->update($owner->fresh(), Space::query()->findOrFail($space->id), ['space_group_cuid' => $group->cuid]);
                } catch (ValidationException $e) {
                    return (string) json_encode($e->errors());
                }

                return 'moved';
            },
            '/from "communities" .* for no key update$/',
        );

        expect($answer)->toBe('{"space_group_cuid":["The space group does not exist in this community"]}')->and($space->refresh()->space_group_id)->toBe($own->id);
    });
});

test('space groups are reordered', function () {
    [$a, $b, $c] = collect(['A', 'B', 'C'])->map(fn (string $name, int $position) => SpaceGroup::factory()->create([
        'community_id' => $this->c['community']->id, 'name' => $name, 'position' => $position,
    ]))->all();

    $result = app(ReordersSpaceGroups::class)->reorder($this->c['admin'], $this->c['community'], [
        'space_group_cuids' => [$c->cuid, $a->cuid, $b->cuid],
    ]);

    expect($result->pluck('name')->all())->toBe(['C', 'A', 'B'])
        ->and($this->c['community']->spaceGroups()->pluck('name')->all())->toBe(['C', 'A', 'B']);
});

test('a reorder must list every space group of the community once', function (callable $cuids) {
    $groups = SpaceGroup::factory()->count(2)->create(['community_id' => $this->c['community']->id]);
    $other = SpaceGroup::factory()->create();

    app(ReordersSpaceGroups::class)->reorder($this->c['owner'], $this->c['community'], ['space_group_cuids' => $cuids($groups, $other)]);
})->with([
    // A callable parameter gets the closure itself: each one gives the list of the case
    'missing one' => [fn ($groups) => [$groups[0]->cuid]],
    'duplicate' => [fn ($groups) => [$groups[0]->cuid, $groups[0]->cuid]],
    'from another community' => [fn ($groups, $other) => [$groups[0]->cuid, $other->cuid]],
])->throws(ValidationException::class);
