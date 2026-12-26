<?php

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Page;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\PreviewAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * Who reads a free lesson (#1881, ADR 0086, design 3): `PagePolicy::preview` for one page, `PreviewAccess::readableBy` for the
 * database. The two say the same for every case, with a mark that is really stored.
 */

beforeEach(function () {
    freePreviewSetUp($this);
});

/**
 * Whether the policy and the database open this page as a free preview
 *
 * @return array{policy: bool, database: bool}
 */
function previewOpens(User $user, Page $page): array
{
    $reader = User::query()->findOrFail($user->id);
    $stored = Page::query()->findOrFail($page->id);

    return [
        'policy' => Gate::forUser($reader)->allows('preview', $stored),
        'database' => PreviewAccess::readableBy($reader, $stored->community)->where('pages.id', $page->id)->exists(),
    ];
}

test('a free lesson and a free page are open for each member, and each line of the rule is needed', function (string $case, bool $isOpen) {
    $page = $this->lesson;
    $reader = $this->c['member'];
    match ($case) {
        'a lesson' => null,
        'a page' => $page = $this->page,
        'a public community' => $this->community->update(['visibility' => KnowiiCommunityVisibility::Public]),
        'the owner' => $reader = $this->c['owner'],
        'a member of the access group' => $reader = $this->insider,
        'no mark' => $page = $this->closed,
        // The check of the database never lets this row in: it is dropped for the test
        'a section heading' => (function () use (&$page) {
            DB::statement('ALTER TABLE pages DROP CONSTRAINT pages_free_preview_check');
            $page = $this->section;
            DB::table('pages')->where('id', $page->id)->update(['free_preview' => true]);
        })(),
        'a space for the members' => $this->course->update(['visibility' => KnowiiSpaceVisibility::Members, 'show_locked' => false]),
        'a public space' => $this->course->update(['visibility' => KnowiiSpaceVisibility::Public, 'show_locked' => false]),
        'a personal community' => $this->community->update(['visibility' => KnowiiCommunityVisibility::Personal]),
        'a person outside' => $reader = $this->c['outsider'],
        default => DB::table('spaces')->where('id', $this->course->id)->update(['type' => $case, 'url' => $case === 'link' ? 'https://example.com' : null]),
    };

    expect(previewOpens($reader, $page))->toBe(['policy' => $isOpen, 'database' => $isOpen]);
})->with([
    ['a lesson', true], ['a page', true], ['a public community', true], ['the owner', true], ['a member of the access group', true],
    ['no mark', false], ['a section heading', false], ['a space for the members', false], ['a public space', false], ['a personal community', false], ['a person outside', false],
    ...array_map(static fn (KnowiiSpaceType $type): array => [$type->value, false], array_values(array_filter(KnowiiSpaceType::cases(), static fn (KnowiiSpaceType $type): bool => ! $type->holdsPages()))),
]);

test('a person reads a page through its space or through the mark, and nobody else reads it', function (string $role, bool $free, bool $closed) {
    $reader = match ($role) {
        'visitor' => null,
        'insider' => $this->insider->fresh(),
        default => $this->c[$role]->fresh(),
    };

    expect(Gate::forUser($reader)->allows('view', $this->lesson->fresh()))->toBe($free)
        ->and(Gate::forUser($reader)->allows('view', $this->closed->fresh()))->toBe($closed);
})->with([['owner', true, true], ['admin', true, true], ['insider', true, true], ['member', true, false], ['moderator', true, false], ['outsider', false, false], ['visitor', false, false]]);

test('the database keeps the mark away from a section heading', function () {
    expect(fn () => DB::transaction(fn () => DB::table('pages')->where('id', $this->section->id)->update(['free_preview' => true])))->toThrow(QueryException::class, 'pages_free_preview_check')
        ->and(fn () => DB::transaction(fn () => DB::table('pages')->where('id', $this->lesson->id)->update(['kind' => KnowiiPageKind::Section])))->toThrow(QueryException::class, 'pages_free_preview_check');
});

test('the list has the order of the navigation, then the one of each space', function () {
    // The second lesson goes before the first one, and the pages space before the course
    $this->second->update(['position' => 0]);
    $this->desk->update(['position' => 0]);
    $this->course->update(['position' => 1]);

    expect(PreviewAccess::readableBy($this->c['member'], $this->community)->pluck('pages.cuid')->all())->toBe([$this->page->cuid, $this->second->cuid, $this->lesson->cuid]);

    // The groups of spaces come first: a group before the one of the course
    $this->group->update(['position' => 1]);
    $first = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id, 'position' => 0]))
        ->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'position' => 9]);
    $lesson = Page::factory()->inSpace($first)->create(['free_preview' => true, 'position' => 9]);
    expect(PreviewAccess::readableBy($this->c['member'], $this->community)->value('pages.cuid'))->toBe($lesson->cuid);
});
