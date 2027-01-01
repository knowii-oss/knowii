<?php

namespace App\Support\Films;

use App\Constants;
use App\Contracts\Notifications\PrunesNotifications;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Mail\ReplayNotice;
use App\Models\Community;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\EventTeam;
use App\Support\ModerationNotices;
use App\Support\NotificationAccess;
use App\Support\NotificationEvents;
use App\Support\SpaceNotificationLevels;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Visus\Cuid2\Cuid2;

/**
 * The message `event_recording` (#1940, ADR 0042): "The film of <event> is ready", or "There is no film of <event>". When the members had a
 * replay before, it says that the film waits for a person: a film can come back by itself, and this one does not.
 *
 * It is for the host and for who started a recording, while they run the event. An event whose host does not run it any more tells the
 * owner and the admins. Nobody who muted the space has the line. The emails about a last day go to them too: a film goes for good.
 *
 * The line waits for a decision, so it stands as long as there is one to make: until the replay is published, removed or tried again. It
 * holds no words: they are the ones of the replay of now. A replay that could not be made again after somebody went out (#1941) waits too:
 * the members cannot watch it, and only the team can try again.
 *
 * A film that is deleted on a day (FilmsThatGo) has two messages, each with an email: at once, and again two days before the end. The second
 * line takes the place of the first one. `replays.goes_told` counts them in the transaction that writes them, so each comes at most once,
 * whatever stops. Neither says who went out. When the film is gone, whoever went out of it hears it too, with a kind of its own:
 * also a person who left the community.
 *
 * A person who did not agree to be in the replay (ReplayRequests) has two messages of the same kind: at once to the same people, and two days
 * before its day to everybody who runs the event. `replay_requests.told` counts them. People whose days are close together share the second one.
 * An event has one line for them, until the last answer. Who muted the space has no line, and gets the emails.
 *
 * Somebody who went out of a film that the team could download (`tellOut`) is a line for everybody who can publish it, whoever took them out, without a
 * name and without an email: their copies are out of our reach. Whoever did it has no line. Whoever the team took out hears it in a line of their own.
 */
final class FilmMessages
{
    // The key of a line about the people who did not agree. The id of the event comes after it
    public const string KEY_OF_REQUESTS = 'event_recording:requests:';

    // The newer film of an event (`is_next`) has a line of its own, beside the one about the replay of now
    public const string KEY_OF_NEXT = 'event_recording:next:';

    // Somebody went out of a film. It asks for no decision, so it stays whatever happens with the replay
    public const string KEY_OF_OUT = 'event_recording:out:';

    private const string DELETE_COPIES = 'Delete each copy that you downloaded';

    public static function tell(int $replayId): void
    {
        DB::transaction(static function () use ($replayId): void {
            $ofReplay = Replay::query()->whereKey($replayId)->first(['event_id', 'community_id']);
            // The community, the event, the replay, as every other one
            Community::query()->whereKey($ofReplay?->community_id)->lock('for key share')->first(['id']);
            $event = Event::query()->with(['community.owner', 'space', 'host'])->whereKey($ofReplay?->event_id)->lockForUpdate()->first();
            $event?->setRelation('replay', $event->replay()->lockForUpdate()->first());
            $film = $event?->replay?->id === $replayId ? $event->replay : $event?->nextReplay()->whereKey($replayId)->lockForUpdate()->first();
            if ($event === null || $film === null || ! self::waitsForTheTeam($film)) {
                return;
            }
            $message = self::dueOf($film);
            if ($film->goes_at !== null) {
                if ($message <= $film->goes_told) {
                    return;
                }
                // No date of the replay changes: nobody did anything with it
                Replay::query()->whereKey($film->id)->toBase()->update(['goes_told' => $message]);
                app(PrunesNotifications::class)->forEventFilm($event);
            }
            $ids = self::whoIsTold($event);
            // An account that is deleted at this moment gets no line
            $people = User::query()->whereKey($ids)->orderBy('id')->lock('for key share')->get();
            // One line for a person and an event: the unique index makes a second run harmless
            self::write($event, $people->except(SpaceNotificationLevels::mutedAmong($event->space, null, $ids)), KnowiiNotificationKind::EventRecording, ($film->is_next ? 'next' : ['event', 'goes', 'goes_soon'][$message]).':'.$event->id, $event->space_id);
            if ($message > 0) {
                self::mail($event, $people, $message === 1 ? ReplayNotice::GOES : ReplayNotice::GOES_SOON);
            }
        });
    }

