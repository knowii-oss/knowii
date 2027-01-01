<?php

use App\Actions\Notifications\Notify;
use App\ApiRoutes;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\RemovesReplays;
use App\Contracts\Events\SavesReplays;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Notifications\ChoosesSpaceLevels;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Users\BlocksMembers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiNotificationReason;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Spaces\SpaceTreeChanged;
use App\Jobs\NotifyEventAnswers;
use App\Models\AccessGroup;
use App\Models\Event as EventModel;
use App\Models\Notification;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\NotificationMailItems;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The lines of an event for the members who answered it (#1482, part E4, ADR 0080, events design 8.2 to 8.6): a move or a
 * cancel (kind 26), the reminders at 24 hours and at 1 hour (kinds 27 and 28) and the replay (kind 29). Only the members who
 * said Yes or Replay only, never a count of people, never a mail in this part.
 */

beforeEach(function () {
    // A fixed now: Tuesday 10 November 2026, 09:00 UTC. The event of the tests is a week later, 17 November at 09:00 UTC
    $this->travelTo(CarbonImmutable::parse('2026-11-10T09:00:00Z'));
    Event::fake([SpaceTreeChanged::class]);
    $this->c = communityWithMembers();
    foreach (['host', 'replay', 'no', 'quiet', 'muted', 'blocker'] as $key) {
        $this->c[$key] = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($this->c[$key], ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    $this->event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['replay_expected' => true]);

    // Yes: the member, the admin, the member who muted the space, the member who blocked the host. Replay only: one. No: one
    foreach (['member', 'admin', 'muted', 'blocker'] as $key) {
        enaAnswer($key, $this->event, 'yes');
    }
    enaAnswer('replay', $this->event, 'replay');
    enaAnswer('no', $this->event, 'no');
    app(ChoosesSpaceLevels::class)->set($this->c['muted'], $this->space, ['level' => 'none']);
    app(BlocksMembers::class)->block($this->c['blocker'], $this->c['host']);
});

function enaAnswer(string $key, EventModel $event, string $answer): void
{
    app(AnswersEvents::class)->answer(test()->c[$key], $event, ['answer' => $answer]);
}

/**
 * The keys of the members of the test who have a row of the kind for the event, sorted
 *
 * @return list<string>
 */
function enaWho(KnowiiNotificationKind $kind, ?EventModel $event = null): array
{
    $ids = Notification::query()->where('kind', $kind->value)->where('event_id', ($event ?? test()->event)->id)->pluck('user_id')->all();
    $keys = [];
    foreach (test()->c as $key => $user) {
        if ($user instanceof User && in_array($user->id, $ids, true)) {
            $keys[] = $key;
        }
    }
    sort($keys);

    return $keys;
}

function enaRow(string $key, KnowiiNotificationKind $kind, ?EventModel $event = null): ?Notification
{
    return Notification::query()->where('user_id', test()->c[$key]->id)->where('kind', $kind->value)->where('event_id', ($event ?? test()->event)->id)->first();
}

/**
 * Move the event of the test (or another one) by the given number of hours, as the admin
 */
function enaMove(EventModel $event, int $hours, string $by = 'admin'): EventModel
{
    $start = CarbonImmutable::parse($event->starts_at)->addHours($hours)->setTimezone('Europe/Brussels');
    $end = CarbonImmutable::parse($event->ends_at)->addHours($hours)->setTimezone('Europe/Brussels');

    return app(UpdatesEvents::class)->update(test()->c[$by], $event, ['starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String()]);
}

function enaRemind(): void
{
    test()->artisan('events:remind')->assertSuccessful();
}

test('the kinds of the events that a member answered: their levels and their reasons', function () {
    expect(KnowiiNotificationKind::EventChanged->level())->toBe(1)
        ->and(KnowiiNotificationKind::EventChanged->reason())->toBe(KnowiiNotificationReason::AnsweredEvent)
        ->and(KnowiiNotificationKind::EventReminder24h->level())->toBe(1)
        ->and(KnowiiNotificationKind::EventReminder24h->reason())->toBe(KnowiiNotificationReason::SaidYes)
        ->and(KnowiiNotificationKind::EventReminder1h->level())->toBe(1)
        ->and(KnowiiNotificationKind::EventReminder1h->reason())->toBe(KnowiiNotificationReason::SaidYes)
        ->and(KnowiiNotificationKind::EventReplay->level())->toBe(1)
        ->and(KnowiiNotificationKind::EventReplay->reason())->toBe(KnowiiNotificationReason::AskedReplay)
        ->and(KnowiiNotificationKind::EventReplayYes->level())->toBe(2)
        ->and(KnowiiNotificationKind::EventReplayYes->reason())->toBe(KnowiiNotificationReason::SaidYes);
});

test('a move tells the members who said Yes or Replay only, at once, never the person who moved it', function () {
    enaMove($this->event, 24);

    // The admin said Yes and moved it: not told. The member who muted the space: not told. The member who blocked the
    // host: told (the line is about their own answer, design 7.7). No, no answer, the host, the owner: not told
    expect(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['blocker', 'member', 'replay']);
    $row = enaRow('member', KnowiiNotificationKind::EventChanged);
    expect($row->kind->level())->toBe(1)
        ->and($row->event_change?->value)->toBe('moved')
        ->and($row->actor_id)->toBeNull()
        ->and($row->space_id)->toBe($this->space->id)
        ->and($row->dedupe_key)->toBe('event_changed:event:'.$this->event->id);
});

test('a new meeting address or place tells them too; a new title, a new description or a new limit tells nobody', function () {
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['title' => 'A new title', 'body' => 'New words', 'capacity' => 40]);
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventChanged->value)->count())->toBe(0);

    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['meeting_url' => 'https://meet.example.com/new-room']);
    expect(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['admin', 'blocker', 'member', 'replay'])
        ->and(enaRow('member', KnowiiNotificationKind::EventChanged)->event_change?->value)->toBe('details');
});

