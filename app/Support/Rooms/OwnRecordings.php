<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\ReplayRequest;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\ReplayRequests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The events where a person said yes to a recording, or told the host that they did not agree to be in the replay (#1941), as they read them
 * about themselves. The own yes and the own request are the right: a person without access to the event any more finds it here too. Nothing in it
 * says how far a film is, or who else is in it.
 */
final class OwnRecordings
{
    public const int PER_PAGE = 20;

    /**
     * @return Builder<Event>
     */
    public static function query(User $user): Builder
    {
        return Event::query()->where(static fn (Builder $own): Builder => $own->whereIn('id', self::recordingsOf($user)->select('event_id'))->orWhereIn('id', ReplayRequest::query()->where('user_id', $user->id)->select('event_id')))
            ->orderByDesc('starts_at')->orderByDesc('id');
    }

    /**
     * What is true for this person and this event, also for one who said yes to nothing
     *
     * @param  bool  $isOfNow  Only about the replay that the event has now: on its page, a member reads nothing about a newer one
     */
    public static function of(User $user, Event $event, bool $isOfNow = false): OwnRecording
    {
        return self::load($user, new Collection([$event]), $isOfNow)[0];
    }

    /**
     * Who went out of this stored film, and is still in it: it cannot be made again. No yes of theirs to its recordings counts
     *
     * @return list<int>
     */
    public static function goneFrom(Replay $film): array
    {
        return $film->taken_out_at === null ? [] : self::outOf($film);
    }

    /**
     * Whose yes to the recordings of this film does not count any more. Of a film that is made again, the names are the ones of the film before
     *
     * @return list<int>
     */
    private static function outOf(Replay $film): array
    {
        $itsRecordings = Recording::query()->where('event_id', $film->event_id)->whereIn('cuid', array_keys($film->recordings ?? []))->select('id');
        $stay = RecordingPerson::query()->whereNotNull('user_id')->whereNull('taken_out_at')->whereIn('recording_id', $itsRecordings)->select('user_id');

        /** @var list<int> */
        return $film->people()->whereNotNull('user_id')->whereNotIn('user_id', $stay)->pluck('user_id')->all();
    }

    /**
     * Who went out of the recordings of this event
     *
     * @return list<int>
     */
    public static function outOfEvent(Event $event): array
    {
        /** @var list<int> */
        return RecordingPerson::query()->whereNotNull('user_id')->whereNotNull('taken_out_at')->whereRelation('recording', 'event_id', $event->id)->distinct()->pluck('user_id')->all();
    }

    /**
     * The stored films that show this person, and that they did not go out of. Without the ones of a community that they own: these go with
     * the account in any case
     *
     * @return Collection<int, Replay>
     */
    public static function filmsWith(User $user): Collection
    {
        return Replay::query()->whereNotNull('path')->whereHas('people', static fn (Builder $people): Builder => $people->where('user_id', $user->id))
            ->whereHas('event.community', static fn (Builder $community): Builder => $community->where('owner_id', '!=', $user->id))
            ->with('event.community')->get()->reject(static fn (Replay $film): bool => in_array($user->id, self::goneFrom($film), true))->values();
    }

    /**
     * Whether this person is in the replay that the members have, by the id of the event. No entry: our server does not know it, or does not know that they
     * were there
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, bool>
     */
    public static function partsIn(User $user, Collection $events): array
    {
        $films = $events->loadMissing('replay')->filter(static fn (Event $event): bool => $event->hasPublishedReplay() && $event->replay?->source === KnowiiReplaySource::Recording);
        if ($films->isEmpty()) {
            return [];
        }
        $parts = array_fill_keys(array_keys(self::whereTheyCame($user, $films)), false);
        foreach (Replay::query()->whereIn('event_id', $films->modelKeys())->where('is_next', false)->whereHas('people', static fn (Builder $people): Builder => $people->where('user_id', $user->id))->get(['event_id']) as $film) {
            $parts[$film->event_id] = true;
        }

        return $parts;
    }

    /**
     * The events where this person was, as far as our server knows: they said Yes to the event or to its recording, or wrote in its chat. It keeps no list
     * of who came, and no no to a recording
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, true>
     */
    private static function whereTheyCame(User $user, Collection $events): array
    {
        $came = [];
        foreach ([
            EventAnswer::query()->where('user_id', $user->id)->where('answer', KnowiiEventAnswer::Yes),
            ChatMessage::query()->where('author_id', $user->id)->distinct(),
            self::recordingsOf($user),
        ] as $signs) {
            foreach ($signs->whereIn('event_id', $events->modelKeys())->get(['event_id']) as $sign) {
                $came[(int) $sign->event_id] = true;
            }
        }

        return $came;
    }

    /**
     * @param  Collection<int, Event>  $events
     * @return list<OwnRecording>
     */
    public static function load(User $user, Collection $events, bool $isOfNow = false): array
    {
        // The policy of an event reads the groups of its space, for the events of several spaces at once
        $events->loadMissing(['community', 'space.community', 'space.accessGroups', 'space.spaceGroup.accessGroups', 'replay', 'nextReplay']);
        RoomSessions::preload($events);
        $requests = ReplayRequest::query()->where('user_id', $user->id)->whereIn('event_id', $events->modelKeys())->orderBy('id')->get()->groupBy('event_id');
        $yeses = RecordingPerson::query()->where('user_id', $user->id)->with('recording')->whereRelation('recording', static fn (Builder $its): Builder => $its->whereIn('event_id', $events->modelKeys()))->orderBy('agreed_at')->get();
        $films = ReplayPerson::query()->where('user_id', $user->id)->get(['replay_id'])->keyBy('replay_id');
        $came = self::whereTheyCame($user, $events);
        $withFiles = RecordingTrack::query()->where('user_id', $user->id)->distinct()->get(['recording_id'])->keyBy('recording_id');

        return array_values($events->map(static function (Event $event) use ($user, $yeses, $films, $withFiles, $requests, $came, $isOfNow): OwnRecording {
            $mine = $yeses->filter(static fn (RecordingPerson $yes): bool => $yes->recording->event_id === $event->id);
            $counts = $mine->whereNull('taken_out_at')->isNotEmpty();
            $last = $mine->sortBy('taken_out_at')->last();
            [$film, $newer] = array_map(static fn (?Replay $film): ?Replay => $film?->path !== null && isset($films[$film->id]) ? $film : null, [$event->replay, $event->nextReplay]);
            // Whoever else is in it is still in it
            $isKeptByTeam = $film !== null && in_array($user->id, self::goneFrom($film), true);
            $asked = $requests->get($event->id, new Collection);
            $isIn = $film !== null;
            [$film, $newer] = [$isKeptByTeam ? null : $film, $isOfNow ? null : $newer];
            $canManage = Gate::forUser($user)->check('manageReplay', $event);
            $replay = $event->replay?->source === KnowiiReplaySource::Recording ? $event->replay : null;
            $again = $replay?->isMadeAgain() === true && $replay->state !== KnowiiReplayState::Failed ? $replay : null;
            $isStaying = $again !== null && isset($films[$again->id])
                && $mine->contains(static fn (RecordingPerson $yes): bool => $yes->taken_out_at === null && array_key_exists($yes->recording->cuid, $again->recordings ?? []));
            // Nobody but the team learns that a film is there before it is published
            $isKnown = $canManage || $event->hasPublishedReplay() || $event->replayState() === KnowiiEventReplayState::Again;
            // Something of a yes that counts can come into the next film
            $hasNothing = $mine->isEmpty() || ($counts && $replay?->path !== null);
            $shown = $film ?? $newer ?? ($isStaying ? $again : null);

            return new OwnRecording(
                event: $event,
                agreedAt: $mine->last()?->agreed_at,
                // A yes after it counts again
                takenOutAt: $counts ? null : $last?->taken_out_at,
                isTakenOutByTeam: ! $counts && $last?->taken_out_by_team === true,
                isInReplay: $film !== null,
                isInNewer: $film === null && $newer !== null,
                isStaying: $isStaying,
                isLeftOut: $isKnown && $hasNothing && isset($came[$event->id]) && ($again ?? $replay?->path) !== null && ! isset($films[$replay?->id]),
                replay: match (true) {
                    // The people who run the event added a link or a film of their own: nobody knows who is in it
                    $event->hasPublishedReplay() => $event->replay?->source === KnowiiReplaySource::Recording ? 'published' : 'other',
                    self::isDeleted($event, $mine) => 'deleted',
                    // Whoever is in no recording and waits for no answer reads what every member reads
                    $mine->isEmpty() && $event->replayState() !== KnowiiEventReplayState::Again && $asked->whereNull('answered_at')->isEmpty() => 'none',
                    $event->replay?->source === KnowiiReplaySource::Recording && ! in_array($event->replay->failed_reason, [KnowiiFilmProblem::Empty, KnowiiFilmProblem::TakenOut], true) => 'not_published',
                    default => 'none',
                },
                // Somebody who is only in the newer film can go out of it as of each other one
                canBeMadeAgain: $shown === null || $shown === $again ? null : FilmMaking::canMakeAgain($shown),
                // A deleted account that stays in it is somebody too, and whoever went out of it is not
                isAlone: $shown?->people()->count() === 1 + count($shown === null ? [] : ($shown === $again ? self::outOf($shown) : self::goneFrom($shown))),
                isKeptByTeam: $isKeptByTeam,
                canManageReplay: $canManage,
                goesAt: $isKeptByTeam ? $event->replay?->goes_at : null,
                areRecordingsGone: $mine->isNotEmpty() && $mine->every(static fn (RecordingPerson $yes): bool => $yes->recording->parts_deleted_at !== null),
                areFilesDeleted: $mine->every(static fn (RecordingPerson $yes): bool => ! isset($withFiles[$yes->recording_id])
                    && ($yes->recording->parts_deleted_at !== null || ($yes->recording->ended_at !== null && $yes->recording->parts_checked_at !== null))),
                canAsk: ReplayRequests::mayAsk($user, $event, $isIn, $mine->isEmpty() ? null : ! $counts, $asked),
                request: $asked->last(),
            );
        })->all());
    }

    /**
     * Whether the members had a replay of the recordings of this person, and it is deleted. Of a film that nobody published, a yes does not say whether the
     * person was in it: so nobody reads that there was one, and whoever went out of it has a message (FilmMessages::tellGone)
     *
     * @param  Collection<int, RecordingPerson>  $mine
     */
    private static function isDeleted(Event $event, Collection $mine): bool
    {
        $replay = $event->replay;

        return $event->replay_notified_at !== null && $mine->isNotEmpty() && ($replay === null
            ? $mine->every(static fn (RecordingPerson $yes): bool => $yes->recording->parts_deleted_at !== null)
            : $replay->isMadeAgain() && in_array($replay->failed_reason, [KnowiiFilmProblem::Empty, KnowiiFilmProblem::TakenOut], true));
    }

    /**
     * @return Builder<Recording>
     */
    public static function recordingsOf(User $user): Builder
    {
        return Recording::query()->whereIn('id', RecordingPerson::query()->where('user_id', $user->id)->select('recording_id'));
    }
}
