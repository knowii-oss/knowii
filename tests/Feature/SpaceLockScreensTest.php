<?php

use App\Actions\Spaces\UpdateSpaceLockScreen;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Spaces\CreatesSpaces;
use App\Contracts\Spaces\UpdatesSpaceLockScreens;
use App\Contracts\Spaces\UpdatesSpaces;
use App\Contracts\Uploads\UploadsImages;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\SpaceLockScreen;
use App\Models\Upload;
use App\Models\User;
use App\Support\Markdown;
use App\Support\MarkdownUploads\StoredImage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * The lock screen of a space for access groups (#1421, ADR 0082, slice 1): what its managers write for the members without
 * access, and the switch that shows the space locked. What the members who see the space locked get is in LockedSpacesTest.
 */

beforeEach(function () {
    Event::fake([SpaceTreeChanged::class]);
    Storage::fake('public');
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    $this->paid = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Paid members']);
    $this->group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    // A course of the paid members; the moderator is one of them, the member is not
    $this->course = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Groups, 'name' => 'Advanced course']);
    $this->course->accessGroups()->attach($this->paid);
    $this->paid->members()->attach($this->c['moderator']);
    $this->membersSpace = Space::factory()->inGroup($this->group)->create(['visibility' => KnowiiSpaceVisibility::Members]);
});

/**
 * @param  array<string, mixed>  $input
 */
function lockScreenWrite(User $user, Space $space, array $input): SpaceLockScreen
{
    return app(UpdatesSpaceLockScreens::class)->update(User::query()->findOrFail($user->id), $space->fresh() ?? $space, $input);
}

function lockScreenImage(User $user, Community $community): Upload
{
    return app(UploadsImages::class)->upload($user, $community, [
        'file' => UploadedFile::fake()->image('offer.jpg', 40, 40),
        'alt' => 'The offer',
    ]);
}

/**
 * @return array<string, mixed>
 */
function lockScreenInput(array $changes = []): array
{
    return [
        'show_locked' => true,
        'title' => 'The advanced course',
        'body' => 'Six weeks of practice. See the [plan](https://example.com/plan).',
        'image_upload_cuid' => null,
        'image_alt' => null,
        'ways_in' => [
            ['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course'],
            ['name' => 'Join the yearly plan', 'text' => '', 'url' => 'http://example.com/yearly'],
        ],
        ...$changes,
    ];
}

function lockScreenErrors(callable $write): array
{
    try {
        $write();
    } catch (ValidationException $e) {
        return array_keys($e->errors());
    }

    return [];
}

test('the owner writes the lock screen and shows the space locked, in one write', function () {
    $lockScreen = lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());

    expect($lockScreen->title)->toBe('The advanced course')
        ->and($lockScreen->body)->toBe('Six weeks of practice. See the [plan](https://example.com/plan).')
        ->and($lockScreen->body_html)->toContain('<a rel="nofollow noopener noreferrer" target="_blank" href="https://example.com/plan">plan</a>')
        ->and($lockScreen->ways_in)->toBe([
            ['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course'],
            ['name' => 'Join the yearly plan', 'text' => '', 'url' => 'http://example.com/yearly'],
        ])
        ->and($lockScreen->space_id)->toBe($this->course->id)
        ->and($lockScreen->community_id)->toBe($this->c['community']->id)
        ->and($this->course->fresh()?->show_locked)->toBeTrue();
    Event::assertDispatched(SpaceTreeChanged::class, 1);

    // A second write replaces the same row
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['title' => null, 'body' => null, 'ways_in' => []]));
    $row = SpaceLockScreen::query()->where('space_id', $this->course->id)->sole();
    expect($row->title)->toBeNull()
        ->and($row->body)->toBeNull()
        ->and($row->body_html)->toBeNull()
        ->and($row->ways_in)->toBe([]);
    // The switch did not change: no second event
    Event::assertDispatched(SpaceTreeChanged::class, 1);
});