    /**
     * Each of the two messages at most once, and none about a request that is answered or whose day is over
     */
    public static function tellRequest(int $requestId): void
    {
        DB::transaction(static function () use ($requestId): void {
            $of = ReplayRequest::query()->whereKey($requestId)->first(['event_id', 'community_id']);
            Community::query()->whereKey($of?->community_id)->lock('for key share')->first(['id']);
            $event = Event::query()->with(['community.owner', 'space', 'host'])->whereKey($of?->event_id)->lockForUpdate()->first();
            $request = $event?->openReplayRequests()->whereKey($requestId)->where('due_at', '>', now())->first();
            $message = $request?->due_at->lte(now()->addDays(ReplayRequests::REMINDER_DAYS)) === true ? 2 : 1;
            if ($event === null || $request === null || $message <= $request->told) {
                return;
            }
            $request->update(['told' => $message]);
            if ($message === 2) {
                // Several people ask about one replay: one reminder for the ones whose day is in the next 24 hours after it. It says the first day
                $event->openReplayRequests()->where('due_at', '>', now())->where('due_at', '<=', now()->addDays(ReplayRequests::REMINDER_DAYS + 1))->update(['told' => $message]);
            }
            // The new line has the first of all days. Whoever had one because a day is near keeps it
            $isNear = $message === 2 || $event->openReplayRequests()->where('told', 2)->exists();
            app(PrunesNotifications::class)->forEventFilm($event, self::KEY_OF_REQUESTS);
            $ids = ! $isNear ? self::whoIsTold($event) : array_values(EventTeam::of($event)->map(static fn (User $user): int => $user->id)->all());
            $people = User::query()->whereKey($ids)->orderBy('id')->lock('for key share')->get();
            // No line for who muted the space, but the email: without an answer the replay goes offline
            self::write($event, $people->except(SpaceNotificationLevels::mutedAmong($event->space, null, $ids)), KnowiiNotificationKind::EventRecording, 'requests:'.$event->id, $event->space_id);
            self::mail($event, $people, $message === 1 ? ReplayNotice::ASKED : ReplayNotice::ASKED_SOON);
        });
    }

    /**
     * Each minute: the films whose end is near, and the ones whose first message was lost. And the requests whose day is near
     */
    public static function remind(): void
    {
        $films = Replay::query()->where('goes_at', '>', now())
            ->where(static fn (Builder $film): Builder => $film->where('goes_told', 0)->orWhere(static fn (Builder $soon): Builder => $soon->where('goes_told', 1)->where('goes_at', '<=', now()->addDays(FilmsThatGo::REMINDER_DAYS))))
            ->orderBy('id')->get(['id']);
        foreach ($films as $film) {
            // At most once, whatever the job of the first moment does now
            rescue(static fn () => self::tell($film->id));
        }
        foreach (ReplayRequest::query()->whereNull('answered_at')->where('told', 1)->where('due_at', '>', now())->where('due_at', '<=', now()->addDays(ReplayRequests::REMINDER_DAYS))->orderBy('id')->get(['id']) as $request) {
            rescue(static fn () => self::tellRequest($request->id));
        }
    }

