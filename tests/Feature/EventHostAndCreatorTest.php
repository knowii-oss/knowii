<?php

use App\ApiRoutes;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Event as EventModel;
use App\Models\Notification;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/*
 * ADR 0053 point 5: an event names another member as its host only when the owner or an admin sets it, and an event
 * records who created it. The owner and the admins read the creator; the "new event" lines leave out a member who
 * blocked the creator.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10T09:00:00Z'));
    Event::fake([SpaceTreeChanged::class]);
    $this->c = communityWithMembers();
    $group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    // Every member may create an event here
    $this->open = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Events, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function ehcInput(array $changes = []): array
{
    return [
        'title' => 'Weekly review office hour',
        'starts_at' => '2026-11-18T17:00:00+01:00',
        'ends_at' => '2026-11-18T18:00:00+01:00',
        'time_zone' => 'Europe/Brussels',
        ...$changes,
    ];
}

/**
 * @param  array<string, mixed>  $changes
 */
function ehcCreate(User $user, Space $space, array $changes = []): EventModel
{
    return app(CreatesEvents::class)->create($user, $space, ehcInput($changes));
}

/**
 * @return array<string, array<int, string>>
 */
function ehcErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('The validation passed');
}

function ehcPath(Space $space, ?EventModel $event = null): string
{
    return ApiRoutes::path($event === null ? ApiRoutes::COMMUNITY_SPACE_EVENTS : ApiRoutes::COMMUNITY_SPACE_EVENT, [
        ApiRoutes::PARAM_COMMUNITY => $space->community->cuid,
        ApiRoutes::PARAM_SPACE => $space->cuid,
        ...($event === null ? [] : [ApiRoutes::PARAM_EVENT => $event->cuid]),
    ]);
}

test('a member and a moderator who create an event host it: another host is a field error (400 on the API)', function () {
    foreach (['member', 'moderator'] as $role) {
        expect(ehcErrors(fn () => ehcCreate($this->c[$role], $this->open, ['host_cuid' => $this->c['owner']->cuid])))
            ->toBe(['host_cuid' => ['Only the owner and the admins can name another member as the host']]);
    }

    $this->actingAs($this->c['member'])->postJson(ehcPath($this->open), ehcInput(['host_cuid' => $this->c['owner']->cuid, 'state' => 'published']))
        ->assertStatus(400)
        ->assertJsonPath('errors.host_cuid.0', 'Only the owner and the admins can name another member as the host');
    expect(EventModel::query()->count())->toBe(0);

    // Their own cuid is the default
    $event = ehcCreate($this->c['member'], $this->open, ['host_cuid' => $this->c['member']->cuid]);
    expect($event->host_id)->toBe($this->c['member']->id)->and($event->created_by)->toBe($this->c['member']->id);
});

test('a member and a moderator who host an event cannot give it to another member', function () {
    foreach (['member', 'moderator'] as $role) {
        $event = ehcCreate($this->c[$role], $this->open);

        expect(ehcErrors(fn () => app(UpdatesEvents::class)->update($this->c[$role], $event, ['host_cuid' => $this->c['admin']->cuid])))
            ->toBe(['host_cuid' => ['Only the owner and the admins can name another member as the host']]);
        // Naming themselves changes nothing
        app(UpdatesEvents::class)->update($this->c[$role], $event, ['host_cuid' => $this->c[$role]->cuid]);
        expect($event->refresh()->host_id)->toBe($this->c[$role]->id);
    }

    $hosted = ehcCreate($this->c['member'], $this->open);
    $this->actingAs($this->c['member'])->patchJson(ehcPath($this->open, $hosted), ['host_cuid' => $this->c['moderator']->cuid])->assertStatus(400);
    expect($hosted->refresh()->host_id)->toBe($this->c['member']->id);
});

test('the owner and the admins name another host at the create and at the update, and the event keeps who created it', function () {
    $event = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid]);
    expect($event->host_id)->toBe($this->c['member']->id)->and($event->created_by)->toBe($this->c['admin']->id);

    app(UpdatesEvents::class)->update($this->c['owner'], $event, ['host_cuid' => $this->c['moderator']->cuid]);
    expect($event->refresh()->host_id)->toBe($this->c['moderator']->id)
        // A change of host never changes the creator
        ->and($event->created_by)->toBe($this->c['admin']->id);

    // A duplicate is created by the person who duplicates it
    expect(app(DuplicatesEvents::class)->duplicate($this->c['owner'], $event)->created_by)->toBe($this->c['owner']->id);
});

