<?php

use App\ApiRoutes;
use App\Contracts\Notifications\PausesNotificationEmail;
use App\Contracts\Notifications\StopsCommunityEmail;
use App\Contracts\Notifications\StopsEmailGroups;
use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailPause;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\Community;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\NotificationMailChoices;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * The settings of the notification email through the API (#1393, ADR 0084): the rhythm, the quiet hours, the groups and the
 * pause of the account of the request, and of no other account, and the communities whose email the member stopped.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-25T10:00:00Z'));
    $this->ada = User::factory()->create(['time_zone' => 'Europe/Brussels']);
});

afterEach(fn () => Carbon::setTestNow());

const NESA_DEFAULTS = [
    'rhythm' => 'soon',
    'quiet_hours' => ['from' => '22:00', 'until' => '08:00'],
    'groups' => ['replies_and_mentions' => true, 'direct_messages' => true],
    'paused_until' => null,
    'stopped_communities' => [],
    'time_zone' => 'Europe/Brussels',
];

function nesaSettings(): string
{
    return ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS);
}

function nesaStop(Community $community): string
{
    return ApiRoutes::path(ApiRoutes::COMMUNITY_EMAIL_STOP, [ApiRoutes::PARAM_COMMUNITY => $community->cuid]);
}

/**
 * A community with this name, and the account as one of its members
 */
function nesaCommunity(User $member, string $name): Community
{
    $community = Community::factory()->create(['name' => $name]);
    $community->users()->attach($member, ['role' => 'member']);

    return $community;
}

function nesaPause(): string
{
    return ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_PAUSE);
}

test('an account without a choice reads the defaults, and the read stores nothing (#1393)', function () {
    $this->actingAs($this->ada)->getJson(nesaSettings())->assertOk()->assertJsonPath('data', NESA_DEFAULTS);

    expect(NotificationEmailSetting::query()->count())->toBe(0);
});

test('each field changes alone, and the others stay (#1393)', function () {
    $this->actingAs($this->ada);

    $this->patchJson(nesaSettings(), ['rhythm' => 'twice_a_day'])->assertOk()->assertJsonPath('data', ['rhythm' => 'twice_a_day'] + NESA_DEFAULTS);
    $this->patchJson(nesaSettings(), ['quiet_hours' => ['from' => '21:30', 'until' => '07:15']])->assertOk()
        ->assertJsonPath('data.rhythm', 'twice_a_day')
        ->assertJsonPath('data.quiet_hours', ['from' => '21:30', 'until' => '07:15']);
    $this->patchJson(nesaSettings(), ['groups' => ['direct_messages' => false]])->assertOk()
        ->assertJsonPath('data.groups', ['replies_and_mentions' => true, 'direct_messages' => false]);
    $this->patchJson(nesaSettings(), [])->assertOk();

    $this->getJson(nesaSettings())->assertOk()->assertJsonPath('data', [
        'rhythm' => 'twice_a_day',
        'quiet_hours' => ['from' => '21:30', 'until' => '07:15'],
        'groups' => ['replies_and_mentions' => true, 'direct_messages' => false],
    ] + NESA_DEFAULTS);
    expect(NotificationEmailSetting::query()->count())->toBe(1);
});

test('one time of the quiet hours changes alone (#1393)', function () {
    $this->actingAs($this->ada);

    // The first change makes the row: the other time has its default
    $this->patchJson(nesaSettings(), ['quiet_hours' => ['from' => '21:30']])->assertOk()
        ->assertJsonPath('data.quiet_hours', ['from' => '21:30', 'until' => '08:00']);
    $this->patchJson(nesaSettings(), ['quiet_hours' => ['until' => '07:15']])->assertOk()
        ->assertJsonPath('data.quiet_hours', ['from' => '21:30', 'until' => '07:15']);
    // Not its default: the stored time
    $this->patchJson(nesaSettings(), ['quiet_hours' => ['from' => '22:30']])->assertOk()
        ->assertJsonPath('data.quiet_hours', ['from' => '22:30', 'until' => '07:15']);
});

test('the check at the send reads what the API saves (#1393)', function () {
    $this->actingAs($this->ada)->patchJson(nesaSettings(), [
        'rhythm' => 'never',
        'quiet_hours' => ['from' => '00:00', 'until' => '00:00'],
        'groups' => ['replies_and_mentions' => false],
    ])->assertOk();

    expect(NotificationMailChoices::of($this->ada))->toEqual(new NotificationMailChoices(
        'Europe/Brussels',
        KnowiiNotificationEmailRhythm::Never,
        '00:00',
        '00:00',
        null,
        [KnowiiNotificationEmailGroup::RepliesAndMentions],
    ));
});