    /**
     * The film that this person went out of is deleted, and nobody can watch it here any more. One message about one film
     *
     * @param  string  $film  Which film of the event it was
     */
    public static function tellGone(int $eventId, int $userId, string $film): void
    {
        DB::transaction(static function () use ($eventId, $userId, $film): void {
            $event = Event::query()->whereKey($eventId)->lock('for key share')->first();
            $people = User::query()->whereKey($userId)->lock('for no key update')->get();
            $mine = Notification::query()->where('user_id', $userId)->where('event_id', $eventId)->where('kind', KnowiiNotificationKind::ReplayGone);
            $key = $film.':'.$eventId;
            if ($event === null || $people->isEmpty() || $mine->clone()->where('dedupe_key', self::key(KnowiiNotificationKind::ReplayGone, $key))->exists()) {
                return;
            }
            // About the film of before
            $mine->delete();
            self::write($event, $people, KnowiiNotificationKind::ReplayGone, $key);
            self::mail($event, $people, ReplayNotice::GONE);
        });
    }

    /**
     * Somebody went out of a film that the team could download. The other people who can publish the replay hear it, and at most one such line for an event
     * waits for each of them
     *
     * @param  ?int  $byId  Who did it: the person, or one of the team. Null: the operator, or the list of removals after a restore
     * @param  bool  $isPersonTold  The team took the person out, and they do not know it yet
     * @param  bool  $isHeard  The host and who recorded have another line of the same act: that the film goes
     * @param  CarbonInterface  $at  When it happened: a line of after it is about this act, and a retry writes no second one
     */
    public static function tellOut(int $eventId, int $personId, ?int $byId, bool $isPersonTold, bool $isHeard, CarbonInterface $at): void
    {
        DB::transaction(static function () use ($eventId, $personId, $byId, $isPersonTold, $isHeard, $at): void {
            Community::query()->whereKey(Event::query()->whereKey($eventId)->select('community_id'))->lock('for key share')->first(['id']);
            $event = Event::query()->with(['community.owner', 'space', 'host'])->whereKey($eventId)->lockForUpdate()->first();
            if ($event === null) {
                return;
            }
            $team = array_values(EventTeam::of($event)->map(static fn (User $user): int => $user->id)->all());
            $ids = array_values(array_diff($team, [$personId, $byId], $isHeard ? self::whoIsTold($event) : []));
            $people = User::query()->whereKey([...$ids, ...$isPersonTold ? [$personId] : []])->orderBy('id')->lock('for key share')->get();
            self::writeOut($event, $people->only($ids)->except(SpaceNotificationLevels::mutedAmong($event->space, null, $ids)), KnowiiNotificationKind::EventRecording, 'out:'.$event->id, $event->space_id, $at);
            // About their own voice and picture, so muting the space does not stop it. Without access to the event, the line leads to their list of recordings
            $told = $people->except($ids)->loadMissing(['communities', 'accessGroups']);
            $spaceId = $told->contains(static fn (User $person): bool => NotificationAccess::canView($person, $event->community, $event->space)) ? $event->space_id : null;
            self::writeOut($event, $told, KnowiiNotificationKind::ReplayOut, (string) $event->id, $spaceId, $at);
        });
    }

    /**
     * A line that waits says it already. One that was read, or that the list folds away with the older ones, is news again
     *
     * @param  Collection<int, User>  $people
     */
    private static function writeOut(Event $event, Collection $people, KnowiiNotificationKind $kind, string $key, ?int $spaceId, CarbonInterface $at): void
    {
        Notification::query()->where('event_id', $event->id)->where('dedupe_key', self::key($kind, $key))->whereIn('user_id', $people->modelKeys())->where('created_at', '<', $at)
            ->where(static fn (Builder $over): Builder => $over->whereNotNull('read_at')->orWhere('updated_at', '<', now()->subDays(Constants::NOTIFICATIONS_FOLD_DAYS)))->delete();
        self::write($event, $people, $kind, $key, $spaceId);
    }

    private static function key(KnowiiNotificationKind $kind, string $key): string
    {
        return $kind->value.':'.$key;
    }