test('the people who manage spaces and read the space write the lock screen; the others are refused', function (string $role, bool $allowed) {
    $this->c['community']->update(['moderator_permissions' => [...$this->c['community']->moderatorPermissions(), 'manage_spaces' => true]]);
    if ($role === 'moderator outside the group') {
        $this->paid->members()->detach($this->c['moderator']);
        $role = 'moderator';
    }

    $write = fn () => lockScreenWrite($this->c[$role], $this->course, lockScreenInput());

    if ($allowed) {
        expect($write()->exists)->toBeTrue();
    } else {
        expect($write)->toThrow(AuthorizationException::class);
        expect(SpaceLockScreen::query()->count())->toBe(0)
            ->and($this->course->fresh()?->show_locked)->toBeFalse();
    }
})->with([
    'the owner' => ['owner', true],
    'an admin' => ['admin', true],
    'a moderator with the right, in the group' => ['moderator', true],
    'a moderator with the right, outside the group' => ['moderator outside the group', false],
    'a member' => ['member', false],
    'a person who is not a member' => ['outsider', false],
]);

test('a moderator without the right "manage spaces" does not write the lock screen, even inside the group', function () {
    expect(fn () => lockScreenWrite($this->c['moderator'], $this->course, lockScreenInput()))->toThrow(AuthorizationException::class);
});

test('the switch is refused on a space that is not for access groups, and the text is stored there as a draft', function () {
    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->membersSpace, lockScreenInput())))->toBe(['show_locked']);
    expect(SpaceLockScreen::query()->count())->toBe(0);

    $draft = lockScreenWrite($this->c['owner'], $this->membersSpace, lockScreenInput(['show_locked' => false]));
    expect($draft->title)->toBe('The advanced course')
        ->and($this->membersSpace->fresh()?->show_locked)->toBeFalse();
    Event::assertNotDispatched(SpaceTreeChanged::class);
});

test('the switch is refused in a personal community', function () {
    $owner = User::factory()->withUserProfile()->create();
    $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Personal]);
    $group = AccessGroup::query()->create(['community_id' => $community->id, 'name' => 'Me']);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['visibility' => KnowiiSpaceVisibility::Groups]);
    $space->accessGroups()->attach($group);

    expect(lockScreenErrors(fn () => lockScreenWrite($owner, $space, lockScreenInput())))->toBe(['show_locked']);
    expect(lockScreenWrite($owner, $space, lockScreenInput(['show_locked' => false]))->exists)->toBeTrue();
});

test('the switch is a strict boolean and is required', function (array $changes) {
    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput($changes))))->toBe(['show_locked']);
})->with([
    'a string' => [['show_locked' => 'true']],
    'a number' => [['show_locked' => 1]],
    'missing' => [['show_locked' => null]],
]);

test('the limits of the texts are the constants', function (string $field, int $length) {
    $at = str_repeat('a', $length);
    $over = str_repeat('a', $length + 1);
    $input = static fn (string $value): array => str_starts_with($field, 'ways_in')
        ? lockScreenInput(['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => 'https://example.com/buy', explode('.', $field)[2] => $value]]])
        : lockScreenInput([$field => $value]);

    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, $input($at))))->toBe([])
        ->and(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, $input($over))))->toBe([$field]);
})->with([
    'the title' => ['title', 100],
    'the text' => ['body', 5000],
    'the image text' => ['image_alt', 125],
    'the name of a way in' => ['ways_in.0.name', 80],
    'the short text of a way in' => ['ways_in.0.text', 200],
]);

test('the text holds as many images as every other text', function () {
    $images = static fn (int $count): string => implode("\n\n", array_map(static fn (int $i): string => "![{$i}](https://images.example.com/{$i}.jpg)", range(1, $count)));

    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['body' => $images(Constants::MAX_IMAGES_PER_CONTENT)]))))->toBe([])
        ->and(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['body' => $images(Constants::MAX_IMAGES_PER_CONTENT + 1)]))))->toBe(['body']);
});

test('a way in has exactly a name, a short text and an http or https address; five at most', function (array $wayIn, string $field) {
    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['ways_in' => [$wayIn]]))))->toContain($field);
})->with([
    'another key' => [['name' => 'Buy', 'text' => '', 'url' => 'https://example.com', 'price' => '10'], 'ways_in.0'],
    'no short text key' => [['name' => 'Buy', 'url' => 'https://example.com'], 'ways_in.0.text'],
    'no name' => [['name' => '', 'text' => '', 'url' => 'https://example.com'], 'ways_in.0.name'],
    'no address' => [['name' => 'Buy', 'text' => ''], 'ways_in.0.url'],
    'an address that is not http' => [['name' => 'Buy', 'text' => '', 'url' => 'javascript:alert(1)'], 'ways_in.0.url'],
    'an ftp address' => [['name' => 'Buy', 'text' => '', 'url' => 'ftp://example.com/file'], 'ways_in.0.url'],
    'an address too long' => [['name' => 'Buy', 'text' => '', 'url' => 'https://example.com/'.str_repeat('a', 2030)], 'ways_in.0.url'],
    'not a list item' => [['Buy'], 'ways_in.0'],
]);

