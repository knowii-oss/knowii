<?php

use App\Actions\Communities\TransferCommunityOwnership;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Communities\TransfersCommunityOwnership;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Retention\PrunesExpiredData;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiNotificationKind;
use App\Events\Communities\OwnershipOfferChanged;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Events\Notifications\NotificationsChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Jobs\EndLiveConnections;
use App\Jobs\TellAboutOwnershipOffer;
use App\Mail\CommunityOwnershipTransferred;
use App\Mail\OwnershipAnswered;
use App\Mail\OwnershipAsked;
use App\Mail\OwnershipQuestionSent;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\Notification;
use App\Models\OwnershipOffer;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\NotificationMailGate;
use App\Support\OwnershipOffers;
use App\Support\SpaceTree;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Laravel\Sanctum\Sanctum;

/*
 * The question of the owner to a member: "Do you want to become the owner?" (#1910, ADR 0035). What a yes changes is in
 * TransferCommunityOwnershipTest.
 */

const QUESTION_NOW = '2026-12-30 14:05:27.4';
const QUESTION_END = '2027-01-06T14:06:00.000000Z';
const QUESTION_PASSWORD = 'Another-new-password-of-2026!';
const QUESTION_LOCK = '/from "communities" .* for no key update$/';

/**
 * The questions that wait for an answer
 *
 * @return Builder<OwnershipOffer>
 */
function openQuestions(): Builder
{
    return OwnershipOffer::query()->whereNotNull('user_id')->where('ends_at', '>', now());
}

/**
 * The messages about a question without an answer that this person has
 *
 * @return list<string>
 */
function unansweredLines(User $person): array
{
    newBrowser();
    $lines = test()->actingAs(User::query()->findOrFail($person->id))->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');

    return collect($lines)->where('kind', KnowiiNotificationKind::OwnershipUnanswered->value)->pluck('message')->values()->all();
}

beforeEach(function () {
    $this->travelTo(QUESTION_NOW);
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['name' => 'Writers Club']);
    $this->c['owner']->forceFill(['name' => 'Mara Keller'])->save();
    $this->c['member']->forceFill(['name' => 'Ada Lind'])->save();
    Mail::fake();
});

/**
 * One request of this person with a new browser. `asks`, `reads`, `ends` (takes back, or says no) and `accepts`
 *
 * @param  array<string, mixed>  $more  More of the body
 */
function ownerQuestion(string $act, User $person, ?User $member = null, array $more = []): TestResponse
{
    newBrowser();
    [$method, $address, $body] = match ($act) {
        'asks' => ['POST', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, ['member' => ($member ?? test()->c['member'])->cuid, 'password' => 'password', ...$more]],
        'reads' => ['GET', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, []],
        'ends' => ['DELETE', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [...questionOf(test()->community), ...$more]],
        'accepts' => ['POST', ApiRoutes::COMMUNITY_OWNERSHIP_OFFER_ACCEPTANCE, [...questionOf(test()->community), ...$more]],
    };

    return test()->actingAs(User::query()->findOrFail($person->id))->json($method, ApiRoutes::path($address, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]), $body);
}

/**
 * The account gets this password, by a change or by the link of a reset
 */
function newPasswordOf(User $user, string $how): void
{
    $password = ['password' => QUESTION_PASSWORD, 'password_confirmation' => QUESTION_PASSWORD];
    $how === 'change'
        ? app(UpdatesUserPasswords::class)->update($user->fresh(), ['current_password' => 'password', ...$password])
        : app(ResetsUserPasswords::class)->reset($user->fresh(), $password);
}

/**
 * The owner, and the role of each other person
 *
 * @return array{int, array<int, string>}
 */
function ownersAndRoles(): array
{
    return [test()->community->fresh()->owner_id, DB::table('community_members')->where('community_id', test()->community->id)->orderBy('user_id')->pluck('role', 'user_id')->all()];
}

test('the owner asks a member: both read the question, the member gets an email, and nothing of the community changes', function () {
    Event::fake([CommunityMembersChanged::class]);
    $before = ownersAndRoles();

    $question = ownerQuestion('asks', $this->c['owner'])->assertCreated()->json('data');
    expect($question)->toHaveKeys(['owner.name', 'member.cuid'])->and(['offer' => $question['cuid']])->toBe(questionOf($this->community))->and($question['owner']['name'])->toBe('Mara Keller')->and($question['member']['cuid'])->toBe($this->c['member']->cuid)
        ->and($question['accept_member_role'])->toBeFalse()->and($question['ends_at'])->toBe(QUESTION_END)
        // Facts about the account of the member
        ->and($question)->not->toHaveKeys(['refusal'])->and($question)->not->toHaveKeys(['owned_max'])
        ->and((string) json_encode($question))->not->toContain($this->c['member']->email);

    ownerQuestion('reads', $this->c['owner'])->assertOk()->assertExactJson(['type' => 'success', ...ownerQuestion('reads', $this->c['owner'])->json(), 'data' => $question]);
    ownerQuestion('reads', $this->c['member'])->assertOk()->assertJsonPath('data', [...$question, 'refusal' => null, 'owned_max' => 10]);
    expect(ownersAndRoles())->toBe($before);
    Event::assertNotDispatched(CommunityMembersChanged::class);
    Mail::assertQueued(OwnershipAsked::class, fn (OwnershipAsked $mail): bool => $mail->reader->is($this->c['member']) && $mail->owner->is($this->c['owner']));
    // The owner hears of a question that is asked with their account
    Mail::assertQueued(OwnershipQuestionSent::class, fn (OwnershipQuestionSent $mail): bool => $mail->reader->is($this->c['owner']) && $mail->member === $this->c['member']->cuid);
    Mail::assertQueuedCount(2);
    // The log of the emails has it
    expect(DB::table('mail_deliveries')->pluck('user_id')->all())->toBe([$this->c['owner']->id, $this->c['member']->id]);
});

test('nobody else reads the question, or answers it', function (string $who, int $read, int $answer) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $before = ownersAndRoles();

    ownerQuestion('reads', $this->c[$who])->assertStatus($read);
    ownerQuestion('accepts', $this->c[$who])->assertStatus($answer);
    if ($who !== 'owner') {
        ownerQuestion('ends', $this->c[$who])->assertStatus($answer);
    }
    expect(ownersAndRoles())->toBe($before)->and(OwnershipOffer::query()->count())->toBe(1);
})->with([
    // As when there is no question
    'an admin' => ['admin', 404, 409],
    'a moderator' => ['moderator', 404, 409],
    'a person who is not a member' => ['outsider', 403, 403],
    'the owner says no yes' => ['owner', 200, 409],
]);

test('the pages show the question to the two people only', function () {
    $home = fn (User $person): mixed => $this->actingAs(User::query()->findOrFail($person->id))->get(route('communities.show', ['communitySlug' => $this->community->slug]))->assertOk()->viewData('page')['props']['ownershipOffer'];
    $settings = fn (User $person): mixed => $this->actingAs(User::query()->findOrFail($person->id))->get(route('communities.settings', ['communitySlug' => $this->community->slug]))->assertOk()->viewData('page')['props']['ownershipOffer'];
    expect($home($this->c['member']))->toBeNull()->and($settings($this->c['owner']))->toBeNull();
    ownerQuestion('asks', $this->c['owner'])->assertCreated();

    expect($home($this->c['member']))->toMatchArray(['accept_member_role' => false, 'refusal' => null, 'owned_max' => 10])
        ->and($settings($this->c['owner'])['member']['name'])->toBe('Ada Lind')
        // The owner reads it in the settings
        ->and($home($this->c['owner']))->toBeNull()->and($home($this->c['admin']))->toBeNull()->and($settings($this->c['admin']))->toBeNull();

    // An admin who is asked answers on the page of the community, also with the settings open to them
    ownerQuestion('ends', $this->c['owner'])->assertNoContent();
    ownerQuestion('asks', $this->c['owner'], $this->c['admin'])->assertCreated();
    expect($home($this->c['admin']))->toMatchArray(['refusal' => null])->and($settings($this->c['admin']))->toBeNull();
});

