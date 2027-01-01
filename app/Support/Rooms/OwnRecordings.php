<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiReplaySource;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\Replay;
use App\Models\ReplayPerson;
use App\Models\User;
use App\Support\Films\FilmMaking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The events where a person said yes to a recording (#1941), as they read them about themselves. The own yes is the right: a person without
 * access to the event any more finds it here too. Nothing in it says how far a film is, or who else is in it.
 */
final class OwnRecordings
{
    public const int PER_PAGE = 20;

    /**
     * @return Builder<Event>
     */
    public static function query(User $user): Builder
    {
        return Event::query()->whereIn('id', self::recordingsOf($user)->select('event_id'))->orderByDesc('starts_at')->orderByDesc('id');
    }

    /**
     * The one of this event. Null: they said yes to no recording of it
     */
    public static function of(User $user, Event $event): ?OwnRecording
    {
        return self::recordingsOf($user)->where('event_id', $event->id)->exists() ? self::load($user, new Collection([$event]))[0] : null;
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
    public static function load(User $user, Collection $events): array
    {
        $events->loadMissing(['community', 'space.community', 'replay']);
        $yeses = RecordingPerson::query()->where('user_id', $user->id)->with('recording')->whereRelation('recording', static fn (Builder $its): Builder => $its->whereIn('event_id', $events->modelKeys()))->orderBy('agreed_at')->get();
        $films = ReplayPerson::query()->where('user_id', $user->id)->get(['replay_id'])->keyBy('replay_id');
        $withFiles = RecordingTrack::query()->where('user_id', $user->id)->distinct()->get(['recording_id'])->keyBy('recording_id');

        return array_values($events->map(static function (Event $event) use ($user, $yeses, $films, $withFiles): OwnRecording {
            $mine = $yeses->filter(static fn (RecordingPerson $yes): bool => $yes->recording->event_id === $event->id);
            $counts = $mine->whereNull('taken_out_at')->isNotEmpty();
            $last = $mine->sortBy('taken_out_at')->last();
            $film = $event->replay?->path !== null && isset($films[$event->replay->id]) ? $event->replay : null;
            // Whoever else is in it is still in it
            $isKeptByTeam = $film !== null && in_array($user->id, self::goneFrom($film), true);
            $film = $isKeptByTeam ? null : $film;

            return new OwnRecording(
                event: $event,
                agreedAt: $mine->last()?->agreed_at,
                // A yes after it counts again
                takenOutAt: $counts ? null : $last?->taken_out_at,
                isTakenOutByTeam: ! $counts && $last?->taken_out_by_team === true,
                isInReplay: $film !== null,
                replay: match (true) {
                    // The people who run the event added a link or a film of their own: nobody knows who is in it
                    $event->hasPublishedReplay() => $event->replay?->source === KnowiiReplaySource::Recording ? 'published' : 'other',
                    $event->replay?->source === KnowiiReplaySource::Recording && ! in_array($event->replay->failed_reason, [KnowiiFilmProblem::Empty, KnowiiFilmProblem::TakenOut], true) => 'not_published',
                    default => 'none',
                },
                canBeMadeAgain: $film === null ? null : FilmMaking::canMakeAgain($film),
                // A deleted account that stays in it is somebody too
                isAlone: $film?->people()->count() === 1,
                isKeptByTeam: $isKeptByTeam,
                canManageReplay: Gate::forUser($user)->check('manageReplay', $event),
                goesAt: $isKeptByTeam ? $event->replay->goes_at : null,
                areFilesDeleted: $mine->every(static fn (RecordingPerson $yes): bool => ! isset($withFiles[$yes->recording_id])
                    && ($yes->recording->parts_deleted_at !== null || ($yes->recording->ended_at !== null && $yes->recording->parts_checked_at !== null))),
            );
        })->all());
    }

    /**
     * @return Builder<Recording>
     */
    private static function recordingsOf(User $user): Builder
    {
        return Recording::query()->whereIn('id', RecordingPerson::query()->where('user_id', $user->id)->select('recording_id'));
    }
}
