<?php

use App\ApiRoutes;
use App\Contracts\Communities\CreatesCommunities;
use App\Contracts\Communities\UpdatesCommunities;
use App\Contracts\Communities\UpdatesCommunityJoinPolicy;
use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Contracts\CommunityMembers\InvitesCommunityMembers;
use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\DuplicatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\CreatesPrograms;
use App\Contracts\Programs\CreatesProgramsFromCourses;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\PublishesPrograms;
use App\Contracts\Programs\SavesProgramPaths;
use App\Contracts\Programs\UnpublishesPrograms;
use App\Contracts\Spaces\CreatesSpaces;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiInvitationImportOutcome;
use App\Enums\KnowiiLimit;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Enums\KnowiiStorageKind;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mail\CommunityInvitation as CommunityInvitationMail;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\Event;
use App\Models\InvitationImport;
use App\Models\InviteLink;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ByteSizes;
use App\Support\Features;
use App\Support\InvitationImports\InvitationCsv;
use App\Support\StorageUse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;

/*
 * An instance without plans (#1910, ADR 0090): every feature, every community, no limit of a plan, no page and no word about one
 */

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    roomsConfigured();
});

// Why an instance has no plans. In the second case a file is there, and the community of the test is on its smallest plan
dataset('no plans', [
    'no file' => [static function (): void {}],
    'a file, and the switch is off' => [static function (): void {
        plansConfigured();
        config()->set('features.off', ['plans']);
        DB::table('communities')->update(['plan_key' => 'acorn']);
    }],
]);

/**
 * The properties of a page for this person, without the list of the routes of the application
 *
 * @return array<string, mixed>
 */
function noPlanPage(string $role, string $address): array
{
    app('auth')->forgetGuards();
    $page = test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web')
        ->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->assertOk()->json();
    unset($page['props']['ziggy']);

    return $page;
}

test('a community has every feature of the instance, and the storage of the settings', function (KnowiiCommunityVisibility $visibility, Closure $noPlans) {
    $community = communityWithMembers($visibility)['community'];
    $noPlans();
    foreach (KnowiiFeature::cases() as $feature) {
        expect(Features::allows($community, $feature))->toBe(Features::exists($feature), $feature->value);
    }
    expect(Features::allows($community, KnowiiFeature::Rooms))->toBeTrue()
        ->and(Features::allows($community, KnowiiFeature::Programs))->toBeTrue()
        ->and(Features::canBePrivate($community))->toBeTrue();
    foreach (KnowiiLimit::cases() as $limit) {
        expect(Features::limit($community, $limit))->toBeNull($limit->value);
    }

    config()->set(['communities.storage_bytes' => 5 * ByteSizes::GB, 'communities.personal_storage_bytes' => ByteSizes::GB]);
    expect(Features::limit($community, KnowiiLimit::Storage))->toBe($visibility === KnowiiCommunityVisibility::Personal ? ByteSizes::GB : 5 * ByteSizes::GB);

    // No answer needs the database
    DB::enableQueryLog();
    $partial = (new Community)->forceFill(['id' => $community->id, 'visibility' => $visibility]);
    expect(Features::allows($partial, KnowiiFeature::Rooms))->toBeTrue()->and(Features::canBePrivate($partial))->toBeTrue()
        ->and(Features::limit($partial, KnowiiLimit::Spaces))->toBeNull()->and(DB::getQueryLog())->toBe([]);
})->with(KnowiiCommunityVisibility::cases())->with('no plans');

