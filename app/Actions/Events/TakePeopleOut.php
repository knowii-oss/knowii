<?php

namespace App\Actions\Events;

use App\Contracts\Events\TakesPeopleOut;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplayAnswer;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Events\Events\ReplayChanged;
use App\Exceptions\ConflictException;
use App\Jobs\TellAboutFilms;
use App\Jobs\TellThatSomebodyIsOut;
use App\Jobs\WriteRemoval;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Files\LooseFiles;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\ReplayRequests;
use App\Support\Removals\RemovalLine;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\OwnRecordings;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use App\Support\StorageUse;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 *    leaves it to a person when it has a session that nobody has watched. When not, nobody but the team watches it from now on, and it
 *    has a last day (FilmsThatGo). A newer film of the event goes its own way in the same transaction: it waits for its next one too, after the
 *    replay of now, or it is deleted at once, because the members have another one.
 *
 * The list of removals gets a line in the same transaction: after a restore, it happens again (`takeOutAgain`).
 *
 * An account that is deleted takes the person out of all their films in the one transaction of its deletion (`takeOutWithAccount`): a stop in
 * the middle changes nothing at all.
 *
 * From the commit on no later step can bring them back: a film that is made or copied now has another sum (FilmWork::isOfNow), and what has
 * to happen after the commit is done by `rooms:settle` when this process stops. No log line says who it was.
 */
class TakePeopleOut implements TakesPeopleOut
{
    public const string RECORDED_NOW_MESSAGE = "Press 'Stop recording me' in the room first.";

    /**
     * The transaction runs again after a deadlock, at most this many times in all: the deletion of another account of the event takes the
     * rows in another order
     */
    private const int ATTEMPTS = 3;

    final public function takeOutOneself(User $user, string $event): void
    {
        // One question for "no such event" and "no yes of yours": the answer is the same, and nothing else is asked
        $event = OwnRecordings::query($user)->where('cuid', $event)->whereIn('id', OwnRecordings::recordingsOf($user)->select('event_id'))->firstOrFail();
        $session = RoomSessions::openOf($event);
        if ($session !== null && Recordings::exist() && Recordings::activeOf($session) !== null) {
            $mine = array_values(array_filter(app(MediaServer::class)->people($session->room_name), static fn (MediaPerson $person): bool => $person->identity === $user->cuid));
            throw_if(Recordings::holdsSomebody($session, $mine), new ConflictException(self::RECORDED_NOW_MESSAGE));
        }

        self::now($user, $event, $user, isByTeam: false);
    }

    final public function takeOut(User $user, Event $event, string $personCuid, ?ReplayRequest $asked = null): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        // Nobody else: the team never learns who said yes and is in no film
        // A request is about the replay that the members have, so its answer names a person of that one
        $replays = Replay::query()->where('event_id', $event->id)->when($asked !== null, static fn (Builder $its): Builder => $its->where('is_next', false));
        $person = User::query()->where('cuid', $personCuid)
            ->whereIn('id', ReplayPerson::query()->whereNotNull('user_id')->whereIn('replay_id', $replays->select('id'))->select('user_id'))->firstOrFail();