test('a group that is turned on again has its default, and no row (#1393)', function () {
    $this->actingAs($this->ada);
    $this->patchJson(nesaSettings(), ['groups' => ['replies_and_mentions' => false, 'direct_messages' => false]])->assertOk();
    expect(NotificationEmailChoice::query()->count())->toBe(2);

    $this->patchJson(nesaSettings(), ['groups' => ['replies_and_mentions' => true]])->assertOk()
        ->assertJsonPath('data.groups', ['replies_and_mentions' => true, 'direct_messages' => false]);

    expect(NotificationEmailChoice::query()->pluck('group')->all())->toEqual([KnowiiNotificationEmailGroup::DirectMessages]);
});

test('a group that is on and gets "on" does not change, whatever its state (#1393)', function () {
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::DirectMessages, 'state' => 'daily']);

    $this->actingAs($this->ada)->patchJson(nesaSettings(), ['groups' => ['direct_messages' => true]])->assertOk();

    expect(NotificationEmailChoice::query()->value('state'))->toBe('daily');
});

test('a choice in the settings takes the place of a stop of a link: its undo does nothing any more (#1393)', function () {
    $group = KnowiiNotificationEmailGroup::RepliesAndMentions;
    app(StopsEmailGroups::class)->stop($this->ada, [$group]);
    $this->actingAs($this->ada)->getJson(nesaSettings())->assertJsonPath('data.groups.replies_and_mentions', false);

    $this->patchJson(nesaSettings(), ['groups' => ['replies_and_mentions' => false]])->assertOk();
    app(StopsEmailGroups::class)->undo($this->ada, [$group]);

    $row = NotificationEmailChoice::query()->sole();
    expect([$row->state, $row->stopped_by_link_at, $row->state_before])->toBe(['off', null, null]);
});

test('a value that is not valid changes nothing (#1393)', function (array $input, string $field) {
    $this->actingAs($this->ada)->patchJson(nesaSettings(), $input + ['rhythm' => 'never'])->assertJsonValidationErrors($field);

    expect(NotificationEmailSetting::query()->count())->toBe(0)
        ->and(NotificationEmailChoice::query()->count())->toBe(0);
})->with([
    'another rhythm' => [['rhythm' => 'hourly'], 'rhythm'],
    'no rhythm' => [['rhythm' => null], 'rhythm'],
    'quiet hours without a time' => [['quiet_hours' => []], 'quiet_hours'],
    'a quiet hour that is empty' => [['quiet_hours' => ['from' => null, 'until' => '08:00']], 'quiet_hours.from'],
    'the other quiet hour that is empty' => [['quiet_hours' => ['until' => '']], 'quiet_hours.until'],
    'a quiet hour that does not exist' => [['quiet_hours' => ['from' => '22:00', 'at' => '23:00']], 'quiet_hours'],
    'an hour that does not exist' => [['quiet_hours' => ['from' => '24:00', 'until' => '08:00']], 'quiet_hours.from'],
    'an hour in another form' => [['quiet_hours' => ['from' => '22:00', 'until' => '8 am']], 'quiet_hours.until'],
    'quiet hours that are a text' => [['quiet_hours' => '22:00'], 'quiet_hours'],
    'a group that has no email yet' => [['groups' => ['events' => false]], 'groups'],
    'a group that does not exist' => [['groups' => ['nothing' => false]], 'groups'],
    'a state that is not true or false' => [['groups' => ['direct_messages' => 'off']], 'groups.direct_messages'],
    'a valid group and one that is not' => [['groups' => ['direct_messages' => false, 'nothing' => false]], 'groups'],
]);

test('a pause runs for two weeks or one month from now, at the same local time (#1393)', function () {
    $this->actingAs($this->ada);

    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk()->assertJsonPath('data', array_replace(NESA_DEFAULTS, ['paused_until' => '2027-01-08T10:00:00.000000Z']));

    // A second pause: the end counts from now
    Carbon::setTestNow(CarbonImmutable::parse('2027-01-01T10:00:00Z'));
    $this->putJson(nesaPause(), ['duration' => 'one_month'])->assertOk()->assertJsonPath('data.paused_until', '2027-02-01T10:00:00.000000Z');
    expect(NotificationEmailSetting::query()->count())->toBe(1);

    // Over the change of the hour of 28 March in Brussels
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-20T10:00:00Z'));
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk()->assertJsonPath('data.paused_until', '2027-04-03T09:00:00.000000Z');
});

