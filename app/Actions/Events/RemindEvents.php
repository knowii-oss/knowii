<?php

namespace App\Actions\Events;

use App\Contracts\Events\RemindsEvents;
use App\Contracts\Notifications\Notifies;
use App\Enums\KnowiiEventState;
use App\Models\Event;
use App\Support\EventReminders;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The reminders of the events (#1482, ADR 0080, events design 8.3). For each reminder (24 hours, then 1 hour): the
 * published events whose start is in the future and whose reminder time came, with the guard of that reminder open.
 *
 * Each guard is claimed with one conditional update (still open, still published, the same start), so two runs, or a run
 * and a move, never both queue it. A reminder that is due is queued for the start that the run saw; the job reads the
 * event again. A reminder that is late is skipped: the 24-hour reminder once the 1-hour reminder is due (the scheduler
 * stopped for a while). Nothing is sent for an event that started: the query never reads it.
 */
final class RemindEvents implements RemindsEvents
{
    private const int CHUNK = 200;

    final public function remind(): array
    {
        $queued = 0;
        $skipped = 0;
        $now = now();

        foreach (EventReminders::notices() as $notice) {
            $guard = EventReminders::guard($notice);
            Event::query()
                ->where('state', KnowiiEventState::Published->value)
                ->whereNull($guard)
                ->where('starts_at', '>', $now)
                ->where('starts_at', '<=', $now->copy()->addMinutes(EventReminders::minutesBefore($notice)))
                ->chunkById(self::CHUNK, function (Collection $events) use ($notice, $guard, $now, &$queued, &$skipped): void {
                    foreach ($events as $event) {
                        $claimed = Event::query()
                            ->whereKey($event->id)
                            ->whereNull($guard)
                            ->where('state', KnowiiEventState::Published->value)
                            ->where('starts_at', $event->starts_at)
                            ->toBase()
                            ->update([$guard => $now]) === 1;
                        if (! $claimed) {
                            continue;
                        }
                        if (EventReminders::isDue($event, $notice, $now)) {
                            app(Notifies::class)->notifyAnswers($event, $notice);
                            $queued++;
                        } else {
                            $skipped++;
                        }
                    }
                });
        }

        if ($queued > 0 || $skipped > 0) {
            Log::info('Event reminders', ['queued' => $queued, 'skipped' => $skipped]);
        }

        return ['queued' => $queued, 'skipped' => $skipped];
    }
}