test('a second change updates the one row of the member: "New" again, also after the member read it', function () {
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['place' => 'Room 4']);
    $first = enaRow('member', KnowiiNotificationKind::EventChanged);
    $first->forceFill(['seen_at' => now(), 'read_at' => now()])->save();

    $this->travel(10)->minutes();
    enaMove($this->event, 2, 'host');

    $rows = Notification::query()->where('user_id', $this->c['member']->id)->where('kind', KnowiiNotificationKind::EventChanged->value)->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($first->id)
        ->and($rows->first()->event_change?->value)->toBe('moved')
        ->and($rows->first()->seen_at)->toBeNull()
        ->and($rows->first()->read_at)->toBeNull()
        ->and($rows->first()->updated_at->toIso8601String())->toBe(now()->toIso8601String());
});

test('a cancel and a restore tell the same members, in the same row', function () {
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    expect(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['admin', 'blocker', 'member', 'replay'])
        ->and(enaRow('replay', KnowiiNotificationKind::EventChanged)->event_change?->value)->toBe('cancelled');

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventChanged->value)->count())->toBe(4)
        ->and(enaRow('replay', KnowiiNotificationKind::EventChanged)->event_change?->value)->toBe('restored');
});

test('nothing for a draft, a change of a cancelled event, an event that is over, or inside Notify::silenced()', function () {
    $draft = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->draft()->create();
    enaMove($draft, 3);

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    Notification::query()->delete();
    enaMove($this->event, 3);
    expect(Notification::query()->count())->toBe(0);

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    Notification::query()->delete();
    Notify::silenced(fn () => enaMove($this->event, 3));
    expect(Notification::query()->count())->toBe(0);

    // An event that is over: a cancel tells nobody
    $this->travelTo($this->event->refresh()->ends_at->addMinute());
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    expect(Notification::query()->count())->toBe(0);
});

test('a member who lost the access to the space, and a member who left, are not told', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => KnowiiSpaceType::Events, 'visibility' => KnowiiSpaceVisibility::Groups, 'posting_policy' => KnowiiSpacePostingPolicy::Moderators]);
    $buyers = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Buyers']);
    $space->accessGroups()->attach($buyers);
    $buyers->members()->attach([$this->c['member']->id, $this->c['quiet']->id, $this->c['no']->id]);
    $event = EventModel::factory()->inSpace($space)->hostedBy($this->c['host'])->create();
    foreach (['member', 'quiet', 'no'] as $key) {
        enaAnswer($key, $event, 'yes');
    }
    // The access goes without the prune job; the answer stays and counts for nothing (ADR 0053)
    $buyers->members()->detach($this->c['quiet']->id);
    $this->c['community']->removeUser($this->c['no']);

    enaMove($event, 5);

    expect(enaWho(KnowiiNotificationKind::EventChanged, $event))->toBe(['member']);
});

test('the reminder at 24 hours tells the members who said Yes, once', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T08:59:00Z'));
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    // Not Replay only, not No, not no answer, not a member who muted the space; the member who blocked the host is told
    expect(enaWho(KnowiiNotificationKind::EventReminder24h))->toBe(['admin', 'blocker', 'member'])
        ->and(enaRow('member', KnowiiNotificationKind::EventReminder24h)->actor_id)->toBeNull()
        ->and($this->event->refresh()->reminded_24h_at?->toIso8601String())->toBe('2026-11-16T09:00:00+00:00');

    // The next runs write nothing more
    $this->travel(1)->minutes();
    enaRemind();
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(3)
        ->and(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder1h->value)->count())->toBe(0);
});