test('a question belongs to one community, and ends with the leave of its person from this one only', function () {
    $asked = $this->community;
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $question = questionOf($asked);
    $this->community = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    $this->community->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);

    ownerQuestion('reads', $this->c['owner'])->assertNotFound();
    ownerQuestion('accepts', $this->c['member'], more: $question)->assertConflict();
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    expect(OwnershipOffer::query()->count())->toBe(2)->and(Community::query()->where('owner_id', $this->c['owner']->id)->count())->toBe(2);

    app(LeavesCommunities::class)->leave($this->c['member']->fresh(), $this->community);
    app(LeavesCommunities::class)->leave($this->c['moderator']->fresh(), $asked);
    expect(openQuestions()->sole()->community_id)->toBe($asked->id);
});

test('one question at a time: the owner takes it back before the next one', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    foreach ([$this->c['member'], $this->c['admin']] as $person) {
        ownerQuestion('asks', $this->c['owner'], $person)->assertConflict()->assertJsonPath('message', TransferCommunityOwnership::ASKED_ALREADY);
    }
    expect(OwnershipOffer::query()->sole()->user_id)->toBe($this->c['member']->id);

    ownerQuestion('ends', $this->c['owner'])->assertNoContent();
    // No email about it
    Mail::assertQueuedCount(2);
    ownerQuestion('accepts', $this->c['member'])->assertConflict()->assertJsonPath('message', TransferCommunityOwnership::OVER);
    ownerQuestion('ends', $this->c['owner'])->assertConflict();
    ownerQuestion('asks', $this->c['owner'], $this->c['admin'])->assertCreated();
});

test('a no leaves everything as it is, and the owner reads it', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $before = ownersAndRoles();
    Mail::fake();

    ownerQuestion('ends', $this->c['member'])->assertNoContent();
    expect(ownersAndRoles())->toBe($before)->and(openQuestions()->count())->toBe(0);
    Mail::assertQueued(OwnershipAnswered::class, fn (OwnershipAnswered $mail): bool => $mail->reader->is($this->c['owner']) && $mail->member->is($this->c['member']) && $mail->role === null);
    Mail::assertQueuedCount(1);
    ownerQuestion('ends', $this->c['member'])->assertConflict();
    ownerQuestion('reads', $this->c['owner'])->assertNotFound();
});

test('the open pages of the two people hear each change of the question, and nobody else learns that there is one', function (string $act, string $who, int $asks) {
    Event::fake([OwnershipOfferChanged::class, CommunityMembersChanged::class]);
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    if ($act !== 'asks') {
        ownerQuestion($act, $this->c[$who])->assertSuccessful();
    }

    $heard = Event::dispatched(OwnershipOfferChanged::class)->flatten(1);
    expect($heard->pluck('userCuid')->sort()->values()->all())->toBe(collect([$this->c['owner']->cuid, $this->c['member']->cuid])->pad(2 * $asks, null)->map(fn (?string $cuid, int $at): string => $cuid ?? $this->c[$at % 2 === 0 ? 'owner' : 'member']->cuid)->sort()->values()->all())
        ->and($heard[0]->broadcastWith())->toBe(['community_cuid' => $this->community->cuid])
        ->and($heard[0]->broadcastOn()[0]->name)->toBe('private-user.'.$this->c['owner']->cuid);
    // The members hear a change of the roles only
    Event::assertDispatchedTimes(CommunityMembersChanged::class, $act === 'accepts' ? 1 : 0);
})->with([['asks', 'owner', 1], ['ends', 'member', 2], ['ends', 'owner', 2], ['accepts', 'member', 2]]);

test('a question that ends without an answer gives the owner one message, and nobody an email', function (string $how) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    Mail::fake();
    Event::fake([OwnershipOfferChanged::class]);
    match ($how) {
        'time' => $this->travelTo('2027-01-06 14:06:00'),
        'leaves' => app(LeavesCommunities::class)->leave($this->c['member'], $this->community),
        'account' => app(DeletesUsers::class)->delete($this->c['member']->fresh()),
        default => newPasswordOf($this->c['owner'], $how),
    };
    foreach ([$how === 'time' ? 1 : 0, 0] as $told) {
        $this->artisan('ownership:settle')->expectsOutput('Questions about a new owner that ended without an answer: '.$told)->assertSuccessful();
    }

    $to = $how === 'account' ? '' : " to \u{2068}Ada Lind\u{2069}";
    expect(unansweredLines($this->c['owner']))->toBe(["Your question{$to} about a new owner of \u{2068}Writers Club\u{2069} ended without an answer. You can ask again."])
        ->and($how === 'account' ? [] : unansweredLines($this->c['member']))->toBe([])->and(unansweredLines($this->c['admin']))->toBe([])
        ->and(Event::dispatched(OwnershipOfferChanged::class)->flatten(1)->pluck('userCuid')->all())->toBe($how === 'account' ? [$this->c['owner']->cuid] : [$this->c['owner']->cuid, $this->c['member']->cuid]);
    Mail::assertNotQueued(OwnershipAnswered::class);

    // The settings say it, and a new question takes the words and the message away
    $ended = fn (string $who): ?array => ($offer = OwnershipOffers::ended($this->c[$who]->fresh(), $this->community->fresh())) === null ? null : [$offer->member?->name, $offer->said_no];
    expect($ended('owner'))->toBe([$how === 'account' ? null : 'Ada Lind', false])->and($ended('admin'))->toBeNull();
    ownerQuestion('asks', $this->c['owner'], $this->c['admin'], ['password' => in_array($how, ['change', 'reset'], true) ? QUESTION_PASSWORD : 'password'])->assertCreated();
    expect($ended('owner'))->toBeNull()->and(unansweredLines($this->c['owner']))->toBe([]);
})->with(['time', 'leaves', 'account', 'change', 'reset']);

test('the message comes once and the open pages hear it, also when the job runs again, and a new question takes it from them', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $this->travel(8)->days();
    Event::fake([OwnershipOfferChanged::class, NotificationsChanged::class]);
    $question = OwnershipOffer::query()->sole()->id;
    expect(OwnershipOffers::tell($question))->toBeTrue()->and(OwnershipOffers::tell($question))->toBeFalse();
    (new TellAboutOwnershipOffer($question))->handle();

    $line = Notification::query()->sole();
    $heard = fn () => Event::dispatched(NotificationsChanged::class)->flatten(1)->map(fn (NotificationsChanged $event): array => [$event->userCuid, $event->notificationCuid])->all();
    expect($heard())->toBe([[$this->c['owner']->cuid, $line->cuid]]);
    Event::assertDispatchedTimes(OwnershipOfferChanged::class, 2);

    // The list and the card "Catch up" have the whole sentence, and the question that the line is about
    newBrowser();
    $this->actingAs($this->c['owner']->fresh());
    $words = "Your question to \u{2068}Ada Lind\u{2069} about a new owner of \u{2068}Writers Club\u{2069} ended without an answer. You can ask again.";
    $catchUp = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?since='.now()->subDay()->toDateString())->assertOk()->json('data.lines');
    expect(collect($catchUp)->firstWhere('kind', 'needs_you'))->toMatchArray(['message' => $words, 'title' => null, 'author' => null])
        ->and($this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->json('data.0.target.ownership_offer_cuid'))->toBe($line->ownershipOffer->cuid);

    // The line goes: the list reads itself again, and nothing is new in it
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    expect($heard())->toBe([[$this->c['owner']->cuid, $line->cuid], [$this->c['owner']->cuid, null]]);
});

