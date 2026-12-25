<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\StopsEmailGroups;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\NotificationEmailChoice;
use App\Models\User;
use App\Support\NotificationMailWaits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Visus\Cuid2\Cuid2;

/**
 * "Stop emails like this" (#1478, ADR 0054; #1393, ADR 0084). The stop writes the row `off` of each group with the moment of
 * the stop and the state before, in one statement for each group, so two clicks (the header and the page) give one row and
 * keep the first state. A row that is `off` already does not change, so the undo never turns on a group that the member
 * turned off in the settings. The signed address of the link is the only proof: the route checks it, the action never reads
 * a session. The log holds the cuid of the account and the group.
 */
final class StopEmailGroup implements StopsEmailGroups
{
    /**
     * A new row, or a row that is not `off`. `state_before` is null for a group without a row: its default
     */
    private const string STOP = <<<'SQL'
        insert into notification_email_choices as choice (cuid, user_id, "group", state, stopped_by_link_at, created_at, updated_at)
        values (:cuid, :user, :group, 'off', :now, :created, :updated)
        on conflict (user_id, "group") do update
        set state_before = choice.state, state = excluded.state, stopped_by_link_at = excluded.stopped_by_link_at, updated_at = excluded.updated_at
        where choice.state <> 'off'
        SQL;

    final public function stop(User $user, array $groups): void
    {
        $now = now();
        foreach (KnowiiNotificationEmailGroup::inOrder($groups) as $group) {
            $stopped = DB::affectingStatement(self::STOP, [
                'cuid' => (new Cuid2(24))->toString(),
                'user' => $user->id,
                'group' => $group->value,
                'now' => $now,
                'created' => $now,
                'updated' => $now,
            ]);
            if ($stopped > 0) {
                NotificationMailWaits::wake($user);
                Log::info('A notification email group was stopped with the link of an email', ['user' => $user->cuid, 'group' => $group->value]);
            }
        }
    }

    final public function undo(User $user, array $groups): void
    {
        foreach (KnowiiNotificationEmailGroup::inOrder($groups) as $group) {
            $undone = DB::transaction(static function () use ($user, $group): bool {
                $choice = NotificationEmailChoice::query()->where('user_id', $user->id)->where('group', $group->value)->lockForUpdate()->first();
                if ($choice === null || ! $choice->canUndo()) {
                    return false;
                }

                return $choice->state_before === null
                    ? $choice->delete() === true
                    : $choice->forceFill(['state' => $choice->state_before, 'stopped_by_link_at' => null, 'state_before' => null])->save();
            });
            if ($undone) {
                NotificationMailWaits::wake($user);
                Log::info('A notification email group was turned on again with the undo of the stop page', ['user' => $user->cuid, 'group' => $group->value]);
            }
        }
    }
}