test('the reminder at 1 hour tells the members who said Yes, once', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:00:00Z'));
    enaRemind();
    enaRemind();

    expect(enaWho(KnowiiNotificationKind::EventReminder1h))->toBe(['admin', 'blocker', 'member'])
        ->and(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder1h->value)->count())->toBe(3)
        ->and(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(3);
});

test('an event published less than 24 hours before its start has no 24-hour reminder', function () {
    $event = app(CreatesEvents::class)->create($this->c['moderator'], $this->space, [
        'title' => 'Short notice',
        'starts_at' => '2026-11-10T20:00:00+01:00',
        'ends_at' => '2026-11-10T21:00:00+01:00',
        'time_zone' => 'Europe/Brussels',
        'state' => 'published',
    ]);
    expect($event->refresh()->reminded_24h_at)->not->toBeNull()->and($event->reminded_1h_at)->toBeNull();
    enaAnswer('member', $event, 'yes');

    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder24h, $event))->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-11-10T18:00:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder1h, $event))->toBe(['member']);
});

test('a cancelled event gets no reminder, and a restore after the time of a reminder sends no late one', function () {
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-11-16T15:00:00Z'));
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);

    // The 1-hour reminder still comes
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:00:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder1h))->toBe(['admin', 'blocker', 'member']);
});

test('a cancel deletes the reminders that were sent', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(3);

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);

    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0)
        ->and(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['admin', 'blocker', 'member', 'replay']);
});

test('a move resets the reminders: they come at the new time, never at the old one, and a time that passed is skipped', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(3);

    // One day later: the reminder of the old time goes, the guard opens again
    $this->travelTo(CarbonImmutable::parse('2026-11-16T10:00:00Z'));
    enaMove($this->event, 24, 'host');
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0)
        ->and($this->event->refresh()->reminded_24h_at)->toBeNull();

    // The old time of the 1-hour reminder passes: nothing
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:00:00Z'));
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder1h->value)->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-11-17T09:00:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder24h))->toBe(['admin', 'blocker', 'member']);

    // A move to a start less than 24 hours away: no 24-hour reminder, the members have the move line
    $this->travelTo(CarbonImmutable::parse('2026-11-17T10:00:00Z'));
    enaMove($this->event, -10, 'host');
    $this->event->refresh();
    expect($this->event->reminded_24h_at)->not->toBeNull()->and($this->event->reminded_1h_at)->toBeNull();
    enaRemind();
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);
});

test('a late run sends no 24-hour reminder inside the last hour, and nothing for an event that started', function () {
    // The scheduler stopped from the day before to 30 minutes before the start
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:30:00Z'));
    enaRemind();

    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0)
        ->and(enaWho(KnowiiNotificationKind::EventReminder1h))->toBe(['admin', 'blocker', 'member'])
        ->and($this->event->refresh()->reminded_24h_at)->not->toBeNull();

    // Another event, and a scheduler that comes back after its start
    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create();
    enaAnswer('member', $other, 'yes');
    $this->travelTo($other->starts_at->addMinutes(5));
    enaRemind();
    expect(Notification::query()->where('event_id', $other->id)->count())->toBe(0);
});

test('the job reads the event again: a cancel or a move after the run of the command tells nobody', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    $moved = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => '2026-11-17T09:00:00Z', 'ends_at' => '2026-11-17T10:00:00Z']);
    enaAnswer('member', $moved, 'yes');
    enaRemind();

    $jobs = Queue::pushed(NotifyEventAnswers::class)->values();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]->notice)->toBe(KnowiiEventNotice::Reminder24h);

    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    $moved->forceFill(['starts_at' => '2026-11-17T12:00:00Z', 'ends_at' => '2026-11-17T13:00:00Z'])->save();
    foreach ($jobs as $job) {
        $job->handle(app(Notifies::class));
    }

    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);
});