test('a new owner has a line about it, and nobody else has one', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    Event::fake([NotificationsChanged::class]);
    ownerQuestion('accepts', $this->c['member'])->assertSuccessful();

    $line = Notification::query()->sole();
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->c['member']->cuid && $event->notificationCuid === $line->cuid);
    newBrowser();
    $this->actingAs($this->c['member']->fresh());
    $list = fn (): array => $this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');
    expect($list()[0])->toMatchArray(['kind' => 'ownership_received', 'level' => 1, 'reason' => 'manages_community', 'read_at' => null])
        ->and($list()[0]['message'])->toBe("You are the owner of \u{2068}Writers Club\u{2069} now. \u{2068}{$this->c['owner']->name}\u{2069} gave it to you.")
        // The card "Catch up" leads to the settings too, and not to the question that it asks somebody
        ->and($this->getJson("/api/v1/communities/{$this->community->cuid}/catch-up?since=".now()->subDay()->toDateString())->assertOk()->json('data.lines.0'))
        ->toMatchArray(['notification_kind' => 'ownership_received', 'message' => $list()[0]['message'], 'event_change' => null, 'access' => null]);

    // It stays with the days and the jobs, and the owner before reads nothing about a question without an answer
    expect(OwnershipOffer::query()->sole()->told_at)->not->toBeNull();
    $this->travel(3)->days();
    Artisan::call('ownership:settle');
    expect($list())->toHaveCount(1)->and(unansweredLines($this->c['owner']))->toBe([])
        ->and(OwnershipOffers::ended($this->c['owner']->fresh(), $this->community->fresh()))->toBeNull()
        ->and(OwnershipOffers::ended($this->c['member']->fresh(), $this->community->fresh()))->toBeNull();

    // Their own question to another member takes it away
    ownerQuestion('asks', $this->c['member'], $this->c['admin'])->assertCreated();
    expect(Notification::query()->count())->toBe(0);
});

test('the line of a new owner goes with its question: when the owner before deletes the account, and with the daily deletion', function (Closure $ends) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    ownerQuestion('accepts', $this->c['member'])->assertSuccessful();
    expect(Notification::query()->count())->toBe(1);

    $ends($this->c['owner']->fresh());
    newBrowser();
    $this->actingAs($this->c['member']->fresh())->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->assertJsonCount(0, 'data');
    expect(OwnershipOffer::query()->count())->toBe(0);
})->with([
    'the account' => [fn (User $former) => app(DeletesUsers::class)->delete($former)],
    'the days' => [function () {
        test()->travel(Constants::OWNERSHIP_ENDS_DAYS + 1)->days();
        app(PrunesExpiredData::class)->prune();
    }],
]);

test('the end of a question is looked at every 5 minutes, on one server', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'ownership:settle'));
    expect([$event->expression, $event->withoutOverlapping, $event->onOneServer])->toBe(['*/5 * * * *', true, true]);
});

test('one run tells every owner whose question is over', function () {
    foreach ([$this->c, communityWithMembers()] as $c) {
        transferAsked($c['owner'], $c['community'], $c['member']);
    }
    $this->travel(8)->days();
    $this->artisan('ownership:settle')->expectsOutput('Questions about a new owner that ended without an answer: 2')->assertSuccessful();
});

test('a token reads the message with the ability of the communities only', function (array $abilities, int $count) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $this->travel(8)->days();
    $this->artisan('ownership:settle')->assertSuccessful();
    newBrowser();
    Sanctum::actingAs($this->c['owner']->fresh(), $abilities);

    expect($this->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->toHaveCount($count);
})->with(['without it' => [['notifications:read'], 0], 'with it' => [['notifications:read', 'communities:read'], 1]]);

test('an answer and a question that is taken back give no message, and the settings say a no only', function (string $act, string $who, ?array $ended) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    ownerQuestion($act, $this->c[$who])->assertSuccessful();
    $this->travel(8)->days();
    $this->artisan('ownership:settle')->expectsOutput('Questions about a new owner that ended without an answer: 0');

    newBrowser();
    $reader = $this->community->fresh()->owner;
    expect(unansweredLines($this->c['owner']))->toBe([])
        ->and($this->actingAs($reader)->get(route('communities.settings', ['communitySlug' => $this->community->slug]))->assertOk()->viewData('page')['props']['endedOwnershipOffer'])->toBe($ended);
})->with([['ends', 'member', ['member' => 'Ada Lind', 'said_no' => true]], ['ends', 'owner', null], ['accepts', 'member', null]]);

test('the owner of before a question that ended reads nothing about it', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    DB::table('communities')->where('id', $this->community->id)->update(['owner_id' => $this->c['outsider']->id]);
    $this->travel(8)->days();
    $this->artisan('ownership:settle');
    expect(DB::table('notifications')->count())->toBe(0);
});

test('each owner of a community keeps the day of their first join', function () {
    $this->community->forceFill(['created_at' => '2025-02-03 08:00:00'])->save();
    DB::table('community_members')->where('user_id', $this->c['member']->id)->update(['created_at' => '2026-05-06 09:00:00']);
    $days = function (): array {
        newBrowser();
        $people = $this->actingAs($this->c['admin']->fresh())->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data');
        $since = collect($people)->pluck('member_since', 'username')->map(fn (string $day): string => substr($day, 0, 10));

        return [$since[$this->c['owner']->username], $since[$this->c['member']->username]];
    };
    expect($days())->toBe(['2025-02-03', '2026-05-06']);

    transferAsked($this->c['owner'], $this->community, $this->c['member'])();
    expect($days())->toBe(['2025-02-03', '2026-05-06']);
    // In the order of the list, and in the navigation: content from before the first join is not new for the owner of now
    newBrowser();
    $newest = $this->actingAs($this->c['member']->fresh())->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBERS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]).'?sort=newest')->assertOk()->json('data.*.username');
    expect(array_values(array_intersect($newest, [$this->c['owner']->username, $this->c['member']->username])))->toBe([$this->c['member']->username, $this->c['owner']->username]);
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create();
    $isNew = function (string $day) use ($space): bool {
        $space->forceFill(['last_content_at' => $day])->save();

        return SpaceTree::for($this->community->fresh(), $this->c['member']->fresh())->flatMap->spaces->sole('id', $space->id)->getAttribute('has_new');
    };
    expect($isNew('2026-01-02 08:00:00'))->toBeFalse()->and($isNew('2026-07-02 08:00:00'))->toBeTrue();
    // And when the community comes back
    transferAsked($this->c['member']->fresh(), $this->community->fresh(), $this->c['owner']->fresh())();
    expect($days())->toBe(['2025-02-03', '2026-05-06']);
});

test('the details page names the person who asks, for the member who is asked only', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $by = fn (string $who): mixed => $this->actingAs($this->c[$who]->fresh())->get(route('communities.about', ['communitySlug' => $this->community->slug]))->assertOk()->viewData('page')['props']['askedToOwnBy'];
    expect($by('member'))->toBe('Mara Keller')->and($by('owner'))->toBeNull()->and($by('admin'))->toBeNull();
});

test('the question ends after 7 days, at the minute that the texts say, and a new one takes its place', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $before = ownersAndRoles();

    $this->travelTo('2027-01-06 14:05:59');
    ownerQuestion('reads', $this->c['member'])->assertOk();
    $this->travelTo('2027-01-06 14:06:00');
    foreach ([$this->c['member'], $this->c['owner']] as $person) {
        ownerQuestion('reads', $person)->assertNotFound();
        ownerQuestion('ends', $person)->assertConflict();
    }
    ownerQuestion('accepts', $this->c['member'])->assertConflict();
    expect(ownersAndRoles())->toBe($before);

    // Before the daily deletion too
    expect(OwnershipOffer::query()->count())->toBe(1);
    ownerQuestion('asks', $this->c['owner'], $this->c['admin'])->assertCreated();
    expect(OwnershipOffer::query()->sole()->user_id)->toBe($this->c['admin']->id);
});

test('the daily deletion takes a question 30 days after its end, and no open one', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    $prune = app(PrunesExpiredData::class);
    expect($prune->prune()['ownership_offers'])->toBe(0);
    $this->travelTo('2027-02-05 14:06:00');
    expect($prune->prune()['ownership_offers'])->toBe(0);
    $this->travelTo('2027-02-05 14:06:01');
    expect($prune->prune(true)['ownership_offers'])->toBe(1)->and(OwnershipOffer::query()->count())->toBe(1)
        ->and($prune->prune()['ownership_offers'])->toBe(1)->and(OwnershipOffer::query()->count())->toBe(0);
});

