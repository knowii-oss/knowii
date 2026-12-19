<?php

namespace App\Enums;

/**
 * A moment that tells the members who answered an event (#1482, ADR 0080, events design 8.2 to 8.5), and which kind each
 * answer gets. Never stored: it names the job.
 */
enum KnowiiEventNotice: string
{
    // A move, a new place or meeting address, a cancel, a restore (kind 26)
    case Changed = 'changed';
    // 24 hours before the start (kind 27)
    case Reminder24h = 'reminder_24h';
    // 1 hour before the start (kind 28)
    case Reminder1h = 'reminder_1h';
    // The replay link was added (kind 29)
    case Replay = 'replay';

    /**
     * The kind of the line for a member with this answer, or null when the answer gets nothing. No and no answer never get
     * a line.
     */
    final public function kindFor(KnowiiEventAnswer $answer): ?KnowiiNotificationKind
    {
        return match ($this) {
            self::Changed => $answer === KnowiiEventAnswer::No ? null : KnowiiNotificationKind::EventChanged,
            self::Reminder24h => $answer === KnowiiEventAnswer::Yes ? KnowiiNotificationKind::EventReminder24h : null,
            self::Reminder1h => $answer === KnowiiEventAnswer::Yes ? KnowiiNotificationKind::EventReminder1h : null,
            self::Replay => match ($answer) {
                KnowiiEventAnswer::Replay => KnowiiNotificationKind::EventReplay,
                KnowiiEventAnswer::Yes => KnowiiNotificationKind::EventReplayYes,
                KnowiiEventAnswer::No => null,
            },
        };
    }

    /**
     * The answers that get a line, as stored values
     *
     * @return list<string>
     */
    final public function answers(): array
    {
        return array_values(array_map(
            static fn (KnowiiEventAnswer $answer): string => $answer->value,
            array_filter(KnowiiEventAnswer::cases(), fn (KnowiiEventAnswer $answer): bool => $this->kindFor($answer) !== null),
        ));
    }
}