test('a reminder is 24 real hours before the start, also over a change of summer time', function () {
    // Sunday 28 March 2027, 17:00 in Brussels, after the clocks went forward at 02:00: 15:00 UTC
    $event = app(CreatesEvents::class)->create($this->c['moderator'], $this->space, [
        'title' => 'After the change of the clocks',
        'starts_at' => '2027-03-28T17:00:00+02:00',
        'ends_at' => '2027-03-28T18:00:00+02:00',
        'time_zone' => 'Europe/Brussels',
        'state' => 'published',
    ]);
    enaAnswer('member', $event, 'yes');

    // 24 real hours before is Saturday 15:00 UTC, which is 16:00 in Brussels (winter time), not 17:00
    $this->travelTo(CarbonImmutable::parse('2027-03-27T14:59:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder24h, $event))->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2027-03-27T15:00:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder24h, $event))->toBe(['member']);
});

test('events:remind runs every minute, on one server, without overlapping', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (ScheduledEvent $event): bool => Str::contains((string) $event->command, 'events:remind'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        ->and($events->first()->onOneServer)->toBeTrue();
});

test('the replay tells Replay only at level 1 and Yes at level 2, once', function () {
    $this->travelTo($this->event->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay']);

    expect(enaWho(KnowiiNotificationKind::EventReplay))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['admin', 'blocker', 'member'])
        ->and(enaRow('replay', KnowiiNotificationKind::EventReplay)->kind->level())->toBe(1)
        ->and(enaRow('member', KnowiiNotificationKind::EventReplayYes)->kind->level())->toBe(2)
        ->and($this->event->refresh()->replay_notified_at)->not->toBeNull();

    // A new link, or a link removed and added again, tells nobody
    Notification::query()->delete();
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/other']);
    app(RemovesReplays::class)->remove($this->c['host'], $this->event);
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/again']);
    expect(Notification::query()->count())->toBe(0);
});

test('an event that moves to a later time after its replay was told is a new session: its new replay tells its members, once', function () {
    $publish = fn (string $link) => app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/'.$link]);
    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['replay_expected' => true]);
    enaAnswer('member', $other, 'yes');
    enaAnswer('replay', $other, 'replay');
    $this->travelTo($this->event->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['host'], $other, ['url' => 'https://video.example.com/other']);
    $publish('first');
    app(RemovesReplays::class)->remove($this->c['host'], $this->event);
    $first = enaRow('replay', KnowiiNotificationKind::EventReplay)?->cuid;
    expect($first)->not->toBeNull();

    // An event that stays over is the same session: it keeps what was told
    enaMove($this->event, -1);
    expect($this->event->refresh()->replay_notified_at)->not->toBeNull()
        ->and(enaRow('replay', KnowiiNotificationKind::EventReplay)?->cuid)->toBe($first);

    enaMove($this->event, 24 * 7);
    expect($this->event->refresh()->replay_notified_at)->toBeNull()
        ->and(enaWho(KnowiiNotificationKind::EventReplay))->toBe([])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe([])
        // The line of the move is there
        ->and(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['blocker', 'member', 'replay'])
        // The replay of another event keeps its lines
        ->and(enaWho(KnowiiNotificationKind::EventReplay, $other))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes, $other))->toBe(['member']);

    $this->travelTo($this->event->ends_at->addHour());
    $publish('second');
    expect(enaWho(KnowiiNotificationKind::EventReplay))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['admin', 'blocker', 'member'])
        ->and($this->event->refresh()->replay_notified_at)->not->toBeNull();

    Notification::query()->delete();
    app(RemovesReplays::class)->remove($this->c['host'], $this->event);
    $publish('third');
    expect(Notification::query()->count())->toBe(0);
});

test('a replay that goes away before its job runs tells nobody, and the next publication tells the members, once', function (string $act) {
    $this->travelTo($this->event->ends_at->addHour());
    Queue::fake();
    $publish = fn () => app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay', 'published' => true]);
    $run = fn () => Queue::pushed(NotifyEventAnswers::class)->last()->handle(app(Notifies::class));

    $publish();
    $act === 'take back'
        ? app(SavesReplays::class)->save($this->c['host'], $this->event, ['published' => false])
        : app(RemovesReplays::class)->remove($this->c['host'], $this->event);
    $run();
    expect(Notification::query()->count())->toBe(0)
        ->and($this->event->refresh()->replay_notified_at)->toBeNull();

    $publish();
    Queue::assertPushed(NotifyEventAnswers::class, 2);
    $run();
    expect(enaWho(KnowiiNotificationKind::EventReplay))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['admin', 'blocker', 'member'])
        ->and($this->event->refresh()->replay_notified_at)->not->toBeNull();

    // They were told: a publication after "Take back" tells nobody again
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['published' => false]);
    $publish();
    Queue::assertPushed(NotifyEventAnswers::class, 2);
})->with(['take back', 'remove']);

test('an account that is deleted while the members are told gets no line, and the others get theirs', function () {
    $this->travelTo($this->event->ends_at->addHour());
    Queue::fake();
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay', 'published' => true]);
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql) {
        $sql[] = strtolower($query->sql);
        // The job knows its recipients and reads their lines: the account goes at this moment
        if (preg_match('/^select .* from "notifications"/', end($sql)) === 1 && User::query()->whereKey($this->c['member']->id)->exists()) {
            User::query()->whereKey($this->c['member']->id)->toBase()->delete();
        }
    });

    Queue::pushed(NotifyEventAnswers::class)->sole()->handle(app(Notifies::class));

    expect(enaWho(KnowiiNotificationKind::EventReplay))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['admin', 'blocker']);
    // The accounts stay until the commit: the lock comes before the insert
    $steps = array_values(preg_grep('/^select .* from "users" .* order by "id" asc for key share$|^insert into "notifications"/', $sql));
    expect($steps)->toHaveCount(2)->and($steps[0])->toStartWith('select')->and($steps[1])->toStartWith('insert');
});

