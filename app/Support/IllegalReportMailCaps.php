<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The caps of the mails "Against the law" to the operator (#1394, ADR 0081). In any 24 hours, one account causes at most
 * MailSettings::illegalReportsPerAccountPerDay() of them, over all its communities, and the whole instance sends at most
 * MailSettings::illegalReportsPerInstancePerDay(). The report itself is stored either way.
 *
 * The window slides: the cache keeps the time of each mail that went, under the id of the account and once for the instance,
 * and a time counts for 24 hours. A mail that does not go takes no place, and the withdraw of a report gives none back. One
 * lock covers both counts, so two reports at the same moment never both take the last place.
 */
final class IllegalReportMailCaps
{
    /**
     * Why a mail does not go, as the line in the log says it
     */
    public const string ACCOUNT_CAP = 'daily cap of the account';

    public const string INSTANCE_CAP = 'daily cap of the instance';

    public const string BUSY = 'the counts are busy';

    public const string LOCK = 'illegal-report-mails:lock';

    private const string INSTANCE_KEY = 'illegal-report-mails:instance';

    private const int WINDOW_SECONDS = 86400;

    // The lock is held for a few calls of the cache: it frees itself after these seconds, and a request waits for it this long
    private const int LOCK_SECONDS = 10;

    private const int LOCK_WAIT_SECONDS = 5;

    /**
     * Takes a place for a mail that this account causes: null when the mail goes, else why it does not go
     */
    public static function take(User $user): ?string
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return self::BUSY;
        }

        try {
            return self::takeLocked($user);
        } finally {
            $lock->release();
        }
    }

    private static function takeLocked(User $user): ?string
    {
        $accountKey = 'illegal-report-mails:account:'.$user->id;
        $account = self::window($accountKey);
        if (count($account) >= MailSettings::illegalReportsPerAccountPerDay()) {
            return self::ACCOUNT_CAP;
        }
        $instance = self::window(self::INSTANCE_KEY);
        if (count($instance) >= MailSettings::illegalReportsPerInstancePerDay()) {
            return self::INSTANCE_CAP;
        }

        $now = now()->getTimestampMs();
        Cache::put($accountKey, [...$account, $now], self::WINDOW_SECONDS);
        Cache::put(self::INSTANCE_KEY, [...$instance, $now], self::WINDOW_SECONDS);

        return null;
    }

    /**
     * The times (in milliseconds) of the mails of the last 24 hours
     *
     * @return list<int>
     */
    private static function window(string $key): array
    {
        $since = now()->getTimestampMs() - self::WINDOW_SECONDS * 1000;
        $stored = Cache::get($key);
        $times = [];
        foreach (is_array($stored) ? $stored : [] as $time) {
            if (is_int($time) && $time > $since) {
                $times[] = $time;
            }
        }

        return $times;
    }
}
