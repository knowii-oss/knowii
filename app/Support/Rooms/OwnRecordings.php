<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiEventReplayState;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Models\Event;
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
        $itsRecordings = Recording::query()->where('event_id', $film->event_id)->whereIn('cuid', array_keys($film->recordings ?? []))->select('id');
        $stay = RecordingPerson::query()->whereNotNull('user_id')->whereNull('taken_out_at')->whereIn('recording_id', $itsRecordings)->select('user_id');

        /** @var list<int> */
        return $film->taken_out_at === null ? [] : $film->people()->whereNotNull('user_id')->whereNotIn('user_id', $stay)->pluck('user_id')->all();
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
     * @param  Collection<int, Event>  $events
     * @return list<OwnRecording>
     */
    public static function load(User $user, Collection $events, bool $isOfNow = false): array
    {
        // The policy of an event reads the groups of its space, for the events of several spaces at once
        $events->loadMissing(['community', 'space.community', 'space.accessGroups', 'space.spaceGroup.accessGroups', 'replay', 'nextReplay']);
        $requests = ReplayRequest::query()->where('user_id', $user->id)->whereIn('event_id', $events->modelKeys())->orderBy('id')->get()->groupBy('event_id');
        $yeses = RecordingPerson::query()->where('user_id', $user->id)->with('recording')->whereRelation('recording', static fn (Builder $its): Builder => $its->whereIn('event_id', $events->modelKeys()))->orderBy('agreed_at')->get();
        $films = ReplayPerson::query()->where('user_id', $user->id)->get(['replay_id'])->keyBy('replay_id');
        $withFiles = RecordingTrack::query()->where('user_id', $user->id)->distinct()->get(['recording_id'])->keyBy('recording_id');

        return array_values($events->map(static function (Event $event) use ($user, $yeses, $films, $withFiles, $requests, $isOfNow): OwnRecording {
            $mine = $yeses->filter(static fn (RecordingPerson $yes): bool => $yes->recording->event_id === $event->id);
            $counts = $mine->whereNull('taken_out_at')->isNotEmpty();
            $last = $mine->sortBy('taken_out_at')->last();
            [$film, $newer] = array_map(static fn (?Replay $film): ?Replay => $film?->path !== null && isset($films[$film->id]) ? $film : null, [$event->replay, $event->nextReplay]);
            // Whoever else is in it is still in it
            $isKeptByTeam = $film !== null && in_array($user->id, self::goneFrom($film), true);
            $asked = $requests->get($event->id, new Collection);
            $isIn = $film !== null;
            [$film, $newer] = [$isKeptByTeam ? null : $film, $isOfNow ? null : $newer];

            return new OwnRecording(
                event: $event,
                agreedAt: $mine->last()?->agreed_at,
                // A yes after it counts again
                takenOutAt: $counts ? null : $last?->taken_out_at,
                isTakenOutByTeam: ! $counts && $last?->taken_out_by_team === true,
                isInReplay: $film !== null,
                isInNewer: $film === null && $newer !== null,
                replay: match (true) {
                    // The people who run the event added a link or a film of their own: nobody knows who is in it
                    $event->hasPublishedReplay() => $event->replay?->source === KnowiiReplaySource::Recording ? 'published' : 'other',
                    // Whoever is in no recording and waits for no answer reads what every member reads
                    $mine->isEmpty() && $event->replayState() !== KnowiiEventReplayState::Again && $asked->whereNull('answered_at')->isEmpty() => 'none',
                    $event->replay?->source === KnowiiReplaySource::Recording && ! in_array($event->replay->failed_reason, [KnowiiFilmProblem::Empty, KnowiiFilmProblem::TakenOut], true) => 'not_published',
                    default => 'none',
                },
                // Somebody who is only in the newer film can go out of it as of each other one
                canBeMadeAgain: ($film ?? $newer) === null ? null : FilmMaking::canMakeAgain($film ?? $newer),
                // A deleted account that stays in it is somebody too
                isAlone: ($film ?? $newer)?->people()->count() === 1,
                isKeptByTeam: $isKeptByTeam,
                canManageReplay: Gate::forUser($user)->check('manageReplay', $event),
                goesAt: $isKeptByTeam ? $event->replay?->goes_at : null,
                areFilesDeleted: $mine->every(static fn (RecordingPerson $yes): bool => ! isset($withFiles[$yes->recording_id])
                    && ($yes->recording->parts_deleted_at !== null || ($yes->recording->ended_at !== null && $yes->recording->parts_checked_at !== null))),
                canAsk: ReplayRequests::mayAsk($user, $event, $isIn, $mine->isEmpty() ? null : ! $counts, $asked),
                request: $asked->last(),
            );
        })->all());
    }

    /**
     * @return Builder<Recording>
     */
    public static function recordingsOf(User $user): Builder
    {
        return Recording::query()->whereIn('id', RecordingPerson::query()->where('user_id', $user->id)->select('recording_id'));
    }
}