test('a pause of one month that starts on a day that the next month does not have ends on its last day (#1393)', function () {
    $until = KnowiiNotificationEmailPause::OneMonth->until(CarbonImmutable::parse('2027-01-31 12:00', 'Europe/Brussels'));

    expect($until->format('Y-m-d H:i'))->toBe('2027-02-28 12:00');
});

test('"End the pause" ends it now, and changes nothing without a pause (#1393)', function () {
    $this->actingAs($this->ada);
    $this->deleteJson(nesaPause())->assertOk()->assertJsonPath('data', NESA_DEFAULTS);
    expect(NotificationEmailSetting::query()->count())->toBe(0);

    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertOk();
    $this->putJson(nesaPause(), ['duration' => 'one_month'])->assertOk()->assertJsonPath('data.rhythm', 'never');
    $this->deleteJson(nesaPause())->assertOk()->assertJsonPath('data', ['rhythm' => 'never'] + NESA_DEFAULTS);
});

test('a pause that is over does not show, and a change of the settings does not touch a pause (#1393)', function () {
    $this->actingAs($this->ada)->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never', 'paused_until' => null])->assertOk()->assertJsonPath('data.paused_until', '2027-01-08T10:00:00.000000Z');

    Carbon::setTestNow(CarbonImmutable::parse('2027-01-08T10:00:00Z'));
    $this->getJson(nesaSettings())->assertOk()->assertJsonPath('data.paused_until', null);
});

test('a duration that is not valid starts no pause (#1393)', function (array $input) {
    $this->actingAs($this->ada)->putJson(nesaPause(), $input)->assertJsonValidationErrors('duration');

    expect(NotificationEmailSetting::query()->count())->toBe(0);
})->with([
    'none' => [[]],
    'another word' => [['duration' => 'for_ever']],
    'a number' => [['duration' => 14]],
]);

test('every route acts on the account of the request only (#1393)', function () {
    $other = User::factory()->create(['time_zone' => 'Asia/Tokyo']);
    NotificationEmailSetting::factory()->create(['user_id' => $other->id]);
    $elsewhere = ['user' => $other->cuid, 'user_id' => $other->id, 'user_cuid' => $other->cuid];
    $query = '?'.http_build_query($elsewhere);
    $this->actingAs($this->ada);

    // The pause makes the row of the account, then the settings make it
    $this->putJson(nesaPause().$query, ['duration' => 'two_weeks'] + $elsewhere)->assertOk();
    expect(NotificationEmailSetting::query()->orderBy('id')->pluck('user_id')->all())->toBe([$other->id, $this->ada->id]);
    NotificationEmailSetting::query()->where('user_id', $this->ada->id)->delete();
    $this->patchJson(nesaSettings().$query, ['rhythm' => 'never', 'groups' => ['direct_messages' => false]] + $elsewhere)->assertOk();
    expect(NotificationEmailSetting::query()->orderBy('id')->pluck('user_id')->all())->toBe([$other->id, $this->ada->id])
        ->and(NotificationEmailChoice::query()->pluck('user_id')->all())->toBe([$this->ada->id]);

    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk();

    // The other way: the choices of the first account do not show, and its pause and its row stay
    $this->actingAs($other);
    $this->getJson(nesaSettings().'?user='.$this->ada->cuid)->assertOk()->assertJsonPath('data', array_replace(NESA_DEFAULTS, ['time_zone' => 'Asia/Tokyo']));
    $this->deleteJson(nesaPause())->assertOk();
    $this->patchJson(nesaSettings(), ['groups' => ['direct_messages' => true]])->assertOk();
    $choices = NotificationMailChoices::of($this->ada);
    expect($choices->pausedUntil)->not->toBeNull()
        ->and($choices->stoppedGroups)->toBe([KnowiiNotificationEmailGroup::DirectMessages]);
});