test('the managers do everything that a plan could stop', function (Closure $noPlans) {
    $owner = $this->c['owner'];
    $noPlans();
    $before = DB::table('communities')->pluck('plan_key', 'id')->all();

    // Private, and by invitation
    $private = app(CreatesCommunities::class)->create($owner, ['name' => 'Night Readers', 'visibility' => KnowiiCommunityVisibility::Private->value]);
    $public = app(CreatesCommunities::class)->create($owner, ['name' => 'Day Readers', 'visibility' => KnowiiCommunityVisibility::Public->value]);
    app(UpdatesCommunities::class)->update($owner, $public, ['visibility' => KnowiiCommunityVisibility::Private->value]);
    app(UpdatesCommunityJoinPolicy::class)->update($owner, $public, ['join_policy' => KnowiiCommunityJoinPolicy::Open->value]);
    app(UpdatesCommunityJoinPolicy::class)->update($owner, $public, ['join_policy' => KnowiiCommunityJoinPolicy::Invitation->value]);
    expect($private->refresh()->visibility)->toBe(KnowiiCommunityVisibility::Private)
        ->and($public->refresh()->visibility)->toBe(KnowiiCommunityVisibility::Private)
        ->and($public->join_policy)->toBe(KnowiiCommunityJoinPolicy::Invitation);

    // Eleven spaces more
    foreach (range(1, 11) as $number) {
        app(CreatesSpaces::class)->create($owner, $this->community, ['name' => 'Space '.$number, 'type' => KnowiiSpaceType::Discussion->value, 'visibility' => KnowiiSpaceVisibility::Members->value, 'posting_policy' => KnowiiSpacePostingPolicy::Members->value, 'space_group_cuid' => $this->group->cuid]);
    }
    expect($this->community->spaces()->count())->toBe(11);

    // Four moderators more, beside an admin and a moderator
    foreach (range(1, 4) as $ignored) {
        $member = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
        app(UpdatesCommunityMemberRoles::class)->update($owner, $this->community, $member->cuid, ['role' => KnowiiCommunityMemberRole::Moderator->value]);
    }
    expect($this->community->users()->wherePivotIn('role', [KnowiiCommunityMemberRole::Admin, KnowiiCommunityMemberRole::Moderator])->count())->toBe(6);
    // An invitation with a role, and a file with one in each of its rows
    expect(app(InvitesCommunityMembers::class)->invite($owner, $this->community, ['email' => 'one-more@example.com', 'role' => 'admin'])->role)->toBe(KnowiiCommunityMemberRole::Admin);
    $import = app(CreatesInvitationImports::class)->create($owner, $this->community, InvitationCsv::parse("email,role\na@example.com,moderator\nb@example.com,admin\n")->records, ['default_role' => 'moderator']);
    expect(app(ConfirmsInvitationImports::class)->confirm($owner, $import)->rows()->pluck('outcome')->unique()->values()->all())->toBe([KnowiiInvitationImportOutcome::Sent]);

    // A program: made, published and started
    $course = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $program = app(CreatesPrograms::class)->create($owner, $this->community, ['title' => 'Notes that work', 'outcome' => 'Ten notes that you use']);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->toPage(Page::factory()->inSpace($course)->create())->create();
    app(PublishesPrograms::class)->publish($owner, $program);
    app(FollowsPrograms::class)->start($this->c['member'], $program->refresh());
    expect($program->enrolments()->count())->toBe(1);
    // One more step, back to draft and published again, the archive and back, and a program from a course
    app(SavesProgramPaths::class)->save($owner, $program, ['stages' => [['cuid' => $program->stages()->sole()->cuid, 'steps' => [
        ['cuid' => ProgramStep::query()->where('program_id', $program->id)->sole()->cuid], ['target' => ['type' => 'link', 'url' => 'https://example.com/more'], 'title' => 'More'],
    ]]]]);
    app(PublishesPrograms::class)->publish($owner, app(UnpublishesPrograms::class)->unpublish($owner, $program->refresh()));
    app(PublishesPrograms::class)->publish($owner, app(ArchivesPrograms::class)->archive($owner, $program->refresh()));
    expect(ProgramStep::query()->where('program_id', $program->id)->count())->toBe(2)
        ->and($program->refresh()->state)->toBe(KnowiiProgramState::Published)
        ->and(app(CreatesProgramsFromCourses::class)->create($owner, $this->community, $course->cuid)->exists)->toBeTrue();

    // An event in a live room, and the room
    $events = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $start = now()->addMinutes(20)->startOfMinute();
    $event = app(CreatesEvents::class)->create($owner, $events, [
        'title' => 'Office hour', 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->addHour()->toIso8601String(), 'time_zone' => 'UTC', 'state' => 'published', 'has_room' => true,
    ]);
    expect(roomOpen($event)->event_id)->toBe($event->id);
    // A room for an event without one, a copy that is published, one that comes back, and a new day for an event that is over
    config()->set('rooms.max_sessions', 5);
    [$publish, $change] = [app(SetsEventStates::class), app(UpdatesEvents::class)];
    $change->update($owner, Event::factory()->inSpace($events)->create(['starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour()]), ['has_room' => true]);
    $copy = $publish->setState($owner, app(DuplicatesEvents::class)->duplicate($owner, $event), ['state' => 'published']);
    $publish->setState($owner, $publish->setState($owner, $copy, ['state' => 'cancelled']), ['state' => 'published']);
    $newDay = ['starts_at' => now()->addDays(4)->toIso8601String(), 'ends_at' => now()->addDays(4)->addHour()->toIso8601String(), 'time_zone' => 'UTC'];
    $change->update($owner, Event::factory()->inSpace($events)->withRoom()->past()->create(), $newDay);
    expect(Event::query()->where('has_room', true)->where('state', 'published')->where('ends_at', '>', now())->count())->toBe(4);

    // A file that is larger than the storage of a small plan
    expect(StorageUse::reserve($this->community, $owner, KnowiiStorageKind::Images, 300 * ByteSizes::GB, static fn () => null))->toBeNull();

    // No act and no run of the night gave a plan to a community
    $this->artisan('plans:settle')->expectsOutput('This instance has no plans.')->assertSuccessful();
    expect(array_filter(array_diff_key(DB::table('communities')->pluck('plan_key', 'id')->all(), $before)))->toBe([])
        ->and(DB::table('communities')->whereIn('id', array_keys($before))->pluck('plan_key', 'id')->all())->toBe($before)
        ->and(DB::table('communities')->whereNotNull('kept_plan_key')->orWhereNotNull('plan_lost_on')->count())->toBe(0)
        ->and(DB::table('community_plan_grants')->count())->toBe(0);
})->with('no plans');

test('no page has a prop about what is closed', function (Closure $noPlans) {
    $course = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $program = Program::factory()->create(['community_id' => $this->community->id]);
    $import = InvitationImport::factory()->create(['community_id' => $this->community->id, 'user_id' => $this->c['owner']->id]);
    $noPlans();
    $slug = ['communitySlug' => $this->community->slug];
    foreach ([route('invitation-imports.index', $slug), route('invitation-imports.show', [...$slug, 'importCuid' => $import->cuid]), route('programs.index', $slug), route('programs.create', $slug), route('programs.edit', [...$slug, 'programSlug' => $program->slug]), route('spaces.show', [...$slug, 'spaceSlug' => $course->slug]), route('communities.settings', $slug), route('communities.show', $slug)] as $address) {
        expect(noPlanPage('owner', $address)['props'])->not->toHaveKey('closed_gates', message: $address);
    }
    foreach (['owner', 'member', 'outsider'] as $role) {
        expect(noPlanPage($role, route('dashboard'))['props'])->not->toHaveKey('new_community', message: $role);
    }
})->with('no plans');

test('two things are new without plans too: a request can say who joins a new community, and a public and open one has a door', function (Closure $noPlans) {
    $noPlans();
    $create = function (array $body): TestResponse {
        app('auth')->forgetGuards();

        return $this->actingAs(User::query()->findOrFail($this->c['outsider']->id), 'web')->postJson('/'.ApiRoutes::BASE_PATH.'/communities', ['description' => '', ...$body]);
    };
    // Without a word, by invitation as before
    foreach ([['Night Readers', 'private', []], ['Day Readers', 'public', []], ['Noon Readers', 'private', ['join_policy' => 'open']], ['Dawn Readers', 'public', ['join_policy' => 'open']], ['Dusk Readers', 'public', ['join_policy' => 'invitation']]] as [$name, $visibility, $more]) {
        $made = $create(['name' => $name, 'visibility' => $visibility, ...$more])->assertCreated();
        expect([$made->json('data.visibility'), $made->json('data.join_policy')])->toBe([$visibility, $more['join_policy'] ?? 'invitation'], $name);
    }

    $door = function (): array {
        app('auth')->forgetGuards();

        return $this->actingAs(User::query()->findOrFail($this->c['outsider']->id), 'web')->get(route('members.index', ['communitySlug' => $this->community->slug]))->assertForbidden()->viewData('page')['props'];
    };
    $this->community->forceFill(['visibility' => 'public', 'join_policy' => 'invitation'])->save();
    expect($door()['kind'])->toBe('community');
    $this->community->forceFill(['join_policy' => 'open'])->save();
    expect($door()['kind'])->toBe('open')->and($door()['community']['name'])->toBe($this->community->name);
})->with('no plans');

test('no community is full, however many people it has, and no answer has the key', function (Closure $noPlans) {
    $noPlans();
    // The file of the second case has one place
    config('plans.plans') === null || config()->set(['plans.plans.0.limits.members' => 1, 'plans.plans.0.limits.team' => 0]);
    $this->community->forceFill(['visibility' => 'public', 'join_policy' => 'open'])->save();
    Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $slug = ['communitySlug' => $this->community->slug];
    $people = User::factory()->withUserProfile()->count(3)->create()->all();
    $props = function (string $address, ?User $person): array {
        newBrowser();
        $test = $person === null ? $this : $this->actingAs(User::query()->findOrFail($person->id), 'web');

        return $test->get($address)->viewData('page')['props'];
    };

    foreach ([null, $people[0]] as $person) {
        $page = $props(route('communities.show', $slug), $person);
        expect(array_keys($page['community']))->toBe(['cuid', 'name', 'slug', 'description', 'visibility', 'join_policy', 'is_member']);
        newBrowser();
        $test = $person === null ? $this : $this->actingAs(User::query()->findOrFail($person->id), 'web');
        $test->get(route('invite-links.open', ['inviteLinkToken' => $link->token]));
        expect($test->get(route('invite-links.show'))->viewData('page')['props'])->toHaveKey('state', 'join')->not->toHaveKey('is_full');
    }
    expect(array_keys($props(route('members.index', $slug), $people[0])['community']))->toBe(['cuid', 'name', 'slug', 'join_policy']);

    app(JoinsCommunities::class)->join($people[0], $this->community->fresh());
    expect($props(route('communities.about', $slug), $people[0]))->not->toHaveKey('is_full');
    app(JoinsCommunitiesThroughInviteLinks::class)->join($people[1], $link->token);
    $invitation = $this->community->communityInvitations()->create(['email' => $people[2]->email, 'role' => KnowiiCommunityMemberRole::Admin]);
    expect((new CommunityInvitationMail($invitation, $this->c['owner']))->render())->not->toContain('is full');
    app(AcceptsCommunityInvitations::class)->accept($people[2], $invitation);
    expect($this->community->users()->count())->toBe(6)->and($this->community->getMemberById($people[2]->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
})->with('no plans');

test('nothing counts the people of a community: not a door, not a join, not a role, not an invitation', function (Closure $noPlans) {
    $noPlans();
    config('plans.plans') === null || config()->set(['plans.plans.0.limits.members' => 1, 'plans.plans.0.limits.team' => 0]);
    $this->community->forceFill(['visibility' => 'public', 'join_policy' => 'open'])->save();
    Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Public]);
    $link = InviteLink::factory()->create(['community_id' => $this->community->id]);
    $people = User::factory()->withUserProfile()->count(3)->create()->all();
    $counted = [];
    DB::listen(static function ($query) use (&$counted): void {
        if (preg_match('/^select count\(\*\) as "?aggregate"? from (\(select .* from )?"community_members"/', $query->sql) === 1) {
            $counted[] = $query->sql;
        }
    });

    noPlanPage('outsider', route('communities.show', ['communitySlug' => $this->community->slug]));
    newBrowser();
    $this->get(route('communities.show', ['communitySlug' => $this->community->slug]))->assertOk();
    $this->get(route('invite-links.open', ['inviteLinkToken' => $link->token]));
    $this->get(route('invite-links.show'))->assertOk();
    app(JoinsCommunities::class)->join($people[0], $this->community->fresh());
    app(JoinsCommunitiesThroughInviteLinks::class)->join($people[1], $link->token);
    $invitation = app(InvitesCommunityMembers::class)->invite($this->c['owner'], $this->community, ['email' => $people[2]->email, 'role' => 'moderator']);
    app(AcceptsCommunityInvitations::class)->accept($people[2], $invitation);
    app(UpdatesCommunityMemberRoles::class)->update($this->c['owner'], $this->community, $people[0]->cuid, ['role' => 'admin']);
    expect($counted)->toBe([])->and($this->community->users()->count())->toBe(6);
})->with('no plans');

test('no message about the members exists: no row, no question to its table, no line, no email and no switch', function (Closure $noPlans) {
    $noPlans();
    config('plans.plans') === null || config()->set(['plans.plans.0.limits.members' => 5, 'plans.plans.0.limits.team' => 0]);
    Mail::fake();
    $this->community->forceFill(['visibility' => 'public', 'join_policy' => 'open'])->save();
    $asked = [];
    DB::listen(static function ($query) use (&$asked): void {
        if (str_contains($query->sql, 'member_alerts')) {
            $asked[] = $query->sql;
        }
    });
    foreach (User::factory()->withUserProfile()->count(4)->create() as $person) {
        app(JoinsCommunities::class)->join($person, $this->community->fresh());
    }
    $this->actingAs($this->c['owner']);
    $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->assertJsonCount(0, 'data');
    $settings = $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS))->assertOk()->json('data');
    $status = $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_STATUS))->assertOk()->json('data');
    expect($asked)->toBe([])
        ->and(Notification::factory()->make()->toResource()->resolve()['target'])->not->toHaveKey('member_alert_cuid')
        ->and(array_keys($settings['groups']))->toBe(['replies_and_mentions', 'direct_messages'])
        ->and(array_column($status['email_choices'], 'group'))->toBe(['replies_and_mentions', 'direct_messages', 'important_news', 'weekly_summary', 'events'])
        ->and($this->patchJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS), ['groups' => ['member_places' => false]])->assertStatus(400)->json('message'))
        ->toBe($this->patchJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS), ['groups' => ['a_word' => false]])->assertStatus(400)->json('message'))
        ->and(DB::table('member_alerts')->count())->toBe(0);
    Mail::assertNothingOutgoing();
})->with('no plans');