/**
 * The messages of a write that the validation refuses, by field
 *
 * @param  array<string, mixed>  $input
 * @return array<string, string>
 */
function lockScreenMessages(User $owner, Space $space, array $input): array
{
    try {
        lockScreenWrite($owner, $space, $input);
    } catch (ValidationException $e) {
        return array_map(static fn (array $messages): string => (string) $messages[0], $e->errors());
    }

    return [];
}

test('a refused field reads in the words of the editor, with the name of the field as the screen shows it (design 6.5)', function (array $changes, string $field, string $message) {
    expect(lockScreenMessages($this->c['owner'], $this->course, lockScreenInput($changes)))->toBe([$field => $message]);
})->with([
    'a link with a space' => [['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => 'https://example.com/a b']]], 'ways_in.0.url', UpdateSpaceLockScreen::WAY_IN_URL_MESSAGE],
    'a mail address' => [['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => 'mailto:sales@example.com']]], 'ways_in.0.url', UpdateSpaceLockScreen::WAY_IN_URL_MESSAGE],
    'no link' => [['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => '']]], 'ways_in.0.url', UpdateSpaceLockScreen::WAY_IN_URL_MESSAGE],
    'a link too long' => [['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => 'https://example.com/'.str_repeat('a', 2030)]]], 'ways_in.0.url', 'The link is too long (maximum 2048 characters)'],
    'no name' => [['ways_in' => [['name' => '', 'text' => '', 'url' => 'https://example.com']]], 'ways_in.0.name', 'Enter the name of the way in'],
    'a name too long' => [['ways_in' => [['name' => str_repeat('a', 81), 'text' => '', 'url' => 'https://example.com']]], 'ways_in.0.name', 'The name is too long (maximum 80 characters)'],
    'a short text too long' => [['ways_in' => [['name' => 'Buy', 'text' => str_repeat('a', 201), 'url' => 'https://example.com']]], 'ways_in.0.text', 'The short text is too long (maximum 200 characters)'],
    'a title too long' => [['title' => str_repeat('a', 101)], 'title', 'The title is too long (maximum 100 characters)'],
    'an image description too long' => [['image_alt' => str_repeat('a', 126)], 'image_alt', 'The image description is too long (maximum 125 characters)'],
    'a short text that is not text' => [['ways_in' => [['name' => 'Buy', 'text' => ['x'], 'url' => 'https://example.com']]], 'ways_in.0.text', 'The short text field must be a string.'],
]);

test('the editor and the server take the same links of a way in (way-in-urls.json)', function () {
    /** @var array{accepted: list<string>, refused: list<string>} $urls */
    $urls = json_decode((string) file_get_contents(base_path('libs/common/src/lib/types/way-in-urls.json')), true, 8, JSON_THROW_ON_ERROR);
    $wrong = [];

    foreach (['accepted' => [], 'refused' => ['ways_in.0.url']] as $case => $expected) {
        foreach ($urls[$case] as $url) {
            $errors = lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['ways_in' => [['name' => 'Buy', 'text' => '', 'url' => $url]]])));
            if ($errors !== $expected) {
                $wrong[] = "{$case}: {$url}";
            }
        }
    }

    expect(count($urls['accepted']))->toBeGreaterThan(5)
        ->and(count($urls['refused']))->toBeGreaterThan(5)
        ->and($wrong)->toBe([]);
});

test('the limits count characters: a name of 80 emoji is taken, 81 are refused', function () {
    $wayIn = static fn (int $count): array => lockScreenInput(['ways_in' => [['name' => str_repeat('🎓', $count), 'text' => '', 'url' => 'https://example.com']]]);

    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, $wayIn(Constants::MAX_LENGTH_WAY_IN_NAME))))->toBe([])
        ->and(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, $wayIn(Constants::MAX_LENGTH_WAY_IN_NAME + 1))))->toBe(['ways_in.0.name']);
});