test('the question ends with the membership, and does not come back with it', function (string $how) {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    $other = communityWithMembers();
    transferAsked($other['owner'], $other['community'], $other['member']);
    match ($how) {
        'leaves' => app(LeavesCommunities::class)->leave($this->c['member'], $this->community),
        'removed' => app(RemovesCommunityMembers::class)->remove($this->c['admin'], $this->community, $this->c['member']->cuid, []),
    };
    $this->community->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);

    ownerQuestion('accepts', $this->c['member'])->assertConflict();
    ownerQuestion('reads', $this->c['member'])->assertNotFound();
    // The question of another community stays
    expect(openQuestions()->sole()->community_id)->toBe($other['community']->id);
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
})->with(['leaves', 'removed']);

test('the question ends with each of the two accounts', function (string $who) {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    app(DeletesUsers::class)->delete($this->c[$who]->fresh());

    expect(openQuestions()->count())->toBe(0)->and(Community::query()->whereKey($this->community->id)->exists())->toBe($who === 'member');
})->with(['member', 'owner']);

test('a new password of the owner ends each question of the account, and no question to the account', function (string $how) {
    $second = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    $second->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);
    $other = communityWithMembers();
    $other['community']->users()->attach($this->c['owner'], ['role' => KnowiiCommunityMemberRole::Member]);
    $yes = [transferAsked($this->c['owner'], $this->community, $this->c['member']), transferAsked($this->c['owner'], $second, $this->c['member'])];
    transferAsked($other['owner'], $other['community'], $this->c['owner']);

    newPasswordOf($this->c['owner'], $how);

    expect(openQuestions()->sole()->community_id)->toBe($other['community']->id)
        ->and($yes[0])->toThrow(ConflictException::class, TransferCommunityOwnership::OVER)->and($yes[1])->toThrow(ConflictException::class, TransferCommunityOwnership::OVER)
        ->and($this->community->fresh()->owner_id)->toBe($this->c['owner']->id);
    // The owner asks again with the password of now
    ownerQuestion('asks', $this->c['owner'], more: ['password' => QUESTION_PASSWORD])->assertCreated();
})->with(['change', 'reset']);

test('a request that read the account before its new password asks nobody', function () {
    $before = $this->c['owner']->fresh();
    newPasswordOf($this->c['owner'], 'reset');
    Mail::fake();

    expect(fn () => app(TransfersCommunityOwnership::class)->ask($before, $this->community, ['member' => $this->c['member']->cuid, 'password' => 'password']))->toThrow(ValidationException::class, __('auth.password'))
        ->and(OwnershipOffer::query()->count())->toBe(0)->and(RateLimiter::attempts('ownership-questions:'.$before->id))->toBe(0);
    Mail::assertNothingQueued();
});

test('an act and the delivery row of its email are one change', function (string $act) {
    if ($act !== 'asks') {
        ownerQuestion('asks', $this->c['owner'])->assertCreated();
    }
    [$before, $question] = [ownersAndRoles(), questionOf($this->community)];
    Mail::fake();
    DB::beforeExecuting(static function (string $query): void {
        str_starts_with($query, 'insert into "mail_deliveries"') && throw new RuntimeException('No row');
    });

    expect(ownerQuestion($act, $this->c[$act === 'asks' ? 'owner' : 'member'])->status())->toBe(500)
        ->and(ownersAndRoles())->toBe($before)->and(questionOf($this->community))->toBe($question);
    Mail::assertNothingQueued();
})->with(['asks', 'accepts', 'ends']);

test('the question of an owner of before is over', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    DB::table('communities')->where('id', $this->community->id)->update(['owner_id' => $this->c['outsider']->id]);

    ownerQuestion('reads', $this->c['member'])->assertNotFound();
    ownerQuestion('accepts', $this->c['member'])->assertConflict();
    ownerQuestion('asks', $this->c['outsider'], $this->c['admin'])->assertCreated();
});

test('with the yes, the new owner accepts the agreement of the instance of now', function (?string $text, ?string $version) {
    $this->community->forceFill(['dpa_accepted_at' => now()->subYear(), 'dpa_version' => '2025-01-01'])->save();
    $this->useLegalFolder($text === null ? [] : ['dpa.md' => $text]);
    transferAsked($this->c['owner'], $this->community, $this->c['member'])();

    $community = $this->community->fresh();
    expect($community->dpa_version?->toDateString())->toBe($version)->and($community->dpa_accepted_at?->toDateString())->toBe($text === null ? null : '2026-12-30');
})->with([
    'with an agreement' => ["---\ntitle: Agreement\nupdated: 2026-11-04\n---\n\n# Agreement\n", '2026-11-04'],
    'without one' => [null, null],
]);

