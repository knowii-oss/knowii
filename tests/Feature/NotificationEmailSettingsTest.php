<?php

use App\Contracts\Comments\CreatesComments;
use App\Contracts\Conversations\StartsConversations;
use App\Contracts\Posts\CreatesPosts;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationEmailRhythm;
use App\Mail\AccessEndsSoon;
use App\Mail\CohortNews;
use App\Mail\MemberPlaces;
use App\Mail\NeedsYou;
use App\Mail\NewReports;
use App\Mail\NotificationMail;
use App\Models\Community;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationEmailChoice;
use App\Models\NotificationEmailCommunityStop;
use App\Models\NotificationEmailSetting;
use App\Models\NotificationMailWait;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\NotificationMailChoices;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * What a member chose for the notification email (#1393, ADR 0084): the rhythm, the quiet hours and the pause
 * (`notification_email_settings`), and who stopped a group (`notification_email_choices`).
 */

beforeEach(function () {
    $this->ada = User::factory()->create(['email' => 'ada@example.com']);
});

test('a reply and a mention make two members wait for an email and send none at once; a direct message makes nobody wait (#1393)', function () {
    Mail::fake();
    $c = communityWithMembers();
    $space = Space::factory()->create(['community_id' => $c['community']->id, 'space_group_id' => SpaceGroup::factory()->create(['community_id' => $c['community']->id])->id]);
    $post = app(CreatesPosts::class)->create($c['admin'], $space, ['title' => 'Hello', 'body' => 'A first post']);

    app(CreatesComments::class)->create($c['member'], $post, ['body' => 'A reply for @'.$c['moderator']->username]);
    app(StartsConversations::class)->start($c['member'], $c['community'], ['participant_cuids' => [$c['admin']->cuid], 'body' => 'A message']);

    expect(Notification::query()->pluck('user_id')->all())->toEqualCanonicalizing([$c['admin']->id, $c['moderator']->id]);
    Mail::assertNothingOutgoing();
    expect(MailDelivery::query()->count())->toBe(0)
        ->and(NotificationMailWait::query()->pluck('user_id')->all())->toEqualCanonicalizing([$c['admin']->id, $c['moderator']->id])
        ->and(array_values(array_filter(applicationMailClasses(), static fn (string $class): bool => is_subclass_of($class, NotificationMail::class))))->toBe([AccessEndsSoon::class, CohortNews::class, MemberPlaces::class, NeedsYou::class, NewReports::class]);
});

test('an account without a row has the defaults: soon, quiet from 22:00 to 08:00, no pause, and reading them stores nothing (#1393)', function () {
    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->exists)->toBeFalse()
        ->and($settings->rhythm)->toBe(KnowiiNotificationEmailRhythm::Soon)
        ->and($settings->quiet_from)->toBe('22:00')
        ->and($settings->quiet_until)->toBe('08:00')
        ->and($settings->paused_until)->toBeNull()
        ->and(NotificationEmailSetting::query()->count())->toBe(0);
});

test('an account reads its own row, never the one of another account (#1393)', function () {
    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->create();
    expect(NotificationEmailSetting::of($this->ada->id)->rhythm)->toBe(KnowiiNotificationEmailRhythm::Soon);

    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::TwiceADay)->create(['user_id' => $this->ada->id]);
    expect(NotificationEmailSetting::of($this->ada->id)->rhythm)->toBe(KnowiiNotificationEmailRhythm::TwiceADay);
});

test('the defaults of the columns are the defaults of the model (#1393)', function () {
    DB::table('notification_email_settings')->insert(['cuid' => 'emailsettingsfortestsaaa', 'user_id' => $this->ada->id]);

    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->exists)->toBeTrue()
        ->and($settings->only(['rhythm', 'quiet_from', 'quiet_until', 'paused_until']))->toBe(NotificationEmailSetting::of(0)->only(['rhythm', 'quiet_from', 'quiet_until', 'paused_until']));
});

test('the settings are read as they were written, the quiet hours without the seconds (#1393)', function () {
    $until = CarbonImmutable::parse('2027-01-08T10:00:00Z');
    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::TwiceADay)->quiet('21:30', '07:15')->pausedUntil($until)->create(['user_id' => $this->ada->id]);

    $settings = NotificationEmailSetting::of($this->ada->id);

    expect($settings->rhythm)->toBe(KnowiiNotificationEmailRhythm::TwiceADay)
        ->and($settings->quiet_from)->toBe('21:30')
        ->and($settings->quiet_until)->toBe('07:15')
        ->and($settings->paused_until?->equalTo($until))->toBeTrue();
});