test('six ways in are refused, five are kept in their order', function () {
    $ways = array_map(static fn (int $i): array => ['name' => "Way {$i}", 'text' => '', 'url' => "https://example.com/{$i}"], range(1, 6));

    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['ways_in' => $ways]))))->toBe(['ways_in']);

    $kept = lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['ways_in' => array_slice($ways, 0, 5)]));
    expect(array_column($kept->ways_in, 'name'))->toBe(['Way 1', 'Way 2', 'Way 3', 'Way 4', 'Way 5']);
});

test('an empty short text of a way in is stored as an empty string', function () {
    $lockScreen = lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['ways_in' => [['name' => 'Buy', 'text' => null, 'url' => 'https://example.com/buy']]]));

    // JSONB keeps the keys in its own order: the resource gives them in the order of the API
    expect($lockScreen->fresh()?->ways_in)->toEqual([['name' => 'Buy', 'text' => '', 'url' => 'https://example.com/buy']]);
});

test('the text is rendered without mention links, without video players, with the rules of every text', function () {
    $image = lockScreenImage($this->c['owner'], $this->c['community']);
    $host = parse_url((string) config('app.url'), PHP_URL_HOST);
    $body = implode("\n\n", [
        "Ask @{$this->c['admin']->username} for help.",
        'https://youtu.be/dQw4w9WgXcQ',
        "![The offer]({$image->url()})",
        '![A photo](https://images.example.com/photo.jpg)',
        "[Our rules](https://{$host}/community/rules) and [the shop](https://shop.example.com)",
        '<script>alert(1)</script>',
    ]);

    $html = (string) lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['body' => $body]))->body_html;

    expect($html)->toContain('Ask @'.$this->c['admin']->username.' for help.')
        ->not->toContain('class="mention"')
        ->not->toContain('video-embed')
        ->toContain('href="https://youtu.be/dQw4w9WgXcQ"')
        // An upload gets its size; an http image stays an image
        ->toContain('src="'.$image->url().'"')
        ->toContain('width="40"')
        ->toContain('src="https://images.example.com/photo.jpg"')
        // A link of the instance opens in the same tab; another site in a new one, without the address of the page
        ->toContain('<a href="https://'.$host.'/community/rules">Our rules</a>')
        ->toContain('<a rel="nofollow noopener noreferrer" target="_blank" href="https://shop.example.com">the shop</a>')
        ->not->toContain('<script>')
        ->toContain('&lt;script&gt;')
        ->and($html)->toBe(Markdown::render($body, videos: false));
});

test('the image is an upload of the same community', function () {
    $other = communityWithMembers();
    $foreign = lockScreenImage($other['owner'], $other['community']);

    expect(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $foreign->cuid]))))->toBe(['image_upload_cuid'])
        ->and(lockScreenErrors(fn () => lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => 'nothing-has-this-cuid']))))->toBe(['image_upload_cuid']);

    $own = lockScreenImage($this->c['owner'], $this->c['community']);
    $lockScreen = lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $own->cuid, 'image_alt' => 'Three members at work']));
    expect($lockScreen->image_upload_id)->toBe($own->id)
        ->and($lockScreen->image_alt)->toBe('Three members at work');
});

test('uploads:prune keeps the image and the images of the text, and deletes them after the space is gone', function () {
    $image = lockScreenImage($this->c['owner'], $this->c['community']);
    $inBody = lockScreenImage($this->c['owner'], $this->c['community']);
    $lockScreen = lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $image->cuid, 'body' => "![A photo]({$inBody->url()})"]));
    expect($lockScreen->uploadUsages()->pluck('upload_id')->sort()->values()->all())->toBe(collect([$image->id, $inBody->id])->sort()->values()->all());
    Upload::query()->whereKey([$image->id, $inBody->id])->update(['created_at' => now()->subDays(30)]);

    $this->artisan('uploads:prune')->assertSuccessful();
    expect(Upload::query()->whereKey([$image->id, $inBody->id])->count())->toBe(2);

    // Without the image and the text, nothing keeps them
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => null, 'body' => null]));
    expect($lockScreen->uploadUsages()->count())->toBe(0);

    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $image->cuid]));
    $this->course->delete();
    expect(SpaceLockScreen::query()->count())->toBe(0);
    $this->artisan('uploads:prune')->assertSuccessful();
    expect(Upload::query()->whereKey([$image->id, $inBody->id])->count())->toBe(0);
});