test('only the first chunk of the replay opens its guard again: the members of a chunk before were told', function (KnowiiEventNotice $notice, ?KnowiiEventChange $change, int $after) {
    $this->travelTo($this->event->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay', 'published' => true]);
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['published' => false]);

    app(Notifies::class)->deliverAnswers($this->event, $notice, $change, null, $this->event->starts_at->toIso8601String(), $after);

    expect($this->event->refresh()->replay_notified_at)->not->toBeNull();
})->with([
    'a later chunk' => [KnowiiEventNotice::Replay, null, 1],
    'a change that is not true any more' => [KnowiiEventNotice::Changed, KnowiiEventChange::Cancelled, 0],
]);

test('a chunk locks the community before the event, as the deletion of a community does: none of the two waits for the other', function () {
    $this->travelTo($this->event->ends_at->addHour());
    Queue::fake();
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay', 'published' => true]);
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql) {
        $sql[] = strtolower($query->sql);
    });

    Queue::pushed(NotifyEventAnswers::class)->sole()->handle(app(Notifies::class));

    $locks = array_values(preg_grep('/ from "(communities|events)" .* for (share|key share|no key update|update)$/', $sql));
    expect($locks)->toHaveCount(2)->and($locks[0])->toContain('from "communities"')->and($locks[1])->toContain('from "events"');
});

test('the replay added by a member who said Yes does not tell that member, and inside Notify::silenced() tells nobody', function () {
    $this->travelTo($this->event->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['admin'], $this->event, ['url' => 'https://video.example.com/replay']);
    expect(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['blocker', 'member']);

    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(['replay_expected' => true]);
    Notify::silenced(fn () => app(SavesReplays::class)->save($this->c['host'], $other, ['url' => 'https://video.example.com/old']));
    expect(Notification::query()->where('event_id', $other->id)->count())->toBe(0)
        ->and($other->refresh()->replay_notified_at)->not->toBeNull();
});

test('a new answer takes away the lines that it does not give', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['place' => 'Room 4']);
    expect(enaRow('member', KnowiiNotificationKind::EventReminder24h))->not->toBeNull();

    // Yes to Replay only: the reminder goes, the line of the change stays
    enaAnswer('member', $this->event, 'replay');
    expect(enaRow('member', KnowiiNotificationKind::EventReminder24h))->toBeNull()
        ->and(enaRow('member', KnowiiNotificationKind::EventChanged))->not->toBeNull();

    // Replay only to No: every line of the event goes
    enaAnswer('member', $this->event, 'no');
    expect(Notification::query()->where('user_id', $this->c['member']->id)->where('event_id', $this->event->id)->count())->toBe(0);

    // A cleared answer too
    app(AnswersEvents::class)->clear($this->c['blocker'], $this->event);
    expect(Notification::query()->where('user_id', $this->c['blocker']->id)->where('event_id', $this->event->id)->count())->toBe(0);
});

test('a block of the host keeps the lines of the own answer; back to draft deletes every line of the event', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    app(BlocksMembers::class)->block($this->c['member'], $this->c['host']);
    expect(enaRow('member', KnowiiNotificationKind::EventReminder24h))->not->toBeNull();

    // A published event with no answer that counts goes back to draft: its lines go with the "new event" lines
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create();
    Notification::query()->create([
        'user_id' => $this->c['member']->id,
        'community_id' => $this->c['community']->id,
        'space_id' => $this->space->id,
        'kind' => KnowiiNotificationKind::EventChanged,
        'event_id' => $event->id,
        'event_change' => 'moved',
        'dedupe_key' => 'event_changed:event:'.$event->id,
    ]);
    app(SetsEventStates::class)->setState($this->c['host'], $event, ['state' => 'draft']);
    expect(Notification::query()->where('event_id', $event->id)->count())->toBe(0)
        ->and($event->refresh()->state)->toBe(KnowiiEventState::Draft);
});

