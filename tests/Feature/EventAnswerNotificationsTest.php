<?php

use App\Actions\Notifications\Notify;
use App\ApiRoutes;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\CreatesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Notifications\ChoosesSpaceLevels;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Users\BlocksMembers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiEventState;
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
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => 'https://video.example.com/replay']);

    expect(enaWho(KnowiiNotificationKind::EventReplay))->toBe(['replay'])
        ->and(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['admin', 'blocker', 'member'])
        ->and(enaRow('replay', KnowiiNotificationKind::EventReplay)->kind->level())->toBe(1)
        ->and(enaRow('member', KnowiiNotificationKind::EventReplayYes)->kind->level())->toBe(2)
        ->and($this->event->refresh()->replay_notified_at)->not->toBeNull();

    // A new link, or a link removed and added again, tells nobody
    Notification::query()->delete();
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => 'https://video.example.com/other']);
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => null]);
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => 'https://video.example.com/again']);
    expect(Notification::query()->count())->toBe(0);
});

test('the replay added by a member who said Yes does not tell that member, and inside Notify::silenced() tells nobody', function () {
    $this->travelTo($this->event->ends_at->addHour());
    app(UpdatesEvents::class)->update($this->c['admin'], $this->event, ['replay_url' => 'https://video.example.com/replay']);
    expect(enaWho(KnowiiNotificationKind::EventReplayYes))->toBe(['blocker', 'member']);

    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->past()->create(['replay_expected' => true]);
    Notify::silenced(fn () => app(UpdatesEvents::class)->update($this->c['host'], $other, ['replay_url' => 'https://video.example.com/old']));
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
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => 'https://video.example.com/replay']);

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
    app(UpdatesEvents::class)->update($this->c['host'], $this->event, ['replay_url' => 'https://video.example.com/replay']);

    expect(Notification::query()->where('event_id', $this->event->id)->count())->toBeGreaterThan(0);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});