test('no route of the notification email settings takes another account, and the actions take the account and its values only (#1393)', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'notifications/email-'));
    expect($routes->flatMap(fn ($route) => $route->parameterNames())->all())->toBe([])
        ->and($routes->count())->toBe(6);
    $stops = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_ends_with($route->uri(), '/email-stop'));
    expect($stops->map(fn ($route) => $route->parameterNames())->values()->all())->toBe([['community'], ['community']]);

    foreach ([[UpdatesNotificationEmailSettings::class, 'update'], [PausesNotificationEmail::class, 'pause'], [PausesNotificationEmail::class, 'end'], [StopsCommunityEmail::class, 'stop'], [StopsCommunityEmail::class, 'turnOn']] as [$contract, $method]) {
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod($contract, $method))->getParameters());
        expect(array_values(array_diff($names, ['user', 'input', 'community'])))->toBe([]);
    }
});

test('an account without a time zone reads the zone of the instance, the one of its quiet hours (#1393)', function () {
    config(['app.timezone' => 'Asia/Kolkata']);
    $this->ada->forceFill(['time_zone' => null])->save();

    $this->actingAs($this->ada)->getJson(nesaSettings())->assertOk()->assertJsonPath('data.time_zone', 'Asia/Kolkata');
});

test('a member stops the email of a community and turns it on again, and the other communities stay on (#1393)', function () {
    [$zebra, $apple, $other] = [nesaCommunity($this->ada, 'Zebra'), nesaCommunity($this->ada, 'Apple'), nesaCommunity($this->ada, 'Other')];
    $row = static fn (Community $community): array => ['cuid' => $community->cuid, 'name' => $community->name, 'slug' => $community->slug];
    $this->actingAs($this->ada);

    $this->putJson(nesaStop($zebra))->assertOk()->assertJsonPath('data', array_replace(NESA_DEFAULTS, ['stopped_communities' => [$row($zebra)]]));
    // By name, and a second call changes nothing
    $this->putJson(nesaStop($apple))->assertOk();
    $this->putJson(nesaStop($apple))->assertOk()->assertJsonPath('data.stopped_communities', [$row($apple), $row($zebra)]);
    expect(NotificationEmailCommunityStop::query()->count())->toBe(2);
    $choices = NotificationMailChoices::of($this->ada);
    expect([$choices->allowsCommunity($zebra->id), $choices->allowsCommunity($apple->id), $choices->allowsCommunity($other->id)])->toBe([false, false, true]);

    $this->deleteJson(nesaStop($zebra))->assertOk()->assertJsonPath('data.stopped_communities', [$row($apple)]);
    $this->deleteJson(nesaStop($zebra))->assertOk()->assertJsonPath('data.stopped_communities', [$row($apple)]);
});

test('the owner of a community stops its email too, and the stop of one member is not the one of another member (#1393)', function () {
    $community = nesaCommunity($this->ada, 'Tests');
    $owner = $community->owner;
    $this->actingAs($owner)->putJson(nesaStop($community))->assertOk()->assertJsonPath('data.stopped_communities.0.cuid', $community->cuid);

    $this->actingAs($this->ada);
    $this->getJson(nesaSettings())->assertJsonPath('data.stopped_communities', []);
    $this->deleteJson(nesaStop($community))->assertOk();
    expect(NotificationEmailCommunityStop::query()->pluck('user_id')->all())->toBe([$owner->id]);
});

test('only a member of the community stops its email and turns it on again (#1393)', function () {
    $community = Community::factory()->create();
    $this->actingAs($this->ada);

    $this->putJson(nesaStop($community))->assertForbidden();
    expect(NotificationEmailCommunityStop::query()->count())->toBe(0);
    NotificationEmailCommunityStop::query()->create(['user_id' => $this->ada->id, 'community_id' => $community->id]);
    $this->deleteJson(nesaStop($community))->assertForbidden();
    expect(NotificationEmailCommunityStop::query()->count())->toBe(1);
});

test('the settings name only the communities that the account owns or is a member of (#1393)', function () {
    $member = nesaCommunity($this->ada, 'Member');
    $owned = Community::factory()->create(['name' => 'Owned', 'owner_id' => $this->ada->id]);
    $other = Community::factory()->create(['name' => 'Other']);
    foreach ([$member, $owned, $other] as $community) {
        NotificationEmailCommunityStop::query()->create(['user_id' => $this->ada->id, 'community_id' => $community->id]);
    }

    $names = $this->actingAs($this->ada)->getJson(nesaSettings())->assertOk()->json('data.stopped_communities.*.name');

    expect($names)->toBe(['Member', 'Owned']);
});

/**
 * Runs `$during` on a second connection, one time, just before the first statement of the first connection that starts with
 * `$start`. It gives the class or the code of what `$during` throws, or "done"
 *
 * @return ArrayObject<int, string>
 */
