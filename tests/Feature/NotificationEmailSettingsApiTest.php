<?php

use App\ApiRoutes;
use App\Contracts\Notifications\PausesNotificationEmail;
use App\Contracts\Notifications\StopsEmailGroups;
use App\Contracts\Notifications\UpdatesNotificationEmailSettings;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailPause;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailSetting;
use App\Models\User;
use App\Support\NotificationMailChoices;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * The settings of the notification email through the API (#1393, ADR 0084): the rhythm, the quiet hours, the groups and the
 * pause of the account of the request, and of no other account.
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
];

function nesaSettings(): string
{
    return ApiRoutes::path(ApiRoutes::NOTIFICATIONS_EMAIL_SETTINGS);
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
        'paused_until' => null,
    ]);
    expect(NotificationEmailSetting::query()->count())->toBe(1);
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
    'one quiet hour' => [['quiet_hours' => ['from' => '22:00']], 'quiet_hours.until'],
    'the other quiet hour' => [['quiet_hours' => ['until' => '08:00']], 'quiet_hours.from'],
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
    $other = User::factory()->create();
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
    $this->getJson(nesaSettings().'?user='.$this->ada->cuid)->assertOk()->assertJsonPath('data', NESA_DEFAULTS);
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

    foreach ([[UpdatesNotificationEmailSettings::class, 'update'], [PausesNotificationEmail::class, 'pause'], [PausesNotificationEmail::class, 'end']] as [$contract, $method]) {
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod($contract, $method))->getParameters());
        expect(array_values(array_diff($names, ['user', 'input'])))->toBe([]);
    }
});

test('the read needs notifications:read, each change needs notifications:write, and a visitor gets 401 (#1393)', function () {
    $this->getJson(nesaSettings())->assertUnauthorized();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertUnauthorized();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertUnauthorized();
    $this->deleteJson(nesaPause())->assertUnauthorized();

    Sanctum::actingAs($this->ada, ['notifications:read']);
    $this->getJson(nesaSettings())->assertOk();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertForbidden();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertForbidden();
    $this->deleteJson(nesaPause())->assertForbidden();
    expect(NotificationEmailSetting::query()->count())->toBe(0);

    Sanctum::actingAs($this->ada, ['notifications:write']);
    $this->getJson(nesaSettings())->assertForbidden();
    $this->patchJson(nesaSettings(), ['rhythm' => 'never'])->assertOk();
    $this->putJson(nesaPause(), ['duration' => 'two_weeks'])->assertOk();
    $this->deleteJson(nesaPause())->assertOk();
});
