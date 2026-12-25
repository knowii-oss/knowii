<?php

namespace App\Actions\Notifications;

use App\Contracts\Notifications\PlansNotificationMail;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Mail\NeedsYou;
use App\Models\NotificationMailWait;
use App\Models\User;
use App\Support\EmailSuppression;
use App\Support\MailSettings;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailHistory;
use App\Support\NotificationMailItems;
use App\Support\NotificationMailRhythm;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The planner of the notification emails (#1393, ADR 0084). It takes the due rows of `notification_mail_waits` in chunks, reads
 * each chunk with a fixed number of queries, writes the next moment of every row, and queues the emails after the commit.
 *
 * The row of an account whose email is queued moves to the next slot in the same transaction. So a second run, or a second
 * server, queues no second email, and a run that stops before the queue loses nothing: the next slot takes the account again.
 * `skip locked`: a row that a send holds waits for the next minute.
 *
 * The planner reads the date of the oldest item only. What the email holds, and whether it may go, is the claim of the email
 * (NeedsYou).
 */
final class PlanNotificationMail implements PlansNotificationMail
{
    public const int CHUNK = 500;

    private const string MOVE = 'update notification_mail_waits as wait set due_at = next.due_at, updated_at = ?'
        .' from (values %ROWS%) as next (user_id, due_at) where wait.user_id = next.user_id';

    /**
     * {@inheritDoc}
     */
    public function plan(): array
    {
        $result = ['queued' => 0, 'moved' => 0, 'ended' => 0, 'failed' => 0];
        $after = 0;
        do {
            [$last, $count, $mails, $moved, $ended] = DB::transaction(fn (): array => $this->planChunk($after));
            $after = $last;
            $result['moved'] += $moved;
            $result['ended'] += $ended;
            foreach ($mails as $user) {
                $this->queue($user, $result['queued']) ? $result['queued']++ : $result['failed']++;
            }
        } while ($count === self::CHUNK);

        return $result;
    }

    /**
     * @return array{int, int, list<User>, int, int} the last account, the number of rows, the accounts whose email goes now, and
     *                                               the numbers of the rows that wait and of the rows that are gone
     */
    private function planChunk(int $after): array
    {
        $now = CarbonImmutable::now();
        $ids = array_values(NotificationMailWait::query()
            ->where('due_at', '<=', $now)
            ->where('user_id', '>', $after)
            ->orderBy('user_id')
            ->limit(self::CHUNK)
            ->lock('for update skip locked')
            ->get(['id', 'user_id'])
            ->map(static fn (NotificationMailWait $wait): int => $wait->user_id)
            ->all());
        if ($ids === []) {
            return [$after, 0, [], 0, 0];
        }

        /** @var Collection<int, User> $users */
        $users = User::query()->whereIn('id', $ids)->orderBy('id')->get();
        $waiting = NotificationMailItems::waitingSince($ids, $now);
        $choices = NotificationMailChoices::ofMany($users);
        $histories = NotificationMailHistory::ofMany($ids, $now);
        $suppressed = EmailSuppression::among($users);

        $mails = [];
        $moments = [];
        $ended = [];
        foreach ($users as $user) {
            $items = $waiting[$user->id] ?? [];
            if ($items === []) {
                $ended[] = $user->id;

                continue;
            }

            $moment = $user->hasVerifiedEmail() && ! isset($suppressed[$user->id])
                ? $this->momentOf($items, $now, $choices[$user->id], $histories[$user->id] ?? new NotificationMailHistory)
                : null;
            if ($moment !== null && $moment->lessThanOrEqualTo($now)) {
                $mails[] = $user;
                $moment = null;
            }
            // Queued, or stopped by something without a moment (a group that is off, the address): the next slot looks again,
            // until the items are too old. A change of the choices wakes the row before
            $moments[$user->id] = $moment ?? NotificationMailRhythm::slotAfter($now, $choices[$user->id]);
        }
        $this->move($moments, $now);
        if ($ended !== []) {
            NotificationMailWait::query()->whereIn('user_id', $ended)->delete();
        }

        return [$ids[count($ids) - 1], count($ids), $mails, count($moments) - count($mails), count($ended)];
    }

    /**
     * When the email about these items goes, or null when nothing of them may go
     *
     * @param  list<array{group: KnowiiNotificationEmailGroup, community: int, since: CarbonImmutable}>  $items
     */
    private function momentOf(array $items, CarbonImmutable $now, NotificationMailChoices $choices, NotificationMailHistory $history): ?CarbonImmutable
    {
        $since = null;
        foreach ($items as $item) {
            if ($choices->allows($item['group']) && $choices->allowsCommunity($item['community']) && ($since === null || $item['since']->lessThan($since))) {
                $since = $item['since'];
            }
        }

        return $since === null ? null : $history->nextMoment($since, $now, $choices);
    }

    /**
     * @param  array<int, CarbonImmutable>  $moments  by account
     */
    private function move(array $moments, CarbonImmutable $now): void
    {
        if ($moments === []) {
            return;
        }
        $values = [$now];
        foreach ($moments as $userId => $moment) {
            array_push($values, $userId, $moment->utc());
        }

        DB::update(str_replace('%ROWS%', implode(', ', array_fill(0, count($moments), '(cast(? as bigint), cast(? as timestamp))')), self::MOVE), $values);
    }

    /**
     * Queues the email of an account. The emails of a run are spread over the rate of the mail provider: without it, the rate
     * limiter gives thousands of jobs back to the queue again and again
     */
    private function queue(User $user, int $before): bool
    {
        $rate = MailSettings::ratePerSecond();
        $delay = $rate === 0 ? 0 : intdiv($before, $rate);
        try {
            $delay === 0 ? Mail::to($user)->queue(new NeedsYou($user)) : Mail::to($user)->later($delay, new NeedsYou($user));

            return true;
        } catch (Throwable $exception) {
            // The account was closed at this moment, or the queue does not answer: the other accounts go on, and this one is
            // due again at the next slot. The class only: the text can name the person
            Log::error('A notification mail could not be queued', ['user' => $user->cuid, 'exception' => $exception::class]);

            return false;
        }
    }
}