test('only a person who ranks above the host, and the host, give an event to another host: an admin', function (string $host, bool $may) {
    $this->c['otherAdmin'] = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($this->c['otherAdmin'], ['role' => 'admin']);
    $event = EventModel::factory()->inSpace($this->open)->hostedBy($this->c[$host] ?? null)->create();
    $give = fn (array $changes) => app(UpdatesEvents::class)->update($this->c['admin'], $event->fresh(), $changes);

    if ($may) {
        $give(['host_cuid' => $this->c['member']->cuid === ($this->c[$host] ?? null)?->cuid ? $this->c['moderator']->cuid : $this->c['member']->cuid]);
        expect($event->refresh()->host_id)->not->toBe(($this->c[$host] ?? null)?->id);

        return;
    }

    // Also a person who cannot host: the answer about the right comes first
    foreach ([$this->c['admin'], $this->c['member'], $this->c['owner'], $this->c['outsider']] as $other) {
        if ($other->is($this->c[$host])) {
            continue;
        }
        expect(ehcErrors(fn () => $give(['host_cuid' => $other->cuid, 'title' => 'Another title'])))
            ->toBe(['host_cuid' => ['Only the host or a person with a higher role than the host gives this event to another host']]);
    }
    $this->actingAs($this->c['admin'])->patchJson(ehcPath($this->open, $event), ['host_cuid' => $this->c['admin']->cuid])
        ->assertStatus(400)
        ->assertJsonPath('errors.host_cuid.0', 'Only the host or a person with a higher role than the host gives this event to another host');
    // The host of today is no change: an admin still changes the other fields
    $give(['host_cuid' => $this->c[$host]->cuid, 'title' => 'A better title']);
    expect($event->refresh()->host_id)->toBe($this->c[$host]->id)->and($event->title)->toBe('A better title');
})->with([
    'the event of the owner' => ['owner', false],
    'the event of another admin' => ['otherAdmin', false],
    'an own event' => ['admin', true],
    'the event of a moderator' => ['moderator', true],
    'the event of a member' => ['member', true],
    'the event of a person who left' => ['outsider', true],
    'an event without a host' => ['nobody', true],
]);

test('the owner gives the event of every host to another host', function (string $host) {
    $event = EventModel::factory()->inSpace($this->open)->hostedBy($this->c[$host] ?? null)->create();

    app(UpdatesEvents::class)->update($this->c['owner'], $event, ['host_cuid' => $this->c['moderator']->cuid]);

    expect($event->refresh()->host_id)->toBe($this->c['moderator']->id);
})->with(['owner', 'admin', 'member', 'outsider', 'nobody']);

test('the host is read again on the locked event: a host who changes at the same moment stops the change', function () {
    $event = EventModel::factory()->inSpace($this->open)->hostedBy($this->c['member'])->create(['title' => 'Office hour']);
    $done = false;
    Event::listen(GateEvaluated::class, function (GateEvaluated $gate) use (&$done, $event): void {
        if (! $done && $gate->ability === 'update') {
            $done = true;
            EventModel::query()->findOrFail($event->id)->update(['host_id' => $this->c['owner']->id]);
        }
    });

    expect(ehcErrors(fn () => app(UpdatesEvents::class)->update($this->c['admin'], $event, ['host_cuid' => $this->c['admin']->cuid, 'title' => 'Another title'])))
        ->toHaveKey('host_cuid')
        ->and($done)->toBeTrue()
        ->and($event->refresh()->host_id)->toBe($this->c['owner']->id)
        ->and($event->title)->toBe('Office hour');
});

test('the log line of a create names the creator by cuid', function () {
    Log::spy();

    $event = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid]);

    Log::shouldHaveReceived('info')->with('Event created', ['event' => $event->cuid, 'state' => 'draft', 'creator' => $this->c['admin']->cuid])->once();
});

