<?php

namespace App\Actions\Events;

use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Exceptions\ConflictException;
use App\Jobs\TellAboutFilms;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\User;
use App\Support\Files\LooseFiles;
use App\Support\Films\FilmMaking;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use App\Support\StorageUse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * "Take me out" (#1941, ADR 0104): the yes of a person does not count any more, for every recording of one event. A film is made only from
 * files with a yes that counts (RecorderList::proofsOf), so this one mark takes them out of the raw files, of a film that waits or is made,
 * and of each later one.
 *
 * 1. In an open room their answer becomes a no first, and the recorder gets a list without them. Then a list gets its number: each yes of an
 *    older list is out. A yes that they say after it is another one, and it counts.
 * 2. One transaction, with the locks of FinishFilms::store (the account, the community, the event): the marks, the files to check again, and the replay. The film that shows them
 *    goes at once. When it can be made again, the replay waits for the new one. FinishFilms publishes that one by itself, or
 *    leaves it to a person when it has a session that nobody has watched. When not, nobody but the team watches it from now on
 *    (`replays.taken_out_at`).
 *
 * From the commit on no later step can bring them back: a film that is made or copied now has another sum (FilmWork::isOfNow), and what has
 * to happen after the commit is done by `rooms:settle` when this process stops. No log line says who it was.
 */
class TakePeopleOut implements TakesPeopleOut
{
    public const string RECORDED_NOW_MESSAGE = "Press 'Stop recording me' in the room first.";

    /**
     * The transaction runs again after a deadlock, at most this many times in all: a change of the owner of the community locks the
     * community first, and then the accounts
     */
    private const int ATTEMPTS = 3;

    final public function takeOutOneself(User $user, string $event): void
    {
        // One question for "no such event" and "no yes of yours": the answer is the same, and nothing else is asked
        $event = OwnRecordings::query($user)->where('cuid', $event)->firstOrFail();
        $session = RoomSessions::openOf($event);
        if ($session !== null && Recordings::exist() && Recordings::activeOf($session) !== null) {
            $mine = array_values(array_filter(app(MediaServer::class)->people($session->room_name), static fn (MediaPerson $person): bool => $person->identity === $user->cuid));
            throw_if(Recordings::holdsSomebody($session, $mine), new ConflictException(self::RECORDED_NOW_MESSAGE));
        }

        self::now($user, $event, $user, isByTeam: false);
    }

    final public function takeOut(User $user, Event $event, string $personCuid): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        // Nobody else: the team never learns who said yes and is in no film
        $person = User::query()->where('cuid', $personCuid)
            ->whereIn('id', ReplayPerson::query()->whereNotNull('user_id')->whereIn('replay_id', Replay::query()->where('event_id', $event->id)->select('id'))->select('user_id'))->firstOrFail();

        return self::now($person, $event, $user, isByTeam: true);
    }

    private static function now(User $person, Event $event, User $by, bool $isByTeam): Event
    {
        $session = RoomSessions::openOf($event);
        $lastYes = $session === null ? null : Recordings::drop($session, $person->cuid, $isByTeam);
        $list = RecorderList::nextNumber();
        // The yes can have the clock of another server
        $at = max(CarbonImmutable::now(), $lastYes);
        $change = null;
        $isOnlyNames = false;

        DB::transaction(static function () use ($person, $event, $isByTeam, $lastYes, $list, $at, &$change, &$isOnlyNames): void {
            // An account that is deleted at this moment comes after this, or was here before: then nobody can say who it was
            User::query()->whereKey($person->id)->lock('for key share')->firstOrFail(['id']);
            StorageUse::record($event->community, static function () use ($person, $event, $isByTeam, $lastYes, $list, $at, &$change, &$isOnlyNames): ?Replay {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                // Before the marks: after them the files are checked again, and until then their rows say nothing (RecordingParts::isWhole)
                $canBeMadeAgain = $locked->replay !== null && FilmMaking::canMakeAgain($locked->replay);
                $isNew = self::mark($person, $event, $isByTeam, $lastYes !== null, $list, $at);

                $hadFilm = $locked->replay?->path !== null;
                $change = ReplayChange::in($locked, static function (Event $event, ?Replay $replay) use ($person, $at, $isNew, $canBeMadeAgain, &$isOnlyNames): void {
                    $isOnlyNames = self::takeOutOf($replay, $person, $at, $isNew, $canBeMadeAgain);
                });
                if ($hadFilm && $locked->replay->state === KnowiiReplayState::Failed) {
                    // After the change, which takes the older messages away
                    TellAboutFilms::dispatch($locked->replay->id);
                }

                return $locked->replay;
            });
        }, self::ATTEMPTS);
        $change?->tell($by);
        if ($isOnlyNames) {
            event(ReplayChanged::for($event));
        }
        Log::info('A person was taken out of the recordings of an event', ['event' => $event->cuid]);

        return $event->refresh();
    }

    /**
     * No yes of an older list counts any more
     *
     * @param  bool  $endedYes  A yes ended a moment ago, and the list with it can be written after this transaction. Then the moment of now
     *                          is in the older rows too: the proofs ask for it (RecorderList::proofsOf)
     * @return bool Whether a yes counted until now
     */
    private static function mark(User $person, Event $event, bool $isByTeam, bool $endedYes, int $list, CarbonImmutable $at): bool
    {
        $new = RecordingPerson::query()->where('user_id', $person->id)->whereIn('recording_id', Recording::query()->where('event_id', $event->id)->select('id'))->where('first_list', '<=', $list)->whereNull('taken_out_at');
        // Before the marks: a second time checks nothing again
        RecordingParts::checkAgain($new->clone());
        $isNew = $new->exists();
        if ($endedYes || $isNew) {
            DB::update(
                'UPDATE recording_people SET taken_out_at = GREATEST(?::timestamp(3), agreed_at), taken_out_by_team = ?, updated_at = ? WHERE user_id = ? AND first_list <= ? AND recording_id IN (SELECT id FROM recordings WHERE event_id = ?)',
                [$at->format('Y-m-d H:i:s.v'), $isByTeam, now(), $person->id, $list, $event->id],
            );
        }

        return $isNew;
    }

    /**
     * @return bool A film that the team keeps shows one more person who went out. The version of the replay does not say it
     */
    private static function takeOutOf(?Replay $replay, User $person, CarbonImmutable $at, bool $isNew, bool $canBeMadeAgain): bool
    {
        if ($replay?->source !== KnowiiReplaySource::Recording || $replay->path === null || $replay->people()->where('user_id', $person->id)->doesntExist()) {
            return false;
        }
        if (! $isNew && $replay->taken_out_at !== null) {
            // A second press. The team keeps this film, also when it could be made again by now
            return false;
        }
        if (! $canBeMadeAgain) {
            $isSecond = $replay->taken_out_at !== null;
            $replay->update(['published_at' => null, 'published_by_id' => null, 'taken_out_at' => $replay->taken_out_at ?? $at]);

            return $isSecond;
        }
        // After the last person there is no replay, and nobody waits for one
        $isLast = $replay->people()->where('user_id', '!=', $person->id)->doesntExist();
        LooseFiles::goingOne($replay->disk, $replay->path);
        $replay->update(['disk' => null, 'path' => null, 'size_bytes' => null, 'duration_ms' => null, 'taken_out_at' => null, ...FilmMaking::fromTheStart(), ...$isLast ? ['state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::Empty] : []]);

        return false;
    }
}