test('the card says before the press why the member cannot say yes, and the yes says the same', function (string $what, string $words) {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    if ($what === 'the limit') {
        config()->set('communities.max_owned', 1);
        $own = Community::factory()->create(['owner_id' => $this->c['member']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    } else {
        // The team got full after the question
        plansConfigured();
        config()->set('plans.plans.0.limits.team', 2);
        DB::table('communities')->update(['plan_key' => 'acorn']);
    }
    $before = ownersAndRoles();

    ownerQuestion('reads', $this->c['member'])->assertOk()->assertJsonPath('data.refusal', $words);
    ownerQuestion('accepts', $this->c['member'])->assertUnprocessable()->assertJsonPath('category', 'business')->assertJsonPath('message', $words);
    expect(ownersAndRoles())->toBe($before);

    // The question stays open, so it works when the reason is gone
    $what === 'the limit' ? $own->delete() : config()->set('plans.plans.0.limits.team', 3);
    ownerQuestion('reads', $this->c['member'])->assertJsonPath('data.refusal', null);
    ownerQuestion('accepts', $this->c['member'])->assertOk();
    expect($this->community->fresh()->owner_id)->toBe($this->c['member']->id);
})->with([
    'the limit' => ['the limit', 'You own 1 community, which is the most that one account can own here. You can say yes when you own fewer.'],
    'the team' => ['the team', "The team has no free place for \u{2068}Mara Keller\u{2069} at the moment. Ask them to take the question back and to ask you again."],
]);

test('an admin who is asked leaves their place in a full team to the owner before', function () {
    plansConfigured();
    config()->set('plans.plans.0.limits.team', 2);
    DB::table('communities')->update(['plan_key' => 'acorn']);
    // The admin and the moderator have both places
    ownerQuestion('asks', $this->c['owner'])->assertBadRequest()->assertJsonStructure(['errors' => ['accept_member_role']]);
    ownerQuestion('asks', $this->c['owner'], $this->c['admin'])->assertCreated();

    ownerQuestion('reads', $this->c['admin'])->assertOk()->assertJsonPath('data.refusal', null);
    ownerQuestion('accepts', $this->c['admin'])->assertOk();
    expect($this->community->getMemberById($this->c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
});

test('an account without a limit reads no number', function () {
    config()->set('communities.max_owned', 0);
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    ownerQuestion('reads', $this->c['member'])->assertJsonPath('data.owned_max', null);
    // The limit is not for a person who runs the instance
    config()->set('communities.max_owned', 4);
    ownerQuestion('reads', $this->c['member'])->assertJsonPath('data.owned_max', 4);
    config()->set('communities.reserved_names_owners', [mb_strtolower($this->c['member']->email)]);
    ownerQuestion('reads', $this->c['member'])->assertJsonPath('data.owned_max', null);
});

test('of two reasons, the person reads first the one that is about them', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    config()->set('communities.max_owned', 1);
    Community::factory()->create(['owner_id' => $this->c['member']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    plansConfigured();
    config()->set('plans.plans.0.limits.team', 2);
    DB::table('communities')->update(['plan_key' => 'acorn']);
    expect(ownerQuestion('reads', $this->c['member'])->assertOk()->json('data.refusal'))->toStartWith('You own 1 community,');
});

test('a token reads the question with communities:read, and ends it with communities:write', function () {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $path = ApiRoutes::path(ApiRoutes::COMMUNITY_OWNERSHIP_OFFER, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    newBrowser();
    Sanctum::actingAs($this->c['member'], ['communities:read']);
    $this->getJson($path)->assertOk();
    $this->deleteJson($path, questionOf($this->community))->assertForbidden();
    Sanctum::actingAs($this->c['member'], ['communities:write']);
    $this->getJson($path)->assertForbidden();
    $this->deleteJson($path, questionOf($this->community))->assertNoContent();
});

test('the emails of a question, a yes and a no go to the queue with the change: a queue that refuses one keeps the state of before', function (string $act, int $refused) {
    Mail::swap(new MailManager(app()));
    config()->set('queue.default', 'database');
    $member = $this->c['member'];
    if ($act !== 'ask') {
        transferAsked($this->c['owner'], $this->community, $member);
    }
    DB::table('jobs')->delete();
    $state = fn (): array => [OwnershipOffer::query()->get(['cuid', 'said_no'])->toArray(), $this->community->fresh()->owner_id, DB::table('mail_deliveries')->count(), DB::table('jobs')->count()];
    $before = $state();
    $run = fn () => match ($act) {
        'ask' => transferAsked($this->c['owner'], $this->community, $member),
        'yes' => app(TransfersCommunityOwnership::class)->accept($member->fresh(), $this->community->fresh(), questionOf($this->community)),
        'no' => app(TransfersCommunityOwnership::class)->end($member->fresh(), $this->community->fresh(), questionOf($this->community)),
    };
    $queued = 0;
    $isBroken = true;
    DB::beforeExecuting(static function (string $query, array $bindings) use (&$queued, &$isBroken, $refused): void {
        if ($isBroken && str_starts_with($query, 'insert into "jobs"') && str_contains(implode(' ', $bindings), 'SendQueuedMailable') && ++$queued === $refused) {
            throw new RuntimeException('the queue is away');
        }
    });

    expect($run)->toThrow(RuntimeException::class, 'the queue is away')->and($state())->toBe($before);
    $isBroken = false;
    $run();
    expect(DB::table('jobs')->where('payload', 'like', '%SendQueuedMailable%')->count())->toBe($act === 'no' ? 1 : 2);
})->with(['the first email of a question' => ['ask', 1], 'the second email of a question' => ['ask', 2], 'the first email of a yes' => ['yes', 1], 'the second email of a yes' => ['yes', 2], 'the email of a no' => ['no', 1]]);

test('an account asks five times a day, and a refused question does not count and uses no recovery code', function () {
    $this->c['owner']->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['one', 'two', 'three', 'four', 'five', 'six'])), 'two_factor_confirmed_at' => now()])->save();
    foreach (['one', 'two', 'three', 'four', 'five'] as $code) {
        ownerQuestion('asks', $this->c['owner'], $this->c['owner'], ['code' => $code])->assertUnprocessable();
        ownerQuestion('asks', $this->c['owner'], more: ['code' => $code])->assertCreated();
        ownerQuestion('asks', $this->c['owner'], more: ['code' => 'six'])->assertConflict();
        ownerQuestion('ends', $this->c['owner'])->assertNoContent();
        $this->travel(2)->minutes();
    }
    // Also in another community of the same account
    $other = Community::factory()->create(['owner_id' => $this->c['owner']->id, 'visibility' => KnowiiCommunityVisibility::Private]);
    $other->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);
    [$first, $this->community] = [$this->community, $other];
    ownerQuestion('asks', $this->c['owner'], more: ['code' => 'six'])->assertUnprocessable()->assertJsonPath('message', 'You asked 5 times today. You can ask again tomorrow.')
        // Not a refusal of the member
        ->assertJsonPath('errors.questions.0', 'You asked 5 times today. You can ask again tomorrow.');
    expect($this->c['owner']->fresh()->recoveryCodes())->toContain('six')->not->toContain('five');

    // The next owner has their own number
    $this->community = $first;
    DB::table('communities')->where('id', $first->id)->update(['owner_id' => $this->c['outsider']->id]);
    ownerQuestion('asks', $this->c['outsider'])->assertCreated();
    expect(Constants::OWNERSHIP_QUESTIONS_PER_DAY)->toBe(5);
});

test('after five questions, the next one can come 24 hours after the first one', function () {
    foreach (range(1, 5) as $question) {
        ownerQuestion('asks', $this->c['owner'])->assertCreated();
        ownerQuestion('ends', $this->c['owner'])->assertNoContent();
    }
    $this->travel(23)->hours();
    ownerQuestion('asks', $this->c['owner'])->assertUnprocessable();
    $this->travel(61)->minutes();
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
});

test('the question needs the password of the account, and a code that can be one', function () {
    ownerQuestion('asks', $this->c['owner'], more: ['code' => str_repeat('1', 65)])->assertBadRequest()->assertJsonStructure(['errors' => ['code']]);
    // An account of a sign-in provider sets a password first
    DB::table('users')->where('id', $this->c['owner']->id)->update(['password' => null]);
    ownerQuestion('asks', $this->c['owner'])->assertBadRequest()->assertJsonStructure(['errors' => ['password']]);
    expect(OwnershipOffer::query()->count())->toBe(0);
});

test('a personal community has no question', function () {
    $this->community->forceFill(['visibility' => KnowiiCommunityVisibility::Personal])->save();
    foreach (['asks', 'accepts', 'ends'] as $act) {
        ownerQuestion($act, $this->c['owner'])->assertForbidden();
    }
});

test('an answer is for the question that the person read, and never for a newer one', function (string $act, string $who) {
    $read = ownerQuestion('asks', $this->c['owner'])->assertCreated()->json('data.cuid');
    ownerQuestion('ends', $this->c['owner'])->assertNoContent();
    ownerQuestion('asks', $this->c['owner'], more: ['accept_member_role' => true])->assertCreated()->assertJsonPath('data.accept_member_role', true);
    $before = ownersAndRoles();

    ownerQuestion($act, $this->c[$who], more: ['offer' => $read])->assertConflict()->assertJsonPath('message', TransferCommunityOwnership::OVER);
    foreach ([null, '', ['x'], 7] as $noText) {
        ownerQuestion($act, $this->c[$who], more: ['offer' => $noText])->assertBadRequest()->assertJsonStructure(['errors' => ['offer']]);
    }
    expect(ownersAndRoles())->toBe($before)->and(OwnershipOffer::query()->count())->toBe(1);
})->with([['accepts', 'member'], ['ends', 'member'], ['ends', 'owner']]);

test('the yes reads the plan and the account of now, and not the ones of the page', function () {
    plansConfigured();
    config()->set('plans.plans.0.limits.team', 2);
    DB::table('communities')->update(['plan_key' => 'oak']);
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    [$person, $community, $question] = [User::query()->findOrFail($this->c['member']->id), $this->community->fresh(), questionOf($this->community)];
    $yes = fn () => app(TransfersCommunityOwnership::class)->accept($person, $community, $question);

    DB::table('communities')->update(['plan_key' => 'acorn']);
    expect($yes)->toThrow(BusinessException::class, 'The team has no free place for');
    DB::table('communities')->update(['plan_key' => 'oak']);
    DB::table('users')->where('id', $person->id)->update(['email_verified_at' => null]);
    expect($yes)->toThrow(BusinessException::class, 'Confirm your email address first.')->and(OwnershipOffer::query()->count())->toBe(1);

    // After the yes, the account of the request is the one of an owner
    DB::table('users')->where('id', $person->id)->update(['email_verified_at' => now()]);
    $person->load(['communities', 'ownedCommunities', 'accessGroups']);
    $yes();
    expect($person->ownedCommunities()->count())->toBe(1)->and($person->ownsCommunity($community))->toBeTrue()
        ->and(array_keys($person->getRelations()))->not->toContain('communities')->not->toContain('ownedCommunities')->not->toContain('accessGroups');
});

test('an owner before who becomes an admin gets no group of the new members', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Everybody', 'for_new_members' => true]);
    givesCommunity($this->c['owner'], $this->community, $this->c['member']);
    expect($this->community->getMemberById($this->c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin)->and($group->members()->count())->toBe(0);
});

test('what goes with a role changes for the owner before, and not for the person who says yes', function () {
    plansConfigured();
    config()->set('plans.plans.0.limits.team', 2);
    DB::table('communities')->update(['plan_key' => 'acorn']);
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Everybody', 'for_new_members' => true]);
    $yes = transferAsked($this->c['owner'], $this->community, $this->c['member'], ['accept_member_role' => true]);
    Queue::fake([EndLiveConnections::class]);
    Mail::fake();
    // The browser of the member sends the yes: the account of the request is not the owner before
    Auth::setUser(User::query()->findOrFail($this->c['member']->id));
    $yes();

    expect($group->members()->pluck('users.id')->all())->toBe([$this->c['owner']->id])
        ->and($this->community->getMemberById($this->c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Member);
    Queue::assertPushed(EndLiveConnections::class, 1);
    Queue::assertPushed(EndLiveConnections::class, fn (EndLiveConnections $job): bool => $job->userCuids === [$this->c['owner']->cuid]);
    Mail::assertQueued(OwnershipAnswered::class, fn (OwnershipAnswered $mail): bool => $mail->reader->is($this->c['owner']) && $mail->role === KnowiiCommunityMemberRole::Member);
    Mail::assertQueued(CommunityOwnershipTransferred::class, fn (CommunityOwnershipTransferred $mail): bool => $mail->reader->is($this->c['member']) && $mail->formerOwner->is($this->c['owner']) && $mail->formerOwnerRole === KnowiiCommunityMemberRole::Member);
});

test('the email of the question says who asks, what it means and until when, and does not go when the question is over', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    $mail = new OwnershipAsked($this->c['member']->fresh(), OwnershipOffer::query()->sole());
    $mail->assertHasSubject('Mara Keller asks you to become the owner of Writers Club');
    $mail->assertSeeInOrderInText([
        'Mara Keller asks you to become the owner of Writers Club.',
        'As the owner, you run the community and choose who helps you. You are responsible for the community and for the data of its members.',
        'Nothing changes before you say yes. You can answer until 6 January 2027, 14:06.',
        'You got this email because Mara Keller asked you. You cannot turn it off.',
    ]);
    $mail->assertSeeInHtml(route('communities.show', ['communitySlug' => $this->community->slug]).'#ownership');
    // The end is in the time zone of the reader
    $this->c['member']->forceFill(['time_zone' => 'Asia/Tokyo'])->save();
    (new OwnershipAsked($this->c['member']->fresh(), OwnershipOffer::query()->sole()))->assertSeeInText('You can answer until 6 January 2027, 23:06.');
    // A reader of the same year sees the year too
    $this->travelTo('2027-01-03 14:05:27');
    (new OwnershipAsked($this->c['member']->fresh(), OwnershipOffer::query()->sole()))->assertSeeInText('You can answer until 6 January 2027, 23:06.');
    $this->travelTo(QUESTION_NOW);
    expect($mail->refusal($this->c['member']->fresh()))->toBeNull();
    // An address that gets no email gets none of these
    $this->c['member']->forceFill(['email_verified_at' => null])->save();
    expect($mail->refusal($this->c['member']->fresh()))->toBe(NotificationMailGate::ADDRESS_NOT_VERIFIED);
    $this->c['member']->forceFill(['email_verified_at' => now()])->save();

    app(TransfersCommunityOwnership::class)->end($this->c['owner'], $this->community, questionOf($this->community));
    expect($mail->refusal($this->c['member']->fresh()))->toBe(OwnershipAsked::OVER);
    // A new question of the same owner has its own email
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    expect($mail->refusal($this->c['member']->fresh()))->toBe(OwnershipAsked::OVER);
});

test('the email to the owner says whom they asked and how to take it back, and does not go when the question is over', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    $owner = $this->c['owner']->fresh();
    $mail = new OwnershipQuestionSent($owner, OwnershipOffer::query()->sole(), $this->c['member']);
    $mail->assertHasSubject('You asked Ada Lind to become the owner of Writers Club');
    $mail->assertSeeInOrderInText([
        'You asked Ada Lind to become the owner of Writers Club.',
        'Nothing changes before Ada Lind says yes. The question ends on 6 January 2027, 14:06.',
        'After a yes, only the new owner can give the community back to you. Until then, you can take the question back in the settings of the community.',
        'You did not ask this? Take the question back, then change your password.',
        'Open the question',
        'You got this email because the question was asked with your account. You cannot turn it off.',
    ]);
    $mail->assertSeeInHtml(route('communities.settings', ['communitySlug' => $this->community->slug]).'#owner');
    // The end is in the time zone of the owner
    (new OwnershipQuestionSent($owner->fresh()->forceFill(['time_zone' => 'Asia/Tokyo']), OwnershipOffer::query()->sole(), $this->c['member']))->assertSeeInText('The question ends on 6 January 2027, 23:06.');
    expect($mail->refusal($owner))->toBeNull();
    $owner->forceFill(['email_verified_at' => null]);
    expect($mail->refusal($owner))->toBe(NotificationMailGate::ADDRESS_NOT_VERIFIED);
    $owner->forceFill(['email_verified_at' => now()]);

    app(TransfersCommunityOwnership::class)->end($this->c['owner'], $this->community, questionOf($this->community));
    expect($mail->refusal($owner))->toBe(OwnershipAsked::OVER);
});