        return self::now($person, $event, $user, isByTeam: true, asked: $asked);
    }

    final public function takeOutFor(User $person, Event $event): void
    {
        self::now($person, $event, null, isByTeam: true);
    }

    final public function takeOutAgain(User $person, Event $event, CarbonImmutable $at, bool $isByTeam): void
    {
        self::write($person, $event, null, $isByTeam, $at, null);
    }

    private static function now(User $person, Event $event, ?User $by, bool $isByTeam, ?ReplayRequest $asked = null): Event
    {
        $session = RoomSessions::openOf($event);
        $lastYes = $session === null ? null : Recordings::drop($session, $person->cuid, $isByTeam);
        $list = RecorderList::nextNumber();

        // The yes can have the clock of another server
        return self::write($person, $event, $by, $isByTeam, max(CarbonImmutable::now(), $lastYes), $list, $lastYes !== null, $asked);
    }

    /**
     * @param  ?int  $list  No yes of this list or of an older one counts any more. Null: no yes of `$at` or before
     */
    private static function write(User $person, Event $event, ?User $by, bool $isByTeam, CarbonImmutable $at, ?int $list, bool $endedYes = false, ?ReplayRequest $asked = null): Event
    {
        $change = null;
        $isOnlyNames = false;

        DB::transaction(static function () use ($person, $event, $by, $isByTeam, $endedYes, $list, $at, $asked, &$change, &$isOnlyNames): void {
            // An account that is deleted at this moment comes after this, or was here before: then nobody can say who it was
            User::query()->whereKey($person->id)->lock('for key share')->firstOrFail(['id']);
            StorageUse::record($event->community, static function () use ($person, $event, $by, $isByTeam, $endedYes, $list, $at, $asked, &$change, &$isOnlyNames): ?Replay {
                $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                $asked === null ? null : AskAboutReplay::assertOpen($asked, $locked);
                // Before the marks: after them the files are checked again, and until then their rows say nothing (RecordingParts::isWhole)
                [$canBeMadeAgain, $canNextBeMadeAgain] = self::canBeMadeAgain($locked);
                $isNew = self::mark($person, $event, $isByTeam, $endedYes, $list, $at);
                if ($isNew || $endedYes) {
                    WriteRemoval::soon(RemovalLine::person($person->cuid, $event->cuid, $at, $isByTeam));
                }

                // Whoever asked has the answer itself
                $change = self::changeOf($locked, $person, $by, $isByTeam && ! in_array($person->id, [$by?->id, $asked?->user_id], true), static function (?Replay $replay) use ($person, $locked, $at, $isNew, $asked, $canBeMadeAgain, $canNextBeMadeAgain, &$isOnlyNames): bool {
                    $asked === null ? null : ReplayRequests::close($asked, $locked, KnowiiReplayAnswer::TakenOut);
                    // A request goes from the list of the team, whatever happens with the film
                    $isOnlyNames = self::takeOutOf($replay, $person, $at, $isNew, $canBeMadeAgain, isForGood: ! $at->addDays(FilmsThatGo::DAYS)->isFuture()) || $asked !== null;
                    self::takeOutOf($locked->nextReplay, $person, $at, $isNew, $canNextBeMadeAgain, isForGood: true);

                    return $isNew;
                });

                return $locked->replay;
            });
        }, self::ATTEMPTS);
        $change?->tell();
        if ($isOnlyNames) {
            event(ReplayChanged::for($event));
        }
        Log::info('A person was taken out of the recordings of an event', ['event' => $event->cuid]);

        return $event->refresh();
    }

    final public function takeOutWithAccount(User $user): void
    {
        $list = RecorderList::nextNumber();
        // In one order for everybody: two people of the same films can go at the same moment
        foreach (OwnRecordings::filmsWith($user)->unique('event_id')->sortBy(['community_id', 'event_id']) as $film) {
            try {
                self::takeOutOfFilm($user, $film, $list);
            } catch (ModelNotFoundException $e) {
                // Its event was deleted meanwhile, and the film with it: nobody is in it any more
                throw_if(Event::query()->whereKey($film->event_id)->exists(), $e);
            }
        }
    }

    private static function takeOutOfFilm(User $user, Replay $film, int $list): void
    {
        StorageUse::record($film->event->community, static function () use ($user, $film, $list): ?Replay {
            $event = Event::query()->whereKey($film->event_id)->lockForUpdate()->firstOrFail();
            // Before the mark, as in `now`
            [$canBeMadeAgain, $canNextBeMadeAgain] = self::canBeMadeAgain($event);
            // The mark is a part of the change: nobody tells an account that goes that its film is gone
            $change = self::changeOf($event, $user, $user, false, static function (?Replay $replay) use ($user, $event, $list, $canBeMadeAgain, $canNextBeMadeAgain): bool {
                $isNew = self::mark($user, $event, isByTeam: false, endedYes: false, list: $list, at: CarbonImmutable::now());
                self::takeOutOf($replay, $user, CarbonImmutable::now(), $isNew, $canBeMadeAgain, isForGood: true);
                self::takeOutOf($event->nextReplay, $user, CarbonImmutable::now(), $isNew, $canNextBeMadeAgain, isForGood: true);

                return $isNew;
            });
            // The account is gone then: an open page that hears nothing is no error of the deletion
            DB::afterCommit(static fn () => rescue(static fn () => $change->tell()));

            return $event->replay;
        });
    }

    /**
     * @return array{bool, bool} The replay of now, and the newer one
     */
    private static function canBeMadeAgain(Event $locked): array
    {
        return [$locked->replay !== null && FilmMaking::canMakeAgain($locked->replay), $locked->nextReplay !== null && FilmMaking::canMakeAgain($locked->nextReplay)];
    }

    /**
     * @param  ?User  $by  Who does it. Everybody else who can publish the replay hears that somebody went out of it (FilmMessages::tellOut)
     * @param  bool  $isPersonTold  The person hears that they were taken out
     * @param  Closure(?Replay): bool  $write  Gives whether a yes counted until now
     */
    private static function changeOf(Event $locked, User $person, ?User $by, bool $isPersonTold, Closure $write): ReplayChange
    {
        $before = array_map(static fn (?Replay $film): ?Replay => $film === null ? null : clone $film, [$locked->replay, $locked->nextReplay]);
        // The films that the team could download. Until the next one is stored, the names are the ones of the film before
        $isIn = array_map(static fn (?Replay $film): bool => $film?->people()->where('user_id', $person->id)->exists() === true, $before);
        $isNew = false;
        $change = ReplayChange::in($locked, static function (Event $event, ?Replay $replay) use ($write, &$isNew): void {
            $isNew = $write($replay);
        });
        $isHeard = true;
        foreach ([$locked->replay, $locked->nextReplay] as $which => $film) {
            $isGoing = $film !== null && $before[$which]?->path !== null && ($film->state === KnowiiReplayState::Failed || ($before[$which]->goes_at === null && $film->goes_at !== null));
            if ($isGoing) {
                // After the change, which takes the older messages away, and in the transaction of the state: there is no state without its message
                TellAboutFilms::dispatch($film->id);
            }
            $isHeard = $isHeard && ($isGoing || ! $isIn[$which]);
        }
        if ($isNew && in_array(true, $isIn, true)) {
            TellThatSomebodyIsOut::dispatch($locked->id, $person->id, $by?->id, $isPersonTold, $isHeard);
        }

        return $change;
    }

    /**
     * No yes of an older list counts any more
     *
     * @param  bool  $endedYes  A yes ended a moment ago, and the list with it can be written after this transaction. Then the moment of now
     *                          is in the older rows too: the proofs ask for it (RecorderList::proofsOf)
     * @return bool Whether a yes counted until now
     */
    private static function mark(User $person, Event $event, bool $isByTeam, bool $endedYes, ?int $list, CarbonImmutable $at): bool
    {
        $moment = $at->format('Y-m-d H:i:s.v');
        [$column, $last] = $list === null ? ['agreed_at', $moment] : ['first_list', $list];
        $new = RecordingPerson::query()->where('user_id', $person->id)->whereIn('recording_id', Recording::query()->where('event_id', $event->id)->select('id'))->where($column, '<=', $last)->whereNull('taken_out_at');
        // Before the marks: a second time checks nothing again
        RecordingParts::checkAgain($new->clone());
        $isNew = $new->exists();
        if ($endedYes || $isNew) {
            DB::update(
                'UPDATE recording_people SET taken_out_at = GREATEST(?::timestamp(3), agreed_at), taken_out_by_team = ?, updated_at = ? WHERE user_id = ? AND '.$column.' <= ? AND recording_id IN (SELECT id FROM recordings WHERE event_id = ?)',
                [$moment, $isByTeam, now(), $person->id, $last, $event->id],
            );
        }

        return $isNew;
    }

    /**
     * @param  bool  $isForGood  A film that cannot be made again goes now: the account goes, and nobody could say later whom to cut out of it, or
     *                           the 7 days are over since (`takeOutAgain`)
     * @return bool A film that the team keeps shows one more person who went out. The version of the replay does not say it
     */
    private static function takeOutOf(?Replay $replay, User $person, CarbonImmutable $at, bool $isNew, bool $canBeMadeAgain, bool $isForGood = false): bool
    {
        if ($replay?->source !== KnowiiReplaySource::Recording || $replay->path === null || $replay->people()->where('user_id', $person->id)->doesntExist()) {
            return false;
        }
        if (! $isNew && $replay->taken_out_at !== null) {
            // A second press. The team keeps this film, also when it could be made again by now
            return false;
        }
        // After the last person there is no replay, and nobody waits for one
        $isLast = $replay->people()->where('user_id', '!=', $person->id)->doesntExist();
        if (! $canBeMadeAgain || ($isLast && $replay->is_next)) {
            if ($isForGood) {
                FilmsThatGo::end($replay);

                return false;
            }
            if ($replay->goes_at !== null) {
                return true;
            }
            FilmsThatGo::begin($replay, $at);

            return false;
        }
        LooseFiles::goingOne($replay->disk, $replay->path);
        $replay->update([...array_diff_key(FilmsThatGo::NO_FILM, ['published_at' => 0, 'published_by_id' => 0]), ...FilmMaking::fromTheStart(), ...$isLast ? ['state' => KnowiiReplayState::Failed, 'failed_reason' => KnowiiFilmProblem::Empty] : []]);

        return false;
    }
}