test('the API gives the lines with their kind, reason, change and start, without an author and without a count of people', function () {
    enaMove($this->event, 24, 'host');
    $this->travelTo(CarbonImmutable::parse('2026-11-17T09:00:00Z'));
    enaRemind();

    $items = $this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');
    $byKind = collect($items)->keyBy('kind');
    expect($byKind->keys()->sort()->values()->all())->toBe(['event_changed', 'event_reminder_24h']);

    $changed = $byKind->get('event_changed');
    expect($changed['level'])->toBe(1)
        ->and($changed['reason'])->toBe('answered_event')
        ->and($changed['event_change'])->toBe('moved')
        ->and($changed['event_starts_at'])->toBe('2026-11-18T09:00:00.000000Z')
        ->and($changed['title'])->toBe($this->event->title)
        ->and($changed['actor'])->toBeNull()
        ->and($changed['actors'])->toBe([])
        ->and($changed['others_count'])->toBe(0)
        ->and($changed['items_count'])->toBe(1)
        ->and($changed['target']['event_cuid'])->toBe($this->event->cuid)
        ->and($changed['target']['event_slug'])->toBe($this->event->slug);
    expect($byKind->get('event_reminder_24h')['reason'])->toBe('said_yes')
        ->and($byKind->get('event_reminder_24h')['event_change'])->toBeNull();

    // The two lines of "Needs you" are counted by the bell
    $this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS_COUNT))->assertOk()->assertJsonPath('data.count', 2);

    // The other kinds have no change
    expect(Notification::factory()->make(['kind' => KnowiiNotificationKind::CommentReply])->toResource()->resolve()['event_change'])->toBeNull();
});

test('the replay line of a Yes is under "Following", the one of Replay only under "Needs you"', function () {
    $this->travelTo($this->event->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay']);

    $following = $this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS).'?level=2')->assertOk()->json('data');
    expect(array_column($following, 'kind'))->toBe(['event_replay_yes'])
        ->and($following[0]['reason'])->toBe('said_yes');

    $needs = $this->actingAs($this->c['replay'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');
    expect(array_column($needs, 'kind'))->toBe(['event_replay'])
        ->and($needs[0]['reason'])->toBe('asked_replay');
});

test('no mail goes for these lines in this part', function () {
    Mail::fake();

    enaMove($this->event, 24, 'host');
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    $this->travelTo(CarbonImmutable::parse('2026-11-17T09:00:00Z'));
    enaRemind();
    $this->travelTo(CarbonImmutable::parse('2026-11-18T08:00:00Z'));
    enaRemind();
    $this->travelTo($this->event->refresh()->ends_at->addHour());
    app(SavesReplays::class)->save($this->c['host'], $this->event, ['url' => 'https://video.example.com/replay']);

    expect(Notification::query()->where('event_id', $this->event->id)->count())->toBeGreaterThan(0);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

test('the migration goes down and up again: the check is validated, and the open guards of the events that exist close', function () {
    // The later migration takes the column of the replay link away
    // This table came later, and names it (#1941)
    Schema::dropIfExists('replay_people');
    $later = require database_path('migrations/2027_01_02_100000_create_replays_table.php');
    $later->down();
    $migration = require database_path('migrations/2026_12_19_110000_add_event_reminders_and_notification_event_change.php');
    $check = fn (): ?object => DB::selectOne("select convalidated, pg_get_constraintdef(oid) as definition from pg_constraint where conname = 'notifications_event_change_check'");

    $migration->down();
    expect(Schema::hasColumn('notifications', 'event_change'))->toBeFalse()
        ->and(Schema::hasColumn('events', 'reminded_24h_at'))->toBeFalse()
        ->and($check())->toBeNull();

    // The events of before: one in 10 hours, one in 30 minutes, one next week, one that ended with a replay link
    $soon = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->addHours(10), 'ends_at' => now()->addHours(11)]);
    $verySoon = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
    $past = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create();
    DB::table('events')->where('id', $past->id)->update(['replay_url' => 'https://video.example.com/old']);

    $migration->up();
    expect(Schema::hasColumn('notifications', 'event_change'))->toBeTrue()
        ->and($check()?->convalidated)->toBeTrue()
        ->and($check()?->definition)->toContain("'restored'");
    $guards = fn (EventModel $event): array => array_map(
        static fn ($value): bool => $value !== null,
        (array) DB::table('events')->where('id', $event->id)->first(['reminded_24h_at', 'reminded_1h_at', 'replay_notified_at']),
    );
    expect($guards($soon))->toBe(['reminded_24h_at' => true, 'reminded_1h_at' => false, 'replay_notified_at' => false])
        ->and($guards($verySoon))->toBe(['reminded_24h_at' => true, 'reminded_1h_at' => true, 'replay_notified_at' => false])
        ->and($guards($this->event))->toBe(['reminded_24h_at' => false, 'reminded_1h_at' => false, 'replay_notified_at' => false])
        ->and($guards($past))->toBe(['reminded_24h_at' => true, 'reminded_1h_at' => true, 'replay_notified_at' => true]);

    // A guard that is set keeps its time
    $claimed = '2026-11-01 08:00:00+00';
    DB::table('events')->where('id', $soon->id)->update(['reminded_24h_at' => $claimed]);
    $migration->up();
    expect(CarbonImmutable::parse((string) DB::table('events')->where('id', $soon->id)->value('reminded_24h_at'))->toIso8601String())->toBe('2026-11-01T08:00:00+00:00');

    // The migration runs again from where an earlier run stopped: some columns alone, or a check that is not validated yet
    $migration->down();
    Schema::table('events', static fn (Blueprint $table) => $table->timestampTz('reminded_24h_at')->nullable());
    Schema::table('notifications', static fn (Blueprint $table) => $table->string('event_change')->nullable());
    $migration->up();
    expect($check()?->convalidated)->toBeTrue()->and(Schema::hasColumn('events', 'replay_notified_at'))->toBeTrue();

    DB::statement('ALTER TABLE notifications DROP CONSTRAINT notifications_event_change_check');
    DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_event_change_check CHECK (event_change IS NULL OR event_change IN ('moved', 'details', 'cancelled', 'restored')) NOT VALID");
    expect($check()?->convalidated)->toBeFalse();
    $migration->up();
    expect($check()?->convalidated)->toBeTrue();
});

test('a move with a model loaded before the command claimed the reminder opens the reminder again', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    // The request of the host loads the event, then the command claims the 24-hour reminder
    $stale = EventModel::query()->findOrFail($this->event->id);
    enaRemind();
    expect($this->event->refresh()->reminded_24h_at)->not->toBeNull();

    enaMove($stale, 72, 'host');
    expect($this->event->refresh()->reminded_24h_at)->toBeNull()
        ->and($this->event->starts_at->toIso8601String())->toBe('2026-11-20T09:00:00+00:00');

    $this->travelTo(CarbonImmutable::parse('2026-11-19T09:00:00Z'));
    enaRemind();
    expect(enaWho(KnowiiNotificationKind::EventReminder24h))->toBe(['admin', 'blocker', 'member']);
});