test('the database holds the rule: a space that is not for access groups never shows locked', function () {
    expect(fn () => $this->membersSpace->update(['show_locked' => true]))->toThrow(QueryException::class);
});

// ---------------------------------------------------------------------------------------------------------------------
// The space: the reset when it leaves "groups", and the switch for its managers
// ---------------------------------------------------------------------------------------------------------------------

test('a space that leaves "groups" stops showing locked in the same write, and keeps its lock screen as a draft', function (string $visibility) {
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());

    $space = app(UpdatesSpaces::class)->update($this->c['owner'], $this->course->fresh(), ['visibility' => $visibility]);

    expect($space->show_locked)->toBeFalse()
        ->and($space->visibility->value)->toBe($visibility)
        ->and(SpaceLockScreen::query()->where('space_id', $this->course->id)->value('title'))->toBe('The advanced course');

    // Back to "groups": the space stays hidden until a manager shows it again
    $back = app(UpdatesSpaces::class)->update($this->c['owner'], $space, ['visibility' => 'groups', 'access_groups' => [$this->paid->cuid]]);
    expect($back->show_locked)->toBeFalse();
})->with(['members', 'public']);

test('a change of visibility and a switch at the same moment both answer: the space that leaves "groups" stops showing locked', function () {
    // The first manager read the space before the second one turned the switch on
    $readBefore = $this->course->fresh();
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());

    $space = app(UpdatesSpaces::class)->update($this->c['admin'], $readBefore, ['visibility' => 'members']);

    expect($space->show_locked)->toBeFalse()
        ->and($this->course->fresh()?->show_locked)->toBeFalse()
        ->and($this->course->fresh()?->visibility)->toBe(KnowiiSpaceVisibility::Members);
});

test('a switch and a change of visibility at the same moment both answer: the switch on a space that left "groups" is refused by the rule', function () {
    // The first manager read the space before the second one made it a space for members
    $readBefore = $this->course->fresh();
    app(UpdatesSpaces::class)->update($this->c['admin'], $this->course->fresh(), ['visibility' => 'members']);

    expect(lockScreenErrors(fn () => app(UpdatesSpaceLockScreens::class)->update($this->c['owner'], $readBefore, lockScreenInput())))->toBe(['show_locked'])
        ->and(SpaceLockScreen::query()->count())->toBe(0)
        ->and($this->course->fresh()?->show_locked)->toBeFalse();
});

test('a change that keeps "groups" keeps the switch', function () {
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());

    $space = app(UpdatesSpaces::class)->update($this->c['owner'], $this->course->fresh(), ['name' => 'Advanced course, 2027', 'visibility' => 'groups']);

    expect($space->show_locked)->toBeTrue();
});

test('a new space starts hidden', function () {
    $space = app(CreatesSpaces::class)->create($this->c['owner'], $this->c['community'], [
        'space_group_cuid' => $this->group->cuid, 'name' => 'Masterclass', 'type' => 'discussion', 'visibility' => 'groups', 'posting_policy' => 'members', 'access_groups' => [$this->paid->cuid],
    ]);

    expect($space->show_locked)->toBeFalse();
    $this->actingAs($this->c['owner'])
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $space->cuid]))
        ->assertOk()
        ->assertJsonPath('data.show_locked', false);
});

test('the space gives show_locked to the people who manage the spaces only', function () {
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->course->cuid]);

    $this->actingAs($this->c['admin'])->getJson($path)->assertOk()->assertJsonPath('data.show_locked', true);
    // The moderator reads the space (in the group) and does not manage the spaces
    $this->actingAs($this->c['moderator'])->getJson($path)->assertOk()->assertJsonMissingPath('data.show_locked');

    $members = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->membersSpace->cuid]);
    $this->actingAs($this->c['member'])->getJson($members)->assertOk()->assertJsonMissingPath('data.show_locked');
});

test('PATCH of a space does not take show_locked: one writer for one setting', function () {
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->course->cuid]);

    $this->actingAs($this->c['owner'])->patchJson($path, ['show_locked' => true, 'description' => 'For the buyers'])->assertOk();

    expect($this->course->fresh()?->show_locked)->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------------
// The API: GET and PUT communities/{community}/spaces/{lockedSpace}/lock-screen
// ---------------------------------------------------------------------------------------------------------------------