test('the email of the answer says what the owner before is now', function (?KnowiiCommunityMemberRole $role, string $subject, string $words, string $address, string $button) {
    $mail = new OwnershipAnswered($this->c['owner']->fresh(), $this->community, $this->c['member']->fresh(), $role);
    $mail->assertHasSubject($subject);
    $mail->assertSeeInOrderInText([$subject.'.', $words, 'You got this email because you asked Ada Lind. You cannot turn it off.']);
    $mail->assertSeeInHtml('href="'.route($address, ['communitySlug' => $this->community->slug]).'"', false);
    $mail->assertSeeInText($button);
    $role === null || $mail->assertDontSeeInText('Open the settings of the community');
})->with([
    'no' => [null, 'Ada Lind does not want to become the owner of Writers Club', 'You are still the owner, and nothing changed. You can ask another member in the settings of the community.', 'communities.settings', 'Open the settings of the community'],
    'yes, and an admin' => [KnowiiCommunityMemberRole::Admin, 'Ada Lind is the owner of Writers Club now', 'You are an admin of the community now.', 'communities.show', 'Open the community'],
    'yes, and a member' => [KnowiiCommunityMemberRole::Member, 'Ada Lind is the owner of Writers Club now', 'You are a member of the community now, because the team had no free place.', 'communities.show', 'Open the community'],
]);

test('the email of the answer does not go when it is not true any more', function (?KnowiiCommunityMemberRole $role) {
    $gives = fn () => givesCommunity($this->c['owner'], $this->community, $this->c['admin']);
    if ($role !== null) {
        $gives();
    }
    $refusal = fn (): ?string => (new OwnershipAnswered($this->c['owner']->fresh(), $this->community->fresh(), $this->c['admin'], $role))->refusal($this->c['owner']->fresh());
    expect($refusal())->toBeNull();
    $this->c['owner']->forceFill(['email_verified_at' => null])->save();
    expect($refusal())->toBe(NotificationMailGate::ADDRESS_NOT_VERIFIED);
    $this->c['owner']->forceFill(['email_verified_at' => now()])->save();
    // The person who asked is something else before the send
    $role === null ? $gives() : $this->community->users()->detach($this->c['owner']);
    expect($refusal())->toBe(OwnershipAnswered::OUTDATED);
})->with(['no' => [null], 'yes' => [KnowiiCommunityMemberRole::Admin]]);

test('the email that says "you are an admin" does not go to a person who is a member by now', function () {
    givesCommunity($this->c['owner'], $this->community, $this->c['admin']);
    $mail = new OwnershipAnswered($this->c['owner']->fresh(), $this->community->fresh(), $this->c['admin'], KnowiiCommunityMemberRole::Admin);
    expect($mail->refusal($this->c['owner']->fresh()))->toBeNull();
    $this->community->users()->updateExistingPivot($this->c['owner']->id, ['role' => KnowiiCommunityMemberRole::Member]);
    expect((new OwnershipAnswered($this->c['owner']->fresh(), $this->community->fresh(), $this->c['admin'], KnowiiCommunityMemberRole::Admin))->refusal($this->c['owner']->fresh()))->toBe(OwnershipAnswered::OUTDATED);
});