    /**
     * @param  Collection<int, User>  $people
     */
    private static function write(Event $event, Collection $people, KnowiiNotificationKind $kind, string $key, ?int $spaceId = null): void
    {
        $rows = $people->map(static fn (User $user): array => [
            'cuid' => (new Cuid2(24))->toString(), 'user_id' => $user->id, 'community_id' => $event->community_id, 'space_id' => $spaceId, 'event_id' => $event->id,
            'kind' => $kind->value, 'dedupe_key' => self::key($kind, $key), 'created_at' => now(), 'updated_at' => now(),
        ])->all();
        Notification::query()->insertOrIgnore($rows);
        NotificationEvents::changed(Notification::query()->whereIn('cuid', array_column($rows, 'cuid'))->get(['id', 'cuid', 'user_id', 'community_id']));
    }

    /**
     * @param  Collection<int, User>  $people
     * @param  ReplayNotice::GOES|ReplayNotice::GOES_SOON|ReplayNotice::GONE|ReplayNotice::ASKED|ReplayNotice::ASKED_SOON  $about
     */
    private static function mail(Event $event, Collection $people, string $about): void
    {
        foreach ($people as $reader) {
            if (ModerationNotices::mailRefusal($reader) === null) {
                Mail::queue((new ReplayNotice($reader, $event, $about))->recordDelivery($reader));
            }
        }
    }

    /**
     * Which message about its last day is due: 1 at once, 2 near the end. 0: this film has no last day, or it is over
     */
    private static function dueOf(Replay $film): int
    {
        return match (true) {
            $film->goes_at === null || $film->goes_at->lte(now()) => 0,
            $film->goes_at->lte(now()->addDays(FilmsThatGo::REMINDER_DAYS)) => 2,
            default => 1,
        };
    }

    /**
     * The words of a line, or null for a line of another kind. The title keeps the direction of its own letters
     */
    public static function ofLine(Notification $notification): ?string
    {
        if (! in_array($notification->kind, [KnowiiNotificationKind::EventRecording, KnowiiNotificationKind::ReplayGone, KnowiiNotificationKind::ReplayOut], true) || $notification->event === null) {
            return null;
        }
        $title = "\u{2068}{$notification->event->title}\u{2069}";
        if ($notification->kind === KnowiiNotificationKind::ReplayGone) {
            return "The replay of {$title} that you were in is deleted";
        }
        if ($notification->kind === KnowiiNotificationKind::ReplayOut) {
            return "The people who run this event or this site took you out of the replay of {$title}";
        }
        if (self::isAbout(self::KEY_OF_OUT, $notification)) {
            return "A person went out of the replay of {$title}. ".self::DELETE_COPIES;
        }

        $film = $notification->event->replay;
        if (self::isAbout(self::KEY_OF_NEXT, $notification)) {
            return match (true) {
                $notification->event->nextReplay?->failed_reason === KnowiiFilmProblem::TakenOut => "The new replay of {$title} is deleted, because a person went out of it. ".self::DELETE_COPIES,
                $notification->event->nextReplay?->state === KnowiiReplayState::Failed => "The new replay of {$title} could not be made",
                default => "The new replay of {$title} is ready",
            };
        }
        if (self::isAbout(self::KEY_OF_REQUESTS, $notification)) {
            return "Somebody did not agree to be in the replay of {$title}. ".(self::dayOf($notification) === null ? 'It is offline now, and they wait for your answer' : 'Without your answer, it goes offline');
        }

        return match (true) {
            // The client writes the day after it, in the zone of the reader (`goes_at`)
            $film?->goes_at !== null => "A person went out of the replay of {$title}, so it will be deleted",
            // Also when nobody else was in it
            $film?->failed_reason === KnowiiFilmProblem::TakenOut || ($film?->failed_reason === KnowiiFilmProblem::Empty && $film->isMadeAgain()) => "The replay of {$title} is deleted, because a person went out of it. ".self::DELETE_COPIES,
            $film?->state === KnowiiReplayState::Ready && $film->published_at === null && $notification->event->replay_notified_at !== null => "The film of {$title} is ready, and it waits for you to publish it",
            $film?->state !== KnowiiReplayState::Failed => "The film of {$title} is ready",
            // The members had it: it was made again without a person (#1941)
            $film->published_at !== null => "The replay of {$title} could not be made again",
            default => "There is no film of {$title}",
        };
    }

