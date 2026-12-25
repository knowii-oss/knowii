<?php

namespace App\Actions\Notifications;

use App\Constants;
use App\Contracts\Notifications\MarksNotificationsSeen;
use App\Models\Notification;
use App\Models\User;
use App\Support\NotificationEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;

/**
 * "Seen" is the state of a line that was on screen (#1474, ADR 0042, design 6.1): the bell number counts only the rows
 * that are not seen. It never sets `read_at`, and it never moves a row up the list (`updated_at` stays).
 */
final class MarkNotificationsSeen implements MarksNotificationsSeen
{
    final public function seen(User $user, array $input): void
    {
        /** @var array{notification_cuids: list<string>, as_of?: array<string, string>} $validated */
        $validated = Validator::make($input, [
            'notification_cuids' => ['required', 'array', 'min:1', 'max:'.Constants::NOTIFICATIONS_SEEN_MAX],
            'notification_cuids.*' => ['required', 'string', 'max:64'],
            'as_of' => ['sometimes', 'array', 'max:'.Constants::NOTIFICATIONS_SEEN_MAX],
            'as_of.*' => ['required', 'date'],
        ])->validate();

        $cuids = $validated['notification_cuids'];
        $asOf = array_intersect_key($validated['as_of'] ?? [], array_flip($cuids));
        $this->markSeen(Notification::query()->where('user_id', $user->id)->readableWith($user)->where(static function (Builder $lines) use ($cuids, $asOf): void {
            $lines->whereIn('cuid', array_values(array_diff($cuids, array_keys($asOf))));
            // The page did not show what joined the line after the state that it had: the line stays new
            foreach ($asOf as $cuid => $date) {
                $lines->orWhere(static fn (Builder $line) => $line->where('cuid', $cuid)->where('updated_at', '<=', CarbonImmutable::parse($date)->utc()));
            }
        }));
    }

    /**
     * @param  Builder<Notification>  $rows
     */
    private function markSeen(Builder $rows): void
    {
        $rows = $rows->whereNull('seen_at');
        $changed = (clone $rows)->get(['notifications.id', 'notifications.cuid', 'notifications.user_id', 'notifications.community_id']);
        if ($changed->isEmpty()) {
            return;
        }

        // toBase: the update must not touch updated_at, which orders the list. The conditions again: a reply can join a line
        // between the two statements
        $rows->whereIn('id', $changed->modelKeys())->toBase()->update(['seen_at' => now()]);
        NotificationEvents::changed($changed);
    }
}