function nesaDuring(string $start, Closure $during): ArrayObject
{
    config(['database.connections.second' => config('database.connections.'.config()->string('database.default'))]);
    DB::connection('second')->statement("SET lock_timeout = '200ms'");
    $answers = new ArrayObject;
    DB::connection()->beforeExecuting(static function (string $query) use ($answers, $start, $during): void {
        if (count($answers) > 0 || ! str_starts_with($query, $start)) {
            return;
        }
        $answers->append('started');
        DB::usingConnection('second', static function () use ($answers, $during): void {
            try {
                $during();
                $answers->append('done');
            } catch (QueryException $exception) {
                $answers->append((string) $exception->getCode());
            }
        });
    });

    return $answers;
}

// 55P03: the lock is taken, so the second connection waits
test('the end of a membership waits for a stop of the same member, then deletes it (#1393)', function () {
    withoutTestTransaction(function (): void {
        try {
            $ada = User::factory()->create();
            $community = nesaCommunity($ada, 'Tests');
            $leave = static fn () => Community::query()->findOrFail($community->id)->removeUser(User::query()->findOrFail($ada->id));
            $answers = nesaDuring('insert into "notification_email_community_stops"', $leave);

            app(StopsCommunityEmail::class)->stop($ada, $community);

            expect($answers->getArrayCopy())->toBe(['started', '55P03'])
                ->and(NotificationEmailCommunityStop::query()->count())->toBe(1);
            $leave();
            expect(NotificationEmailCommunityStop::query()->count())->toBe(0);
        } finally {
            DB::purge('second');
        }
    });
});

test('a stop takes the row of the account first: the deletion of the same account waits, then deletes the stop (#1393)', function () {
    withoutTestTransaction(function (): void {
        try {
            $ada = User::factory()->create();
            $community = nesaCommunity($ada, 'Tests');
            $delete = static fn () => app(DeletesAccounts::class)->delete(User::query()->findOrFail($ada->id));
            // Before the stop takes the community
            $answers = nesaDuring('select "id" from "communities"', $delete);

            app(StopsCommunityEmail::class)->stop($ada, $community);

            expect($answers->getArrayCopy())->toBe(['started', '55P03'])
                ->and(NotificationEmailCommunityStop::query()->count())->toBe(1);
            $delete();
            expect(NotificationEmailCommunityStop::query()->count())->toBe(0);
        } finally {
            DB::purge('second');
        }
    });
});

test('a stop waits for the end of the membership of the same member, then it is refused (#1393)', function () {
    withoutTestTransaction(function (): void {
        try {
            $ada = User::factory()->create();
            $community = nesaCommunity($ada, 'Tests');
            // The models of a request that read the membership before its end
            $ada->load('communities');
            $stop = static fn () => app(StopsCommunityEmail::class)->stop($ada, $community);
            $answers = nesaDuring('delete from "notification_email_community_stops"', $stop);

            Community::query()->findOrFail($community->id)->removeUser(User::query()->findOrFail($ada->id));

            expect($answers->getArrayCopy())->toBe(['started', '55P03'])
                ->and($stop)->toThrow(AuthorizationException::class)
                ->and(NotificationEmailCommunityStop::query()->count())->toBe(0);
        } finally {
            DB::purge('second');
        }
    });
});

test('the read needs notifications:read, each change needs notifications:write, and a visitor gets 401 (#1393)', function () {
    $this->getJson(nesaSettings())->assertUnauthorized();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertUnauthorized();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertUnauthorized();
    $this->deleteJson(nesaPause())->assertUnauthorized();
    $community = nesaCommunity($this->ada, 'Tests');
    $this->putJson(nesaStop($community))->assertUnauthorized();
    $this->deleteJson(nesaStop($community))->assertUnauthorized();

    Sanctum::actingAs($this->ada, ['notifications:read']);
    $this->getJson(nesaSettings())->assertOk();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertForbidden();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertForbidden();
    $this->deleteJson(nesaPause())->assertForbidden();
    $this->putJson(nesaStop($community))->assertForbidden();
    $this->deleteJson(nesaStop($community))->assertForbidden();
    expect(NotificationEmailSetting::query()->count())->toBe(0);

    Sanctum::actingAs($this->ada, ['notifications:write']);
    $this->getJson(nesaSettings())->assertForbidden();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertOk();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk();
    $this->deleteJson(nesaPause())->assertOk();
    $this->putJson(nesaStop($community))->assertOk();
    $this->deleteJson(nesaStop($community))->assertOk();
});