    private static function isAbout(string $key, Notification $notification): bool
    {
        return $notification->event !== null && $notification->dedupe_key === $key.$notification->event->id;
    }

    /**
     * The day that a line about a replay says: when its film is deleted, or when it goes offline without an answer
     */
    public static function dayOf(Notification $notification): ?CarbonInterface
    {
        // A newer film has no last day, and the line about a person who went out is about the copies
        $event = $notification->kind === KnowiiNotificationKind::EventRecording && ! self::isAbout(self::KEY_OF_NEXT, $notification) && ! self::isAbout(self::KEY_OF_OUT, $notification) ? $notification->event : null;
        $isAboutRequests = self::isAbout(self::KEY_OF_REQUESTS, $notification);
        $day = $isAboutRequests && $event?->replay?->published_at !== null ? $event->openReplayRequests->first()?->due_at : null;

        return $isAboutRequests ? ($day?->isFuture() === true ? $day : null) : $event?->replay?->goes_at;
    }

    /**
     * What the lines about a film need, with the same number of queries for one as for many
     *
     * @param  Collection<int, Notification>  $rows
     */
    public static function load(Collection $rows): void
    {
        self::among($rows)->loadMissing(['event.replay', 'event.nextReplay', 'event.openReplayRequests']);
    }

    /**
     * The lines about a film that their person can still act on, by id
     *
     * @param  Collection<int, Notification>  $rows
     * @param  Collection<int, User>  $users  By id
     * @return array<int, true>
     */
    public static function standing(Collection $rows, Collection $users): array
    {
        // All that the policy of an event reads (SpacePolicy), for the events of several spaces at once
        $rows = self::among($rows)->loadMissing(['event.replay', 'event.nextReplay', 'event.openReplayRequests', 'event.community', 'event.space.community', 'event.space.accessGroups', 'event.space.spaceGroup.accessGroups']);
        $communities = $rows->map(static fn (Notification $row): ?Community => $row->event?->community)->filter()->unique('id')->values()->all();

        return CommunityRoles::withKnownAdminsIn($communities, array_values($rows->map(static fn (Notification $row): int => $row->user_id)->unique()->all()), static function () use ($rows, $users): array {
            $standing = [];
            foreach ($rows as $row) {
                $user = $users->get($row->user_id);
                $waits = match (true) {
                    self::isAbout(self::KEY_OF_OUT, $row) => true,
                    self::isAbout(self::KEY_OF_REQUESTS, $row) => $row->event?->openReplayRequests->isNotEmpty() === true,
                    default => self::waitsForTheTeam(self::isAbout(self::KEY_OF_NEXT, $row) ? $row->event?->nextReplay : $row->event?->replay),
                };
                if ($user !== null && $waits && Gate::forUser($user)->allows('manageReplay', $row->event)) {
                    $standing[$row->id] = true;
                }
            }

            return $standing;
        });
    }

    /**
     * @param  Collection<int, Notification>  $rows
     * @return Collection<int, Notification>
     */
    private static function among(Collection $rows): Collection
    {
        return $rows->filter(static fn (Notification $row): bool => $row->kind === KnowiiNotificationKind::EventRecording);
    }

    private static function waitsForTheTeam(?Replay $film): bool
    {
        return $film?->source === KnowiiReplaySource::Recording
            && ($film->state === KnowiiReplayState::Failed || ($film->state === KnowiiReplayState::Ready && $film->published_at === null));
    }

    /**
     * @return list<int>
     */
    private static function whoIsTold(Event $event): array
    {
        $team = EventTeam::of($event);
        if ($team->contains('id', $event->host_id)) {
            $starters = Recording::query()->where('event_id', $event->id)->whereNotNull('started_by_id')->pluck('started_by_id')->push($event->host_id);
            $team = $team->whereIn('id', $starters);
        }

        return array_values($team->map(static fn (User $user): int => $user->id)->all());
    }
}