test('the owner and the admins read the creator when it is not the host; the host and the members do not', function () {
    $event = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid, 'state' => 'published']);
    $read = fn (string $reader) => $this->actingAs($this->c[$reader])->getJson(ehcPath($this->open, $event))->assertOk();

    foreach (['owner', 'admin'] as $reader) {
        $read($reader)->assertJsonPath('data.created_by.cuid', $this->c['admin']->cuid)->assertJsonPath('data.created_by.name', $this->c['admin']->name);
    }
    foreach (['member', 'moderator'] as $reader) {
        $read($reader)->assertJsonPath('data.created_by', null);
    }

    // The page of the event: the same cut
    $url = "/community/{$this->c['community']->slug}/space/{$this->open->slug}/event/{$event->slug}";
    $this->actingAs($this->c['owner'])->get($url)->assertInertia(fn ($page) => $page->where('event.created_by.cuid', $this->c['admin']->cuid));
    $this->actingAs($this->c['member'])->get($url)->assertInertia(fn ($page) => $page->where('event.created_by', null));

    // An event that its creator hosts names nobody more
    $own = ehcCreate($this->c['moderator'], $this->open, ['state' => 'published']);
    $this->actingAs($this->c['owner'])->getJson(ehcPath($this->open, $own))->assertOk()->assertJsonPath('data.created_by', null);
});

test('a member who blocked the creator of an event gets no "new event" line, and the creator gets none either', function () {
    app(BlocksMembers::class)->block($this->c['moderator'], $this->c['admin']);

    $event = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid, 'state' => 'published']);

    $rows = Notification::query()->where('kind', KnowiiNotificationKind::EventNew->value)->where('event_id', $event->id)->pluck('user_id')->all();
    expect($rows)->toContain($this->c['owner']->id)
        ->not->toContain($this->c['moderator']->id)
        ->not->toContain($this->c['admin']->id)
        ->not->toContain($this->c['member']->id);
});

test('blocking the creator of an event deletes the "new event" lines of that event', function () {
    $event = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid, 'state' => 'published']);
    $lines = fn () => Notification::query()->where('user_id', $this->c['moderator']->id)->where('event_id', $event->id)->count();
    expect($lines())->toBe(1);

    app(BlocksMembers::class)->block($this->c['moderator'], $this->c['admin']);

    expect($lines())->toBe(0);
});

test('the deletion of the account of the creator keeps the event, without a creator', function () {
    $event = ehcCreate($this->c['member'], $this->open, ['state' => 'published']);
    $admin = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['moderator']->cuid]);

    app(DeletesAccounts::class)->delete($this->c['admin']);

    expect($admin->refresh()->created_by)->toBeNull()
        ->and($admin->host_id)->toBe($this->c['moderator']->id)
        ->and($event->refresh()->created_by)->toBe($this->c['member']->id);
});

test('the export of a member holds the events they host and the events they created for another host', function () {
    $created = ehcCreate($this->c['admin'], $this->open, ['host_cuid' => $this->c['member']->cuid]);
    $own = ehcCreate($this->c['admin'], $this->open, ['title' => 'Hosted by the admin']);
    ehcCreate($this->c['moderator'], $this->open, ['title' => 'Not theirs']);

    $zip = new ZipArchive;
    expect($zip->open(app(ExportsUsers::class)->export($this->c['admin'])))->toBeTrue();
    $events = collect(json_decode((string) $zip->getFromName('events.json'), true)['events'])->keyBy('cuid');
    $zip->close();

    expect($events->keys()->sort()->values()->all())->toBe(collect([$created->cuid, $own->cuid])->sort()->values()->all())
        ->and($events[$created->cuid])->toMatchArray(['hosted_by_you' => false, 'created_by_you' => true])
        ->and($events[$own->cuid])->toMatchArray(['hosted_by_you' => true, 'created_by_you' => true]);
});

test('the host and the creator of an event have an index each, and their migration goes down and up again', function () {
    $migration = require database_path('migrations/2026_12_19_100000_add_host_and_creator_indexes_to_events.php');
    $indexed = fn (): array => array_column(Schema::getIndexes('events'), 'columns');
    // The member export, the prune of the "new event" lines after a block and the deletion of an account read them
    expect($indexed())->toContain(['host_id'], ['created_by']);

    $migration->down();
    expect($indexed())->not->toContain(['host_id'])->not->toContain(['created_by']);

    $migration->up();
    expect($indexed())->toContain(['host_id'], ['created_by']);
});