test('an account has one row (#1393)', function () {
    NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]);

    expect(fn () => NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]))->toThrow(UniqueConstraintViolationException::class);
});

test('the database takes each rhythm of the enum and no other one (#1393)', function () {
    foreach (KnowiiNotificationEmailRhythm::cases() as $rhythm) {
        NotificationEmailSetting::factory()->rhythm($rhythm)->create();
    }
    expect(NotificationEmailSetting::query()->count())->toBe(3)
        ->and(fn () => DB::table('notification_email_settings')->insert(['cuid' => 'emailsettingsfortestsaab', 'user_id' => $this->ada->id, 'rhythm' => 'hourly']))->toThrow(QueryException::class);
});

test('a group keeps a state before only with the date of a stop of the link (#1393)', function () {
    $choice = NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF, 'stopped_by_link_at' => now(), 'state_before' => 'weekly']);
    expect($choice->refresh()->stopped_by_link_at)->not->toBeNull();

    expect(fn () => $choice->forceFill(['stopped_by_link_at' => null])->save())->toThrow(QueryException::class);
});

test('the deletion of the account removes its settings (#1393)', function () {
    NotificationEmailSetting::factory()->create(['user_id' => $this->ada->id]);
    NotificationEmailSetting::factory()->create();

    $this->ada->delete();

    expect(NotificationEmailSetting::query()->count())->toBe(1)
        ->and(NotificationEmailSetting::query()->where('user_id', $this->ada->id)->exists())->toBeFalse();
});

test('the stop of a community is one row, and it goes with the community, with the account and with the membership (#1393)', function () {
    $stop = static fn (User $user, Community $community) => NotificationEmailCommunityStop::query()->create(['user_id' => $user->id, 'community_id' => $community->id]);
    $rows = static fn (): int => NotificationEmailCommunityStop::query()->count();
    [$first, $second] = [communityWithMembers(), communityWithMembers()];
    $member = $first['member'];
    $second['community']->users()->attach($member, ['role' => 'member']);
    $stop($member, $first['community']);
    $stop($member, $second['community']);
    $stop($first['admin'], $first['community']);
    $stop($second['admin'], $second['community']);
    expect(fn () => DB::transaction(fn () => $stop($member, $first['community'])))->toThrow(UniqueConstraintViolationException::class);

    // The member leaves the first community: the other rows stay
    $first['community']->removeUser($member);
    expect(NotificationEmailCommunityStop::query()->where('user_id', $member->id)->pluck('community_id')->all())->toBe([$second['community']->id])
        ->and($rows())->toBe(3);

    $member->delete();
    expect($rows())->toBe(2);
    $second['community']->delete();
    expect(NotificationEmailCommunityStop::query()->pluck('user_id')->all())->toBe([$first['admin']->id]);
});

test('the choices of an account as one value: its zone, its row and the groups that are off (#1393)', function () {
    config(['app.timezone' => 'Europe/Brussels']);
    $defaults = NotificationMailChoices::of($this->ada);
    expect($defaults)->toEqual(new NotificationMailChoices('Europe/Brussels'));

    $until = CarbonImmutable::parse('2027-01-08T10:00:00Z');
    $this->ada->forceFill(['time_zone' => 'Asia/Kolkata'])->save();
    NotificationEmailSetting::factory()->rhythm(KnowiiNotificationEmailRhythm::Never)->quiet('21:30', '07:15')->pausedUntil($until)->create(['user_id' => $this->ada->id]);
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::Events, 'state' => NotificationEmailChoice::STATE_OFF]);
    NotificationEmailChoice::query()->create(['user_id' => $this->ada->id, 'group' => KnowiiNotificationEmailGroup::WeeklySummary, 'state' => 'weekly']);
    // The choices of another account do not count
    NotificationEmailChoice::query()->create(['user_id' => User::factory()->create()->id, 'group' => KnowiiNotificationEmailGroup::ImportantNews, 'state' => NotificationEmailChoice::STATE_OFF]);

    $choices = NotificationMailChoices::of($this->ada);

    expect($choices->zone)->toBe('Asia/Kolkata')
        ->and($choices->rhythm)->toBe(KnowiiNotificationEmailRhythm::Never)
        ->and([$choices->quietFrom, $choices->quietUntil])->toBe(['21:30', '07:15'])
        ->and($choices->pausedUntil?->equalTo($until))->toBeTrue()
        ->and($choices->stoppedGroups)->toBe([KnowiiNotificationEmailGroup::Events]);
});