const LOCK_SCREEN_WRITER_KEYS = ['space', 'title', 'body_html', 'image', 'ways_in', 'body', 'image_upload_cuid', 'show_locked', 'updated_at'];

function lockScreenPath(Community $community, string $spaceCuid): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_LOCK_SCREEN, [ApiRoutes::PARAM_COMMUNITY => $community->cuid, ApiRoutes::PARAM_LOCKED_SPACE => $spaceCuid]);
}

test('a large image gives its srcset with the sizes of a single image, the one value of the server (#1421)', function () {
    $image = app(UploadsImages::class)->upload($this->c['owner'], $this->c['community'], [
        'file' => UploadedFile::fake()->image('offer.jpg', 1500, 800),
        'alt' => 'The offer',
    ]);
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $image->cuid, 'image_alt' => 'The offer']));

    $data = $this->actingAs($this->c['member'])->getJson(lockScreenPath($this->c['community'], $this->course->cuid))->assertOk()->json('data.image');

    expect($data['srcset'])->toBe(StoredImage::of($image->fresh() ?? $image)->srcset())
        ->and($data['srcset'])->not->toBeNull()
        ->and($data['sizes'])->toBe(StoredImage::SIZES_SINGLE);
});

test('the writers read the lock screen with its source, its image, its switch and its date', function () {
    $image = lockScreenImage($this->c['owner'], $this->c['community']);
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['image_upload_cuid' => $image->cuid, 'image_alt' => 'Three members at work', 'body' => '**Six weeks**']));

    $data = $this->actingAs($this->c['admin'])->getJson(lockScreenPath($this->c['community'], $this->course->cuid))->assertOk()->json('data');

    expect(array_keys($data))->toBe(LOCK_SCREEN_WRITER_KEYS)
        ->and($data['title'])->toBe('The advanced course')
        ->and($data['body'])->toBe('**Six weeks**')
        ->and($data['body_html'])->toBe('<p><strong>Six weeks</strong></p>')
        ->and($data['image'])->toBe(['url' => $image->url(), 'width' => 40, 'height' => 40, 'srcset' => null, 'sizes' => null, 'alt' => 'Three members at work'])
        ->and($data['image_upload_cuid'])->toBe($image->cuid)
        ->and($data['show_locked'])->toBeTrue()
        ->and($data['updated_at'])->not->toBeNull()
        ->and($data['ways_in'])->toBe([
            ['name' => 'Buy the course', 'text' => 'Lifetime access', 'url' => 'https://shop.example.com/course'],
            ['name' => 'Join the yearly plan', 'text' => '', 'url' => 'http://example.com/yearly'],
        ]);
});

test('a space without a lock screen gives the name of the space as the title and nothing else', function () {
    $this->actingAs($this->c['owner'])->getJson(lockScreenPath($this->c['community'], $this->course->cuid))
        ->assertOk()
        ->assertExactJsonStructure(['category', 'type', 'message', 'metadata' => ['access'], 'data' => ['space' => ['cuid', 'name', 'slug', 'emoji', 'type', 'space_group_cuid', 'locked'], 'title', 'body_html', 'image', 'ways_in', 'body', 'image_upload_cuid', 'show_locked', 'updated_at']])
        ->assertJsonPath('data.title', 'Advanced course')
        ->assertJsonPath('data.body_html', '')
        ->assertJsonPath('data.body', '')
        ->assertJsonPath('data.image', null)
        ->assertJsonPath('data.ways_in', [])
        ->assertJsonPath('data.show_locked', false)
        ->assertJsonPath('data.updated_at', null);
});

