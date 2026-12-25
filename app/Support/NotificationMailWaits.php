<?php

namespace App\Support;

use App\Models\NotificationMailWait;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

/**
 * The accounts with something that waits for a notification email (#1393, ADR 0084), one row for each. A row says when the
 * planner looks at the account again, and nothing else: the planner reads what waits, and computes the moment.
 *
 * Locks are always taken in one order: the accounts, the conversations, then the rows here (ADR 0084, point 36).
 */
final class NotificationMailWaits
{
    /**
     * The row is due now, also when it waited for a later moment: the planner computes the moment again with the new line. The
     * row can wait for the next slot because of a line that no email may hold. "Do update" waits for a planner or a send that
     * holds the row: after it, the row is there, or the insert makes a new one, so no line is forgotten
     */
    private const string ADD = <<<'SQL'
        insert into notification_mail_waits (cuid, user_id, due_at, created_at, updated_at)
        values %ROWS%
        on conflict (user_id) do update set due_at = least(notification_mail_waits.due_at, excluded.due_at), updated_at = excluded.updated_at
        SQL;

    /**
     * Something new waits for each account, with one statement. Call it in the transaction that writes the line or the message.
     * The rows are taken in the order of the accounts, so two writers with the same accounts never wait for each other
     */
    public static function add(int ...$userIds): void
    {
        if ($userIds === []) {
            return;
        }
        sort($userIds);
        $now = now();
        $values = [];
        foreach ($userIds as $userId) {
            array_push($values, (new Cuid2(24))->toString(), $userId, $now, $now, $now);
        }
        DB::statement(str_replace('%ROWS%', implode(', ', array_fill(0, count($userIds), '(?, ?, ?, ?, ?)')), self::ADD), $values);
    }

    /**
     * The state of the row of an account, for moveFrom(). It takes no lock: each write of the row gives another state, a
     * write that keeps the moment too. Null when nothing waits
     */
    public static function stateOf(User $user): ?string
    {
        $state = DB::table('notification_mail_waits')->where('user_id', $user->id)->selectRaw('xmin::text as state')->value('state');

        return is_string($state) ? $state : null;
    }

    /**
     * The next moment of an account, only when nobody wrote the row since stateOf(): something new came with that write, and
     * its moment stays
     */
    public static function moveFrom(User $user, ?string $state, CarbonImmutable $dueAt): void
    {
        if ($state !== null) {
            NotificationMailWait::query()->where('user_id', $user->id)->whereRaw('xmin::text = ?', [$state])->update(['due_at' => $dueAt]);
        }
    }

    /**
     * A choice of the member changed (the zone, the rhythm, the quiet hours, a group, a community, the pause), or a mail was
     * refused for its moment: the planner computes the moment again. An account where nothing waits has no row, and gets none
     */
    public static function wake(User $user): void
    {
        NotificationMailWait::query()->where('user_id', $user->id)->update(['due_at' => now()]);
    }
}
