<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiReplaySource;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\RecordingTrack;
use App\Models\ReplayPerson;
use App\Models\User;
use App\Support\Films\FilmMaking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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
     * @param  Collection<int, Event>  $events
     * @return list<OwnRecording>
     */
    public static function load(User $user, Collection $events): array
    {
        $events->loadMissing(['community', 'replay']);
        $yeses = RecordingPerson::query()->where('user_id', $user->id)->with('recording')->whereRelation('recording', static fn (Builder $its): Builder => $its->whereIn('event_id', $events->modelKeys()))->orderBy('agreed_at')->get();
        $films = ReplayPerson::query()->where('user_id', $user->id)->get(['replay_id'])->keyBy('replay_id');
        $withFiles = RecordingTrack::query()->where('user_id', $user->id)->distinct()->get(['recording_id'])->keyBy('recording_id');

        return array_values($events->map(static function (Event $event) use ($yeses, $films, $withFiles): OwnRecording {
            $mine = $yeses->filter(static fn (RecordingPerson $yes): bool => $yes->recording->event_id === $event->id);
            $counts = $mine->whereNull('taken_out_at')->isNotEmpty();
            $last = $mine->sortBy('taken_out_at')->last();
            $film = $event->replay?->path !== null && isset($films[$event->replay->id]) ? $event->replay : null;
            if ($film?->taken_out_at !== null && ! $mine->contains(static fn (RecordingPerson $yes): bool => $yes->taken_out_at === null && array_key_exists($yes->recording->cuid, $film->recordings ?? []))) {
                // The team has the film that they went out of. Whoever else is in it is still in it
                $film = null;
            }

            return new OwnRecording(
                event: $event,
                agreedAt: $mine->last()?->agreed_at,
                // A yes after it counts again
                takenOutAt: $counts ? null : $last?->taken_out_at,
                isTakenOutByTeam: ! $counts && $last?->taken_out_by_team === true,
                isInReplay: $film !== null,
                replay: match (true) {
                    $event->hasPublishedReplay() => 'published',
                    $event->replay?->source === KnowiiReplaySource::Recording => 'not_published',
                    default => 'none',
                },
                canBeMadeAgain: $film === null ? null : FilmMaking::canMakeAgain($film),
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
