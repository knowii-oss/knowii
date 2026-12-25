<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * The caps of the mails "Against the law" to the operator (#1394, ADR 0081). In any 24 hours, one account causes at most
 * MailSettings::illegalReportsPerAccountPerDay() of them, over all its communities, and the whole instance sends at most
 * MailSettings::illegalReportsPerInstancePerDay(). The report itself is stored either way.
 *
 * The window slides: the cache keeps the time of each mail under the cuid of its report, in a list for the account and in one
 * for the instance, and a time counts for 24 hours. A mail that a cap refuses takes no place, and the withdraw of a report
 * gives none back. One lock covers both counts, so two reports at the same moment never both take the last place. A report
 * takes one place only: the job (App\Jobs\SendIllegalReportMail) that runs again for it gets ALREADY_TAKEN.
 */
final class IllegalReportMailCaps
{
    /**
     * Why a mail does not go, as the line in the log says it
     */
    public const string ACCOUNT_CAP = 'daily cap of the account';

    public const string INSTANCE_CAP = 'daily cap of the instance';

    public const string BUSY = 'the counts are busy';

    public const string ALREADY_TAKEN = 'an earlier try of the job took its place';

    public const string LOCK = 'illegal-report-mails:lock';

    // The lock is held for a few calls of the cache: it frees itself after these seconds
    public const int LOCK_SECONDS = 10;

    private const string INSTANCE_KEY = 'illegal-report-mails:instance';

    private const int WINDOW_SECONDS = 86400;

    // A store can keep the end of an entry in whole seconds: the lists stay a little longer, and window() decides
    private const int KEEP_SECONDS = self::WINDOW_SECONDS + 60;

    /**
     * Takes the place of the mail of a report of this account: null when the mail goes, else why it does not go. It never
     * waits: BUSY when another job holds the counts at this moment
     */
    public static function take(int $accountId, string $reportCuid): ?string
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if ($lock->get() !== true) {
            return self::BUSY;
        }

        try {
            return self::takeLocked($accountId, $reportCuid);
        } finally {
            $lock->release();
        }
    }

    private static function takeLocked(int $accountId, string $reportCuid): ?string
    {
        $accountKey = 'illegal-report-mails:account:'.$accountId;
        $account = self::window($accountKey);
        if (isset($account[$reportCuid])) {
            return self::ALREADY_TAKEN;
        }
        if (count($account) >= MailSettings::illegalReportsPerAccountPerDay()) {
            return self::ACCOUNT_CAP;
        }
        $instance = self::window(self::INSTANCE_KEY);
        // A try that stopped between the two writes below holds its place of the instance already
        unset($instance[$reportCuid]);
        if (count($instance) >= MailSettings::illegalReportsPerInstancePerDay()) {
            return self::INSTANCE_CAP;
        }

        // The list of the account comes last: it is the one that says that the report has its place
        $now = now()->getTimestampMs();
        Cache::put(self::INSTANCE_KEY, [...$instance, $reportCuid => $now], self::KEEP_SECONDS);
        Cache::put($accountKey, [...$account, $reportCuid => $now], self::KEEP_SECONDS);

        return null;
    }

    /**
     * The times (in milliseconds) of the mails of the last 24 hours, by the cuid of the report
     *
     * @return array<string, int>
     */
    private static function window(string $key): array
    {
        $since = now()->getTimestampMs() - self::WINDOW_SECONDS * 1000;
        $stored = Cache::get($key);
        $times = [];
        foreach (is_array($stored) ? $stored : [] as $cuid => $time) {
            if (is_string($cuid) && is_int($time) && $time > $since) {
                $times[$cuid] = $time;
            }
        }

        return $times;
    }
}