test('the email that names the new owner does not go when the community has another owner by now', function () {
    givesCommunity($this->c['owner'], $this->community, $this->c['member']);
    $refusal = fn (): ?string => (new OwnershipAnswered($this->c['owner']->fresh(), $this->community->fresh(), $this->c['member'], KnowiiCommunityMemberRole::Admin))->refusal($this->c['owner']->fresh());
    expect($refusal())->toBeNull();
    givesCommunity($this->c['member'], $this->community, $this->c['admin']);
    expect($refusal())->toBe(OwnershipAnswered::OUTDATED)->and($this->community->getMemberById($this->c['owner']->id)?->role)->toBe(KnowiiCommunityMemberRole::Admin);
});

test('the delivery of an email about a question that is gone says so', function () {
    transferAsked($this->c['owner'], $this->community, $this->c['member']);
    $mail = unserialize(serialize(new OwnershipAsked($this->c['member']->fresh(), OwnershipOffer::query()->sole())));
    app(TransfersCommunityOwnership::class)->end($this->c['member'], $this->community, questionOf($this->community));
    // The job is still there: it holds no model of the question
    expect($mail->refusal($this->c['member']->fresh()))->toBe(OwnershipAsked::OVER)
        ->and(unserialize(serialize($mail))->question)->toBe($mail->question);
});

test('when the account of the person who is asked goes while the owner reads the question, there is no question', function (string $page) {
    ownerQuestion('asks', $this->c['owner'])->assertCreated();
    $goes = true;
    OwnershipOffer::retrieved(function (OwnershipOffer $offer) use (&$goes): void {
        if ($goes) {
            $goes = false;
            DB::table('users')->where('id', $offer->user_id)->delete();
        }
    });
    if ($page === 'api') {
        ownerQuestion('reads', $this->c['owner'])->assertNotFound();
    } else {
        $props = $this->actingAs($this->c['owner'])->get(route('communities.settings', ['communitySlug' => $this->community->slug]))->assertOk()->viewData('page')['props'];
        expect($props['ownershipOffer'])->toBeNull();
    }
    expect($goes)->toBeFalse();
})->with(['api', 'settings']);

test('the table holds one question for a community, and a question goes with each of the two accounts', function (string $who) {
    $row = static fn (Community $community, User $owner, User $member): OwnershipOffer => OwnershipOffer::query()->create(
        ['community_id' => $community->id, 'owner_id' => $owner->id, 'user_id' => $member->id, 'accept_member_role' => false, 'created_at' => now(), 'ends_at' => now()->addDays(7)]
    );
    $question = $row($this->community, $this->c['admin'], $this->c['member']);
    expect(fn () => DB::transaction(fn () => $row($this->community, $this->c['owner'], $this->c['member'])))->toThrow(UniqueConstraintViolationException::class);
    // A page gets the cuid and never a number of a row
    expect(array_keys($question->toArray()))->toContain('cuid')->not->toContain('id')->not->toContain('community_id')->not->toContain('owner_id')->not->toContain('user_id');

    DB::table('users')->where('id', $this->c[$who]->id)->delete();
    expect(OwnershipOffer::query()->count())->toBe($who === 'member' ? 1 : 0)->and(openQuestions()->count())->toBe(0)->and($this->community->fresh())->not->toBeNull();
})->with(['who asked' => 'admin', 'who was asked' => 'member']);

test('the way back of the migration keeps an open question and no other, and the way forward gives its columns again', function () {
    $of = fn (array $c): object => tap($c, fn () => transferAsked($c['owner'], $c['community'], $c['member']))['community'];
    [$open, $over, $gone] = [$of($this->c), $of(communityWithMembers()), $of(communityWithMembers())];
    DB::table('ownership_offers')->where('community_id', $over->id)->update(['ends_at' => now()->subMinute()]);
    DB::table('ownership_offers')->where('community_id', $gone->id)->update(['user_id' => null]);
    $this->artisan('ownership:settle')->assertSuccessful();
    expect(Notification::query()->count())->toBe(2);

    $migration = require database_path('migrations/2027_01_14_100000_tell_the_owner_about_a_question_without_an_answer.php');
    $migration->down();
    expect(DB::table('ownership_offers')->pluck('community_id')->all())->toBe([$open->id])
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(Schema::hasColumn('ownership_offers', 'said_no'))->toBeFalse()
        ->and(Schema::hasColumn('communities', 'owner_joined_at'))->toBeFalse();
    $migration->up();
    expect(OwnershipOffers::open($open->fresh())?->user_id)->toBe($this->c['member']->id)
        ->and(OwnershipOffer::query()->sole()->told_at)->toBeNull()
        ->and($open->fresh()->owner_joined_at)->toBeNull();
});

test('the exports of the two people and of the community have the open question', function () {
    Storage::fake('local');
    transferAsked($this->c['owner'], $this->community, $this->c['member'], ['accept_member_role' => true]);
    $read = static function (string $command, array $arguments, string $file): array {
        expect(Artisan::call($command, $arguments))->toBe(0);
        $zip = new ZipArchive;
        expect($zip->open(trim(Artisan::output())))->toBeTrue();

        return ['readme' => (string) $zip->getFromName('README.txt'), ...(array) json_decode((string) $zip->getFromName($file), true)];
    };
    $question = ['asked_by' => $this->c['owner']->username, 'member' => $this->c['member']->username, 'accept_member_role' => true,
        'created_at' => '2026-12-30T14:05:27+00:00', 'ends_at' => '2027-01-06T14:06:00+00:00'];

    foreach (['owner', 'member'] as $who) {
        ['ownership_offers' => $offers, 'readme' => $readme] = $read('users:export', ['email' => $this->c[$who]->email], 'memberships.json');
        expect($readme)->toContain('the open questions about a new owner of a community that you asked or that you were asked (`ownership_offers`)')
            ->and($offers)->toHaveCount(1)->and($offers[0])->toMatchArray(['community' => $this->community->cuid, ...$question]);
    }
    expect($read('users:export', ['email' => $this->c['admin']->email], 'memberships.json')['ownership_offers'])->toBe([])
        ->and($read('communities:export', ['slug' => $this->community->slug], 'community.json')['community']['ownership_offer'])->toMatchArray($question);
    expect($read('communities:export', ['slug' => $this->community->slug], 'community.json')['readme'])->toContain('the open question to a member about a new owner (`ownership_offer`)');
    // The owner is the first person of the list, with the day of their first join
    expect($read('communities:export', ['slug' => $this->community->slug], 'community.json')['members'][0]['joined_at'])->toBe($this->community->fresh()->created_at->toIso8601String());
    DB::table('communities')->where('id', $this->community->id)->update(['owner_joined_at' => '2026-05-06 09:00:00']);
    expect($read('communities:export', ['slug' => $this->community->slug], 'community.json')['members'][0]['joined_at'])->toBe('2026-05-06T09:00:00+00:00');
    // A question that ended waits for the daily deletion
    $this->travel(8)->days();
    expect($read('users:export', ['email' => $this->c['member']->email], 'memberships.json')['ownership_offers'])->toBe([]);
    expect($read('communities:export', ['slug' => $this->community->slug], 'community.json')['community']['ownership_offer'])->toBeNull();
});

// ---------------------------------------------------------------------------------------------------------------------
// Two changes at the same moment
// ---------------------------------------------------------------------------------------------------------------------

/**
 * A community on real connections, with an open question to its member. The acts by name, each with its answer
 *
 * @param  Closure(array<string, mixed>, Closure(string): (Closure(): string)): void  $test
 */