test('a chunk locks the row of the event first, then reads the answers and writes, in one transaction', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    $job = Queue::pushed(NotifyEventAnswers::class)->first();
    $outside = DB::transactionLevel();
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps) {
        $sql = strtolower($query->sql);
        $level = DB::transactionLevel();
        if (preg_match('/from "events" where .* for update$/', $sql) === 1) {
            $steps[] = 'lock at level '.$level;
        } elseif (str_contains($sql, 'from "event_answers"')) {
            $steps[] = 'answers at level '.$level;
        } elseif (str_starts_with($sql, 'insert into "notifications"')) {
            $steps[] = 'write at level '.$level;
        }
    });

    $job->handle(app(Notifies::class));

    $inside = $outside + 1;
    expect($steps)->toBe(["lock at level {$inside}", "answers at level {$inside}", "write at level {$inside}"]);
});

test('a new answer and a reminder: before the job, the reminder is not written; after it, the reminder goes', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    $job = Queue::pushed(NotifyEventAnswers::class)->first();

    // (a) The answer changes before the job takes the lock
    enaAnswer('member', $this->event, 'no');
    $job->handle(app(Notifies::class));
    expect(enaWho(KnowiiNotificationKind::EventReminder24h))->toBe(['admin', 'blocker']);

    // The answer changes after the commit of the job: the prune of the answer takes the reminder away
    enaAnswer('admin', $this->event, 'replay');
    expect(enaWho(KnowiiNotificationKind::EventReminder24h))->toBe(['blocker']);
});

test('a cancel and a reminder: before the job, nothing is written; after it, the reminders go', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-16T09:00:00Z'));
    enaRemind();
    [$job] = Queue::pushed(NotifyEventAnswers::class)->values()->all();

    // (b) The job runs first, then the cancel: the reminders of the cancelled event go
    $job->handle(app(Notifies::class));
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(3);
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);

    // The cancel comes first: the job writes nothing (the retry of the same job)
    $job->handle(app(Notifies::class));
    expect(Notification::query()->where('kind', KnowiiNotificationKind::EventReminder24h->value)->count())->toBe(0);
});

test('a move and a cancel in either order: the line of the member says "cancelled"', function () {
    Queue::fake();
    enaMove($this->event, 24, 'host');
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    [$move, $cancel] = Queue::pushed(NotifyEventAnswers::class)->values()->all();
    expect($move->change?->value)->toBe('moved')->and($cancel->change?->value)->toBe('cancelled');

    // (c) The cancel runs first: the job of the move finds a cancelled event and writes nothing
    $cancel->handle(app(Notifies::class));
    $move->handle(app(Notifies::class));
    expect(enaRow('member', KnowiiNotificationKind::EventChanged)?->event_change?->value)->toBe('cancelled');

    // The job of the move runs before the cancel: the cancel then updates the same row
    Notification::query()->delete();
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'published']);
    enaMove($this->event, 24, 'host');
    $move = Queue::pushed(NotifyEventAnswers::class)->values()->last();
    $move->handle(app(Notifies::class));
    expect(enaRow('member', KnowiiNotificationKind::EventChanged)?->event_change?->value)->toBe('moved');
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    $cancel = Queue::pushed(NotifyEventAnswers::class)->values()->last();
    $cancel->handle(app(Notifies::class));
    expect(enaRow('member', KnowiiNotificationKind::EventChanged)?->event_change?->value)->toBe('cancelled')
        ->and(Notification::query()->where('user_id', $this->c['member']->id)->where('kind', KnowiiNotificationKind::EventChanged->value)->count())->toBe(1);
});

