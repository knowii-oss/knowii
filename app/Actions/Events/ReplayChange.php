<?php

namespace App\Actions\Events;

use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiEventNotice;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Event;
use App\Models\Replay;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * One change of the replay of an event (#1936), for SaveReplay and RemoveReplay. The change is decided from the locked row of
 * the event, as in UpdateEvent, AnswerEvent and the lines of the members (EventAnswerFanOut).
 *
 * The live update goes only when what the members read changes. The members who answered Yes or Replay only are told when the
 * event has a published replay for the first time, once (`replay_notified_at`, #1482).
 */
final class ReplayChange
{
    /**
     * @param  Closure(Event, ?Replay): void  $write  Gets the locked event and its replay of now
     */
    public static function of(User $user, Event $event, Closure $write): Event
    {
        [$isRead, $isFirst] = DB::transaction(static function () use ($event, $write): array {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $before = self::whatMembersRead($locked);
            $write($locked, $locked->replay);
            $locked->unsetRelation('replay');
            $isFirst = $locked->replay_notified_at === null && $locked->hasPublishedReplay();
            if ($isFirst) {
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
     * @return array{string, ?string, ?string}
     */
    private static function whatMembersRead(Event $event): array
    {
        $replay = $event->publishedReplay();

        return [$event->replayState()->value, $replay?->url, $replay?->published_at?->toJSON()];
    }
}