function questionRace(Closure $test): void
{
    withoutTestTransaction(function () use ($test): void {
        $c = communityWithMembers();
        $yes = transferAsked($c['owner'], $c['community'], $c['member']);
        $question = questionOf($c['community']);
        $fresh = static fn (string $who): User => User::query()->findOrFail($c[$who]->id);
        $community = static fn (): Community => Community::query()->findOrFail($c['community']->id);
        $test($c, static fn (string $act): Closure => static function () use ($act, $c, $yes, $question, $fresh, $community): string {
            try {
                match ($act) {
                    'yes' => $yes(),
                    'no' => app(TransfersCommunityOwnership::class)->end($fresh('member'), $community(), $question),
                    'takes back' => app(TransfersCommunityOwnership::class)->end($fresh('owner'), $community(), $question),
                    'asks' => app(TransfersCommunityOwnership::class)->ask($fresh('owner'), $community(), ['member' => $c['member']->cuid, 'password' => 'password']),
                    'asks the admin' => app(TransfersCommunityOwnership::class)->ask($fresh('owner'), $community(), ['member' => $c['admin']->cuid, 'password' => 'password']),
                    'new password' => newPasswordOf($fresh('owner'), 'reset'),
                    'leaves' => app(LeavesCommunities::class)->leave($fresh('member'), $community()),
                    'removed' => app(RemovesCommunityMembers::class)->remove($fresh('admin'), $community(), $c['member']->cuid, []),
                };
            } catch (BusinessException|ValidationException $e) {
                return $e->getMessage();
            }

            return 'done';
        });
    });
}

test('of two answers at the same moment, the second one finds the question over', function (string $first, string $second) {
    questionRace(function (array $c, Closure $act) use ($first, $second): void {
        expect(changesAtTheSameMoment($act($first), $act($second), QUESTION_LOCK))->toBe(TransferCommunityOwnership::OVER)
            ->and($c['community']->fresh()->owner_id)->toBe($first === 'yes' ? $c['member']->id : $c['owner']->id)
            ->and($c['community']->users()->count())->toBe(in_array($first, ['leaves', 'removed'], true) ? 2 : 3)->and(openQuestions()->count())->toBe(0);
    });
})->with([['yes', 'takes back'], ['takes back', 'yes'], ['no', 'yes'], ['yes', 'yes'], ['no', 'takes back'], ['leaves', 'yes'], ['removed', 'yes']]);

test('of a new password and an act at the same moment, the second one finds what the first one left', function (string $first, string $second, string $waitsAt, string $answer, string $owner) {
    questionRace(function (array $c, Closure $act) use ($first, $second, $waitsAt, $answer, $owner): void {
        if (in_array('asks', [$first, $second], true)) {
            app(TransfersCommunityOwnership::class)->end($c['owner'], $c['community'], questionOf($c['community']));
        }
        expect(changesAtTheSameMoment($act($first), $act($second), $waitsAt))->toBe($answer)
            ->and($c['community']->fresh()->owner_id)->toBe($c[$owner]->id)->and(openQuestions()->count())->toBe(0);
    });
})->with([
    ['new password', 'yes', '/from "users" .* for no key update$/', TransferCommunityOwnership::OVER, 'owner'],
    ['new password', 'no', '/from "users" .* for share$/', TransferCommunityOwnership::OVER, 'owner'],
    ['new password', 'takes back', '/from "users" .* for share$/', TransferCommunityOwnership::OVER, 'owner'],
    ['new password', 'asks', '/from "users" .* for share$/', 'The password is not correct. Try again.', 'owner'],
    ['yes', 'new password', '/from "users" .* for update$/', 'done', 'member'],
    ['asks', 'new password', '/from "users" .* for update$/', 'done', 'owner'],
]);

test('of two runs at the same moment, one tells the owner', function () {
    questionRace(function (array $c): void {
        DB::table('ownership_offers')->update(['ends_at' => now()->subMinute()]);
        $question = OwnershipOffer::query()->sole()->id;
        $tells = static fn (): bool => OwnershipOffers::tell($question);
        expect(changesAtTheSameMoment($tells, $tells, '/from "users" .* for no key update$/'))->toBeFalse()
            ->and(Notification::query()->pluck('user_id')->all())->toBe([$c['owner']->id]);
    });
});

test('a second question that waits for the first one is refused, and one that waits for a yes has no right any more', function () {
    questionRace(function (array $c, Closure $act): void {
        app(TransfersCommunityOwnership::class)->end($c['owner'], $c['community'], questionOf($c['community']));
        $first = fn () => transferAsked($c['owner'], $c['community'], $c['member']);
        expect(changesAtTheSameMoment($first, $act('asks the admin'), QUESTION_LOCK))->toBe(TransferCommunityOwnership::ASKED_ALREADY)
            ->and(OwnershipOffer::query()->sole()->user_id)->toBe($c['member']->id)
            // The two that were asked, and not the refused one
            ->and(RateLimiter::attempts('ownership-questions:'.$c['owner']->id))->toBe(2);
    });
    questionRace(function (array $c, Closure $act): void {
        // The question was over for the first look of the second one
        DB::table('ownership_offers')->update(['ends_at' => now()->subMinute()]);
        $again = static function () use ($act): void {
            DB::table('ownership_offers')->update(['ends_at' => now()->addDay()]);
            expect($act('yes')())->toBe('done');
        };
        expect(changesAtTheSameMoment($again, $act('asks the admin'), QUESTION_LOCK))->toBe(TransferCommunityOwnership::OTHER_OWNER)
            ->and($c['community']->fresh()->owner_id)->toBe($c['member']->id)->and(openQuestions()->count())->toBe(0);
    });
});

test('a member who leaves while the owner asks takes the question with them', function () {
    questionRace(function (array $c, Closure $act): void {
        app(TransfersCommunityOwnership::class)->end($c['owner'], $c['community'], questionOf($c['community']));
        $asks = fn () => transferAsked($c['owner'], $c['community'], $c['member']);
        expect(changesAtTheSameMoment($asks, $act('leaves'), QUESTION_LOCK))->toBe('done')->and(openQuestions()->count())->toBe(0);
    });
});

test('a question that waits for the leave of its person is refused, sends nothing and does not count', function () {
    questionRace(function (array $c, Closure $act): void {
        app(TransfersCommunityOwnership::class)->end($c['owner'], $c['community'], questionOf($c['community']));
        expect(changesAtTheSameMoment($act('leaves'), $act('asks'), QUESTION_LOCK))->toBe(TransferCommunityOwnership::NOT_A_MEMBER)
            ->and(openQuestions()->count())->toBe(0)
            ->and(RateLimiter::attempts('ownership-questions:'.$c['owner']->id))->toBe(1);
        Mail::assertQueued(OwnershipAsked::class, 1);
    });
});

test('a question and its end run again after a deadlock, once each', function (string $act, string $statement, int $questions, int $emails) {
    questionRace(function (array $c, Closure $acts) use ($act, $statement, $questions, $emails): void {
        if ($act === 'asks') {
            app(TransfersCommunityOwnership::class)->end($c['owner'], $c['community'], questionOf($c['community']));
        }
        Mail::fake();
        $ended = deadlockOnce($statement);
        expect($acts($act)())->toBe('done')->and($ended)->toHaveCount(1)->and(openQuestions()->count())->toBe($questions);
        Mail::assertQueuedCount($emails);
    });
})->with([['asks', 'insert into "ownership_offers"', 1, 2], ['no', 'update "ownership_offers"', 0, 1]]);

test('two yes of one person for the last community that they can own: one is refused', function () {
    questionRace(function (array $c, Closure $act): void {
        config()->set('communities.max_owned', 1);
        $other = communityWithMembers();
        $other['community']->users()->attach($c['member'], ['role' => KnowiiCommunityMemberRole::Member]);
        $second = transferAsked($other['owner'], $other['community'], $c['member']);

        expect(changesAtTheSameMoment($second, $act('yes'), '/from "users" .* for no key update$/'))->toStartWith('You own 1 community,')
            ->and(Community::query()->where('owner_id', $c['member']->id)->pluck('id')->all())->toBe([$other['community']->id])
            ->and(openQuestions()->sole()->community_id)->toBe($c['community']->id);
    });
});
