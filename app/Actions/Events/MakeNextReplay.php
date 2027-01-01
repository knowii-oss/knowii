<?php

namespace App\Actions\Events;

use App\Contracts\Events\MakesNextReplays;
use App\Enums\KnowiiReplaySource;
use App\Enums\KnowiiReplayState;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\Recording;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmMaking;
use App\Support\Films\FilmsThatGo;
use App\Support\Films\ReplayRequests;
use App\Support\Removals\ApplyRemovals;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A newer replay of an event that has one (#1941, ADR 0104, point 19): a session was recorded after the film. The team asks for it, looks at it,
 * and then publishes it or keeps the replay of now. Until then the members keep the replay of now. The recordings stay as long as they always do.
 */
class MakeNextReplay implements MakesNextReplays
{
    public const string NOTHING_NEW_MESSAGE = 'There is no recording that is not in the replay yet, or it is not ready. Try again once the live session is over.';

    public const string FULL_MESSAGE = 'This replay has as many parts as a replay can have, so a later session cannot get in.';

    public const string ONE_IS_THERE_MESSAGE = 'There is a new replay already. Publish it or delete it first.';

    public const string NONE_MESSAGE = 'There is no new replay of this event.';

    final public function make(User $user, Event $event, array $input = []): Event
    {
        return self::change($user, $event, $input, [], static function (Event $locked): void {
            throw_if($locked->nextReplay !== null && $locked->nextReplay->state !== KnowiiReplayState::Failed, new BusinessException(self::ONE_IS_THERE_MESSAGE));
            throw_if(! FilmMaking::isOn(), new BusinessException(SaveReplay::NO_FILMS_HERE_MESSAGE));
            throw_if(FilmMaking::isFull($locked), new BusinessException(self::FULL_MESSAGE));
            $recordings = FilmMaking::nextOf($locked);
            throw_if($recordings->isEmpty(), new BusinessException(self::NOTHING_NEW_MESSAGE));
            $locked->nextReplay?->delete();
            $locked->nextReplay()->create([
                'community_id' => $locked->community_id, 'is_next' => true, 'source' => KnowiiReplaySource::Recording, ...FilmMaking::fromTheStart(),
                'recordings' => array_fill_keys($recordings->map(static fn (Recording $recording): string => $recording->cuid)->all(), null),
            ]);
        });
    }

    final public function publish(User $user, Event $event, array $input): Event
    {
        return self::change($user, $event, $input, ['published' => ['required', 'accepted']], static function (Event $locked, ?Replay $replay) use ($user): void {
            SaveReplay::assertOver($locked, 'published');
            $next = $locked->nextReplay;
            throw_if($next === null || $replay === null, new BusinessException(self::NONE_MESSAGE));
            throw_if($next->state !== KnowiiReplayState::Ready, ValidationException::withMessages(['published' => SaveReplay::NOT_READY_MESSAGE]));
            throw_if(ReplayRequests::isHeld($locked), new ConflictException(SaveReplay::ANSWER_FIRST_MESSAGE));
            throw_if(ApplyRemovals::holds($next) || ApplyRemovals::holds($replay), new ConflictException(SaveReplay::NOT_RESTORED_MESSAGE));
            // For good. The list of removals (RemovalList) speaks of its name, so the newer one takes the name too
            FilmsThatGo::letGo($replay);
            $replay->delete();
            $next->update(['is_next' => false, 'cuid' => $replay->cuid, 'published_at' => now(), 'published_by_id' => $user->id]);
            // The film of before can be in the making again
            FilmMaking::holdBackNow();
        });
    }

    final public function drop(User $user, Event $event, array $input = []): Event
    {
        return self::change($user, $event, $input, [], static function (Event $locked): void {
            if ($locked->nextReplay !== null) {
                FilmsThatGo::letGo($locked->nextReplay);
                $locked->nextReplay->delete();
                FilmMaking::holdBackNow();
            }
        });
    }

    /**
     * @param  array<mixed>  $input
     * @param  array<string, list<string>>  $rules
     * @param  Closure(Event, ?Replay): void  $write
     */
    private static function change(User $user, Event $event, array $input, array $rules, Closure $write): Event
    {
        EventPublication::assertVisible($user, $event);
        Gate::forUser($user)->authorize('manageReplay', $event);
        Log::info('Processing request to change the newer replay of an event', ['event' => $event->cuid]);

        /** @var array{expected_version?: string} $validated */
        $validated = Validator::make($input, [...$rules, ReplayChange::FIELD_EXPECTED_VERSION => ReplayChange::EXPECTED_VERSION_RULES])->validate();

        return ReplayChange::of($user, $event, $validated['expected_version'] ?? null, $write, isNext: true);
    }
}