test('each change starts the age of the open line again: the retention does not delete a line that a change renewed', function () {
    config(['retention.notifications_unread_days' => 90]);
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => now()->addMonths(5), 'ends_at' => now()->addMonths(5)->addHour()]);
    enaAnswer('member', $event, 'yes');

    app(UpdatesEvents::class)->update($this->c['host'], $event, ['place' => 'Room 4']);
    $this->travel(89)->days();
    app(UpdatesEvents::class)->update($this->c['host'], $event, ['place' => 'Room 5']);
    expect(enaRow('member', KnowiiNotificationKind::EventChanged, $event)?->created_at->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(2)->days();
    $this->artisan('retention:prune')->assertSuccessful();
    expect(enaRow('member', KnowiiNotificationKind::EventChanged, $event))->not->toBeNull();
});

test('a new place or meeting address of an event whose address is for the Yes answers goes to those who see the address only', function () {
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    // The owner said Replay only: as an admin of the community, the owner sees the address
    enaAnswer('owner', $this->event, 'replay');

    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['meeting_url' => 'https://meet.example.com/new-room']);
    expect(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['admin', 'blocker', 'member', 'owner']);

    // A move still tells Replay only
    enaMove($this->event, 2, 'host');
    expect(enaWho(KnowiiNotificationKind::EventChanged))->toBe(['admin', 'blocker', 'member', 'owner', 'replay']);
});

test('the lines carry the end of the event and, for the 1-hour reminder, whether the event has a meeting address', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:00:00Z'));
    enaRemind();
    $line = collect($this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->firstWhere('kind', 'event_reminder_1h');
    expect($line['event_ends_at'])->toBe('2026-11-17T10:00:00.000000Z')
        ->and($line['can_join'])->toBeTrue();

    // An event that ended has nothing to join
    $this->travelTo(CarbonImmutable::parse('2026-11-17T10:01:00Z'));
    $line = collect($this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->firstWhere('kind', 'event_reminder_1h');
    expect($line['can_join'])->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2026-11-17T08:00:00Z'));

    // Without a meeting address there is nothing to join
    $this->event->update(['meeting_url' => null]);
    $line = collect($this->actingAs($this->c['member'])->getJson(ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data'))->firstWhere('kind', 'event_reminder_1h');
    expect($line['can_join'])->toBeFalse();
    // Only the 1-hour reminder has it
    expect(Notification::factory()->make(['kind' => KnowiiNotificationKind::CommentReply])->toResource()->resolve()['can_join'])->toBeFalse();
});

test('the replies and the mentions have an email, and no other kind (#1393)', function () {
    $mailed = array_values(array_filter(KnowiiNotificationKind::cases(), static fn (KnowiiNotificationKind $kind): bool => $kind->emailGroup() !== null));

    expect($mailed)->toEqualCanonicalizing([KnowiiNotificationKind::Mention, KnowiiNotificationKind::CommentReply, KnowiiNotificationKind::PostComment, KnowiiNotificationKind::EventComment, KnowiiNotificationKind::LessonComment])
        // The email reads the items of these kinds
        ->and(NotificationMailItems::KINDS)->toEqualCanonicalizing($mailed);
    foreach ($mailed as $kind) {
        expect($kind->emailGroup())->toBe(KnowiiNotificationEmailGroup::RepliesAndMentions);
    }
});

test('the "Catch up" card gives the kind, the change and the times of a line of an event', function () {
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);

    $lines = $this->actingAs($this->c['member'])
        ->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_CATCH_UP, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]).'?since='.now()->subDays(10)->toDateString())
        ->assertOk()
        ->json('data.lines');
    $line = collect($lines)->firstWhere('notification_kind', 'event_changed');
    expect($line['kind'])->toBe('needs_you')
        ->and($line['event_change'])->toBe('cancelled')
        ->and($line['event_starts_at'])->toBe('2026-11-17T09:00:00.000000Z')
        ->and($line['event_ends_at'])->toBe('2026-11-17T10:00:00.000000Z')
        ->and($line['author'])->toBeNull();
});