test('the lock screen answers each reader as its rule says', function (string $reader, bool $shown, int $status) {
    $this->c['community']->update(['moderator_permissions' => [...$this->c['community']->moderatorPermissions(), 'manage_spaces' => true]]);
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput(['show_locked' => $shown]));
    $user = match ($reader) {
        'a moderator with "manage spaces" outside the group' => (function () {
            $this->paid->members()->detach($this->c['moderator']);

            return $this->c['moderator'];
        })(),
        'a member who reads the space and does not write it' => (function () {
            $this->paid->members()->attach($this->c['member']);

            return $this->c['member'];
        })(),
        default => $this->c[$reader],
    };

    $response = $this->actingAs(User::query()->findOrFail($user->id))->getJson(lockScreenPath($this->c['community'], $this->course->cuid))->assertStatus($status);

    // A reader who sees the space locked gets the reader shape, also a moderator who manages the spaces: writing it asks `view`
    if ($status === 200 && in_array($reader, ['a moderator with "manage spaces" outside the group', 'member'], true)) {
        expect(array_keys($response->json('data')))->toBe(['space', 'title', 'body_html', 'image', 'ways_in']);
    }
})->with([
    'the owner' => ['owner', true, 200],
    'an admin' => ['admin', true, 200],
    'a moderator with "manage spaces" in the group' => ['moderator', true, 200],
    'a moderator with "manage spaces" outside the group, the space shown locked' => ['a moderator with "manage spaces" outside the group', true, 200],
    'a moderator with "manage spaces" outside the group, the space hidden' => ['a moderator with "manage spaces" outside the group', false, 403],
    'a member who reads the space and does not write it' => ['a member who reads the space and does not write it', true, 404],
    'a member outside the group, the space shown locked' => ['member', true, 200],
    'a member outside the group, the space hidden' => ['member', false, 403],
    'a person who is not a member' => ['outsider', true, 404],
]);

test('a space that does not exist, a space of another community and a visitor', function () {
    lockScreenWrite($this->c['owner'], $this->course, lockScreenInput());
    $other = communityWithMembers();

    $this->actingAs($this->c['owner'])->getJson(lockScreenPath($this->c['community'], 'nothing-has-this-cuid'))->assertNotFound();
    // The space under the address of another community
    $this->actingAs($other['owner'])->getJson(lockScreenPath($other['community'], $this->course->cuid))->assertNotFound();
    $this->actingAs($other['owner'])->getJson(lockScreenPath($this->c['community'], $this->course->cuid))->assertNotFound();
    $this->actingAs($other['owner'])->putJson(lockScreenPath($this->c['community'], $this->course->cuid), lockScreenInput())->assertNotFound();

    // A visitor: the routes need an account
    newBrowser();
    $this->getJson(lockScreenPath($this->c['community'], $this->course->cuid))->assertUnauthorized();
    $this->putJson(lockScreenPath($this->c['community'], $this->course->cuid), lockScreenInput())->assertUnauthorized();
});

test('PUT replaces the lock screen and the switch, and answers as the writers read it', function () {
    $data = $this->actingAs($this->c['owner'])->putJson(lockScreenPath($this->c['community'], $this->course->cuid), lockScreenInput())
        ->assertOk()
        ->json('data');

    expect(array_keys($data))->toBe(LOCK_SCREEN_WRITER_KEYS)
        ->and($data['show_locked'])->toBeTrue()
        ->and($data['title'])->toBe('The advanced course')
        ->and($this->course->fresh()?->show_locked)->toBeTrue();

    // The whole list: a missing field is emptied
    $this->actingAs($this->c['owner'])->putJson(lockScreenPath($this->c['community'], $this->course->cuid), ['show_locked' => false])
        ->assertOk()
        ->assertJsonPath('data.title', 'Advanced course')
        ->assertJsonPath('data.ways_in', [])
        ->assertJsonPath('data.show_locked', false);
});

test('PUT refuses with the name of the field, and the readers who do not write it', function () {
    $path = lockScreenPath($this->c['community'], $this->course->cuid);
    $wayIn = ['name' => 'Buy', 'text' => '', 'url' => 'https://example.com'];

    $this->actingAs($this->c['owner'])->putJson($path, lockScreenInput(['ways_in' => [$wayIn, [...$wayIn, 'url' => 'mailto:sales@example.com']]]))
        ->assertStatus(400)
        ->assertJsonValidationErrors(['ways_in.1.url'], 'errors');
    $this->actingAs($this->c['owner'])->putJson(lockScreenPath($this->c['community'], $this->membersSpace->cuid), lockScreenInput())
        ->assertStatus(400)
        ->assertJsonValidationErrors(['show_locked'], 'errors');

    // The moderator reads the space and does not manage the spaces; the member does not read it
    $this->actingAs($this->c['moderator'])->putJson($path, lockScreenInput())->assertForbidden();
    $this->actingAs($this->c['member'])->putJson($path, lockScreenInput())->assertForbidden();
    expect(SpaceLockScreen::query()->count())->toBe(0);
});