test('an event and its live room have the keys of today, for each reader', function (Closure $noPlans) {
    $events = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = Event::factory()->inSpace($events)->hostedBy($this->c['member'])->withRoom()->create(['starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
    $noPlans();
    $slug = ['communitySlug' => $this->community->slug, 'spaceSlug' => $events->slug];
    foreach (['owner', 'admin', 'member'] as $role) {
        foreach ([route('events.create', $slug), route('events.edit', [...$slug, 'eventSlug' => $event->slug])] as $address) {
            $props = noPlanPage($role, $address)['props'];
            // One key is new, also without plans: the size of the own room of an event
            expect($props)->not->toHaveKey('closed_gates', message: $address)
                ->and(array_keys($props['rooms']))->toBe(['max_people', 'longest_minutes', 'own_people']);
        }
        expect(array_keys(roomCall('GET', '', $role, event: $event)->assertOk()->json('data')))->toBe(['open', 'session', 'opened_at', 'opens_at', 'closes_at', 'closes_because', 'ended_at', 'ended_because', 'max_people', 'can_join', 'can_run', 'can_moderate', 'turned_off', 'access_ends_at', 'people']);
    }
})->with('no plans');

test('nothing that a person reads says that there could be a plan', function (Closure $noPlans) {
    $noPlans();
    $home = route('communities.show', ['communitySlug' => $this->community->slug]);
    $settings = route('communities.settings', ['communitySlug' => $this->community->slug]);

    foreach (['member' => [$home, route('dashboard')], 'owner' => [$home, $settings, route('communities.storage', ['communitySlug' => $this->community->slug]), route('dashboard'), route('api-tokens.index')]] as $role => $addresses) {
        foreach ($addresses as $address) {
            $page = noPlanPage($role, $address);
            // A word that starts with "plan", also inside a key: canViewPlan, plan_key, plans:read
            expect((string) json_encode($page))->not->toMatch('/(?<![a-z])plans?(?![a-z])|[a-z]Plans?(?![a-z])/', "{$address} as {$role}")
                ->and($page['props']['features'])->toBe(['programs', 'cohorts', 'rooms']);
        }
    }
    expect($this->getJson('/'.ApiRoutes::BASE_PATH.'/'.ApiRoutes::FEATURES)->assertOk()->json('data.features'))->toBe(['programs', 'cohorts', 'rooms']);
})->with('no plans');

test('no ability of a token is about a plan, also for an administrator of the instance', function (Closure $noPlans) {
    $noPlans();
    config()->set('communities.reserved_names_owners', [$this->c['owner']->email]);
    $tokens = noPlanPage('owner', route('api-tokens.index'))['props'];
    foreach (['availablePermissions', 'defaultPermissions', 'offPermissions'] as $list) {
        expect(array_filter($tokens[$list], static fn (string $ability): bool => str_starts_with($ability, 'instance:') || str_starts_with($ability, 'plan')))->toBe([], $list);
    }
    expect($tokens['availablePermissions'])->toBe(array_values(array_filter(Jetstream::$permissions, static fn (string $ability): bool => ! str_starts_with($ability, 'instance:'))));
})->with('no plans');

test('the export of a community has only a plan that is stored, and the one of a person has none', function (Closure $noPlans) {
    $noPlans();
    // The data of a feature that is off stays in the export (ADR 0087)
    $stored = $this->community->fresh()->plan_key !== null;
    Storage::fake('local');
    foreach ([['communities:export', ['slug' => $this->community->slug]], ['users:export', ['email' => $this->c['owner']->email]]] as [$command, $arguments]) {
        expect(Artisan::call($command, $arguments))->toBe(0);
        $path = trim(Artisan::output());
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $withPlan = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (preg_match('/(?<![a-z])plans?(?![a-z])|_plan|plan_/i', (string) $zip->getFromIndex($index)) === 1) {
                $withPlan[] = $zip->getNameIndex($index);
            }
        }
        if ($command === 'communities:export' && $stored) {
            expect(json_decode((string) $zip->getFromName('community.json'), true)['community']['plan']['key'])->toBe('acorn');
        } else {
            expect($withPlan)->toBe([], $command);
        }
        $zip->close();
    }
})->with('no plans');

test('no page and no address about a plan exists, for nobody', function (Closure $noPlans) {
    $grant = CommunityPlanGrant::query()->create(['community_id' => $this->community->id, 'plan_key' => 'oak', 'reason' => 'Pilot', 'starts_on' => now()->toDateString()]);
    $this->c['administrator'] = User::factory()->withUserProfile()->create();
    config()->set('communities.reserved_names_owners', [$this->c['administrator']->email]);
    $noPlans();
    $api = '/'.ApiRoutes::BASE_PATH;
    $calls = [
        ['GET', '/community/'.$this->community->slug.'/settings/plan', '/community/'.$this->community->slug.'/settings/plam'],
        ['GET', "{$api}/communities/{$this->community->cuid}/plan", "{$api}/communities/{$this->community->cuid}/plam"],
        ['GET', "{$api}/instance/communities/{$this->community->cuid}/plan-grants", "{$api}/no-such-thing"],
        ['POST', "{$api}/instance/communities/{$this->community->cuid}/plan-grants", "{$api}/no-such-thing"],
        ['DELETE', "{$api}/instance/communities/{$this->community->cuid}/plan-grants/{$grant->cuid}", "{$api}/no-such-thing"],
    ];
    // What an answer tells, without its own address and what each answer has for itself
    $tells = static function (TestResponse $answer): array {
        $body = $answer->json();
        unset($body['url'], $body['props']['ziggy'], $body['props']['statistics']);
        $headers = array_diff_key($answer->headers->all(), array_flip(['date', 'content-security-policy', 'set-cookie']));
        ksort($headers);

        return [$answer->status(), $body, $headers];
    };

    foreach (['visitor', 'member', 'moderator', 'admin', 'owner', 'outsider', 'administrator'] as $role) {
        foreach ($calls as [$method, $address, $unknown]) {
            $ask = function (string $path) use ($role, $method): TestResponse {
                newBrowser();
                cache()->store()->flush();
                $test = $role === 'visitor' ? $this : $this->actingAs(User::query()->findOrFail($this->c[$role]->id), 'web');

                return str_starts_with($path, '/api/') ? $test->json($method, $path, ['plan' => 'oak', 'reason' => 'Pilot'])
                    : $test->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]);
            };
            [$status, $body, $headers] = $tells($ask($address));
            [$unknownStatus, $unknownBody, $unknownHeaders] = $tells($ask($unknown));
            // A route of a feature that is off knows who is signed in, so no browser stores its answer (#1908)
            $isStored = ! str_contains($address, '/instance/') && str_starts_with($address, '/api/') && $role !== 'visitor';
            expect($status)->toBe(404, "{$method} {$address} as {$role}")->and($unknownStatus)->toBe(404)
                ->and($body)->toBe($unknownBody, "{$method} {$address} as {$role}")
                ->and($headers)->toBe([...$unknownHeaders, ...$isStored ? ['cache-control' => ['no-store, private']] : []], "{$method} {$address} as {$role}");
        }
    }
    expect($grant->refresh()->ended_at)->toBeNull()->and(CommunityPlanGrant::query()->count())->toBe(1);
})->with('no plans');
