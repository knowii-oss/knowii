<?php

namespace App\Actions\Events;

use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiReplayState;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use App\Support\Films\FilmResponse;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One change of the replay of an event (#1936), for SaveReplay and RemoveReplay. The change is decided from the locked row of
 * the event, as in UpdateEvent, AnswerEvent and the lines of the members (EventAnswerFanOut).
 *
 * A change can name the version that the person saw (`expected_version`, Event::replayVersion()). When the replay is another one
 * under the lock, nothing is saved, and the refusal (409) says what is there now.
 *
 * The live update goes only when what the members read changes. The members who answered Yes or Replay only are told when the
 * event has a published replay for the first time, once (`replay_notified_at`, #1482).
 */
final class ReplayChange
{
    public const string FIELD_EXPECTED_VERSION = 'expected_version';

    /** @var list<string> */
    public const array EXPECTED_VERSION_RULES = ['sometimes', 'string', 'max:64'];

    public const string CHANGED_MEANWHILE = 'The replay was changed in another place, and nothing was saved.';

    /**
     * @param  ?string  $expectedVersion  The version that the person saw; null: none was sent
     * @param  Closure(Event, ?Replay): void  $write  Gets the locked event and its replay of now
     *
     * @throws ConflictException
     */
    public static function of(User $user, Event $event, ?string $expectedVersion, Closure $write): Event
    {
        [$isRead, $isFirst] = DB::transaction(static function () use ($event, $expectedVersion, $write): array {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && ! hash_equals($locked->replayVersion(), $expectedVersion)) {
                throw new ConflictException(self::CHANGED_MEANWHILE.' '.self::whatIsThere($locked->replay));
            }
            $before = self::whatMembersRead($locked);
            $write($locked, $locked->replay);
            $locked->unsetRelation('replay');
            $isFirst = $locked->replay_notified_at === null && $locked->hasPublishedReplay();
            if ($isFirst) {
                // The date of the event stays: nothing of the event itself changed, and its calendar file holds that date
                $locked->timestamps = false;
                $locked->update(['replay_notified_at' => now()]);
            }
            $event->setRawAttributes($locked->getAttributes(), true);
            $event->setRelation('replay', $locked->replay);

            return [self::whatMembersRead($locked) !== $before, $isFirst];
        });

        if ($isRead) {
            EventPublication::broadcast(SpaceContentChanged::EVENT_UPDATED, $event, $user);
        }
        if ($isFirst) {
            app(Notifies::class)->notifyAnswers($event, KnowiiEventNotice::Replay, $user->id);
        }

        return $event;
    }

    /**
     * The state of now in one sentence, for the person who saw another one
     */
    private static function whatIsThere(?Replay $replay): string
    {
        return match (true) {
            $replay === null => 'There is no replay yet.',
            $replay->state === KnowiiReplayState::None => 'It says now that there will be no replay.',
            $replay->published_at !== null => 'It is published now.',
            default => 'It is not published now.',
        };
    }

    /**
     * @return array{string, ?string, ?string, ?string}
     */
    private static function whatMembersRead(Event $event): array
    {
        $replay = $event->publishedReplay();

        return [$event->replayState()->value, $replay?->url, FilmResponse::version($replay), $replay?->published_at?->toJSON()];
    }
}
