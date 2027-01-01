<?php

namespace App\Jobs;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiEventChange;
use App\Enums\KnowiiEventNotice;
use App\Models\Event;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One chunk of the lines of an event for the members who answered it (#1482, ADR 0080): a change, a reminder or the
 * replay. On the queue `notifications`, after the commit of the caller; the replay in the transaction that marks the event, so there is no
 * mark without its message. It reads the event again: a moment that is not
 * true any more (the event was cancelled, moved again, or the reminder is late) writes nothing. Each chunk queues the
 * next one when it was full. A retry is harmless (see EventAnswerFanOut). A deleted event drops the job.
 */
class NotifyEventAnswers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  string  $startsAt  the start of the event when the moment happened (ISO 8601): a reminder is for that start only
     */
    public function __construct(
        public readonly Event $event,
        public readonly KnowiiEventNotice $notice,
        public readonly ?KnowiiEventChange $change,
        public readonly ?int $actorId,
        public readonly string $startsAt,
        public readonly int $after = 0,
        public readonly int $size = Constants::NOTIFICATIONS_FANOUT_CHUNK,
    ) {
        $this->onQueue(Constants::QUEUE_NOTIFICATIONS);
        $notice === KnowiiEventNotice::Replay ? $this->beforeCommit() : $this->afterCommit();
    }

    final public function handle(Notifies $notifies): void
    {
        $notifies->deliverAnswers($this->event, $this->notice, $this->change, $this->actorId, $this->startsAt, $this->after, $this->size);
    }
}
