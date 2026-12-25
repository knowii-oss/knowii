<?php

namespace App\Support;

use App\Constants;
use App\Mail\SecondFactorLocked;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The tries of the code of two-factor authentication (a code of the authenticator app or a recovery code). Every place that
 * checks a code checks it here: the challenge of the web sign-in, the API sign-in, the code of a sensitive action (the
 * settings of the second factor), the confirmation of a first set-up of the second factor, the deletion of the account
 * (the page and the API) and the transfer of the ownership of a community.
 *
 * The count is the account, whatever the IP address, the session or the token of the request: at most
 * Constants::SECOND_FACTOR_TRIES_PER_MINUTE wrong codes a minute AND Constants::SECOND_FACTOR_TRIES_PER_HOUR wrong codes an
 * hour, for all these places together. Then every code of the account is refused, also a right one, until the time of the
 * count is over. Only a wrong code counts: a right one does not count, and it gives no earlier wrong code back. The
 * caller checks the first factor before (the password, a sign-in link, the provider, a session), so a person who does not
 * have it cannot make the account wait.
 *
 * A code is counted before it is checked, in one step of the cache, as a try of the password (App\Support\PasswordTries):
 * codes that are sent at the same time cannot pass the limit together. A code that is refused is not a wrong code: it
 * leaves the count as it was.
 *
 * The wrong code that reaches the limit of the hour, or Constants::SECOND_FACTOR_TRIES_PER_DAY wrong codes in 24 hours,
 * closes the second step of the account (a lock, ADR 0076). The count of the day starts at its first wrong code, and ends
 * after 24 hours, with a lock that it makes, or with a new password. The first lock of a series lasts until the end of the
 * hour of the count (one hour when the count of the day makes it); each next lock in a row lasts twice as long as the one
 * before (2 hours, 4, 8, 16), at most Constants::SECOND_FACTOR_LOCK_MAX_HOURS. The series ends after
 * Constants::SECOND_FACTOR_LOCK_SERIES_END_HOURS without a lock, and at once with a change or a reset of the password
 * (endLock(), which also ends the lock that runs). A right code ends neither. Each lock queues one mail to the member
 * (App\Mail\SecondFactorLocked): the second step (or the set-up, when a code of a set-up made the lock) is closed until a
 * given time, and a member who did not send the codes changes the password. The answer to the wrong code that closes the second step already says that it is closed, and for
 * how long ("Too many tries" with the wait of the next code: closedRefusal(), closedWords()), and keeps the status of a
 * wrong code of its place.
 */
final class SecondFactorTries
{
    /**
     * Checks a code of the account: true for a right code
     *
     * @param  Closure(): bool  $isRight  The check itself: it runs only while the count of the account has tries left
     * @param  bool  $duringSetUp  The code confirms a first set-up of the second factor: the mail of a lock says so. The
     *                             counts and the lock are the same
     *
     * @throws ThrottleRequestsException When the account has no try left: with the seconds to wait (`Retry-After`)
     */
    public static function check(User $user, Closure $isRight, bool $duringSetUp = false): bool
    {
        // A lock that runs refuses every code, also a right one, and counts nothing
        $closed = self::closedRefusal($user);
        if ($closed !== null) {
            throw $closed;
        }

        $hourKey = self::key($user, 'hour');
        $dayKey = self::key($user, 'day');
        // The count of the day has no wait of its own: its limit closes the second step (a lock)
        $counts = [
            self::key($user, 'minute') => [Constants::SECOND_FACTOR_TRIES_PER_MINUTE, 60],
            $hourKey => [Constants::SECOND_FACTOR_TRIES_PER_HOUR, 3600],
            $dayKey => [null, 86400],
        ];

        // Counted first: this code has its place before it is read
        $wait = 0;
        $counted = [];
        foreach ($counts as $key => [$limit, $seconds]) {
            $count = RateLimiter::increment($key, $seconds);
            $counted[$key] = $count;
            if ($limit !== null && $count > $limit) {
                $wait = max($wait, RateLimiter::availableIn($key));
            }
        }

        if ($wait > 0 || ! $isRight()) {
            if ($wait > 0) {
                // A refused code is no wrong code: it gives its places back
                self::giveBack($counts);

                throw self::refusal($wait);
            }

            // The wrong code that reaches the limit of the hour, or the limit of the day, closes the second step
            // A count of the day above its limit closes it too: a request that the minute or the hour refused can hold a
            // place of the day for a moment. The lock (one, through Cache::add) ends the count of the day. A count of the hour
            // above its limit never comes here: it refuses the code above
            $byDay = $counted[$dayKey] >= Constants::SECOND_FACTOR_TRIES_PER_DAY;
            if ($byDay || $counted[$hourKey] === self::lockCount()) {
                self::lock($user, $hourKey, $byDay ? $dayKey : null, $duringSetUp);
            }

            return false;
        }

        // A right code does not count: it gives its own places back, never the place of an earlier wrong code
        self::giveBack($counts);

        return true;
    }

    /**
     * The check of a form field that holds a code of the authenticator app or a recovery code, for an account with
     * two-factor authentication: a validation error on the field when the code is missing, wrong, or when the account has
     * no try left
     *
     * @param  (Closure(): void)|null  $onWrongCode  Runs for a wrong code, before the error
     *
     * @throws ValidationException
     */
    public static function validate(User $user, ?string $code, string $field = 'code', ?Closure $onWrongCode = null): void
    {
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return;
        }

        if ($code === null || $code === '') {
            throw ValidationException::withMessages([$field => __('Enter the code of your authenticator app or a recovery code.')]);
        }

        try {
            $right = self::check($user, static fn (): bool => SecondFactor::passesEither($user, $code));
        } catch (ThrottleRequestsException $e) {
            throw ValidationException::withMessages([$field => self::waitWords($e)]);
        }

        if (! $right) {
            if ($onWrongCode !== null) {
                $onWrongCode();
            }

            throw ValidationException::withMessages([$field => self::closedWords($user) ?? __('auth.app_or_recovery_code')]);
        }
    }

    /**
     * The refusal of every code of the account while its second step is closed (a lock), with the seconds to wait
     * (`Retry-After`). The wrong code that closes the second step gets it too, so that its answer already says that the
     * second step is closed, and for how long, as the answer of the next code. Null when the second step is open
     */
    public static function closedRefusal(User $user): ?ThrottleRequestsException
    {
        $locked = self::lockedFor($user);

        return $locked > 0 ? self::refusal($locked) : null;
    }

    /**
     * The words of a refusal of a closed second step (closedRefusal()): "Too many tries", with the time to wait. Null when
     * the second step is open
     */
    public static function closedWords(User $user): ?string
    {
        $closed = self::closedRefusal($user);

        return $closed !== null ? self::waitWords($closed) : null;
    }

    /**
     * Ends the lock of the second step that runs, the series of locks and the counts of wrong codes of the account: the
     * member set a new password (a change or a reset). The new password is the way out of a lock
     */
    public static function endLock(User $user): void
    {
        Cache::forget(self::lockKey($user));
        Cache::forget(self::seriesKey($user));
        RateLimiter::clear(self::key($user, 'minute'));
        RateLimiter::clear(self::key($user, 'hour'));
        RateLimiter::clear(self::key($user, 'day'));
    }

    /**
     * The words of a refusal: "Too many tries", with the time to wait
     */
    public static function waitWords(ThrottleRequestsException $e): string
    {
        $retryAfter = $e->getHeaders()['Retry-After'] ?? '60';

        return TooManyTries::words(is_numeric($retryAfter) ? (int) $retryAfter : 60);
    }

    /**
     * The number of wrong codes in an hour that closes the second step of the account
     */
    public static function lockCount(): int
    {
        return Constants::SECOND_FACTOR_TRIES_PER_HOUR;
    }

    /**
     * Closes the second step of the account. The first lock of a series lasts until the end of the hour of the count, or
     * one hour when the count of the day makes it; each next lock lasts twice as long as the lock before, at most
     * Constants::SECOND_FACTOR_LOCK_MAX_HOURS. A lock that the count of the day makes ends that count. Only the request
     * that closes the second step counts the lock in the series and queues the mail
     *
     * @param  string|null  $dayKey  The count of the day, when it makes the lock
     */
    private static function lock(User $user, string $hourKey, ?string $dayKey, bool $duringSetUp): void
    {
        // A store can give a number back as a text (Redis)
        $series = Cache::get(self::seriesKey($user));
        $number = (is_numeric($series) ? max(0, (int) $series) : 0) + 1;
        $seconds = match (true) {
            $number > 1 => min(Constants::SECOND_FACTOR_LOCK_MAX_HOURS, 2 ** min($number - 1, 10)) * 3600,
            $dayKey !== null => 3600,
            default => max(1, RateLimiter::availableIn($hourKey)),
        };
        $until = CarbonImmutable::now()->addSeconds($seconds);

        if (! Cache::add(self::lockKey($user), $until->getTimestamp(), $seconds)) {
            return;
        }
        Cache::put(self::seriesKey($user), $number, $seconds + Constants::SECOND_FACTOR_LOCK_SERIES_END_HOURS * 3600);
        if ($dayKey !== null) {
            RateLimiter::clear($dayKey);
        }

        self::tellTheMember($user, $until, $number, $dayKey !== null ? Constants::SECOND_FACTOR_TRIES_PER_DAY : self::lockCount(), $duringSetUp);
    }

    /**
     * The seconds until the lock of the account ends, 0 when no lock runs
     */
    private static function lockedFor(User $user): int
    {
        $until = Cache::get(self::lockKey($user));

        return is_numeric($until) ? max(0, (int) $until - CarbonImmutable::now()->getTimestamp()) : 0;
    }

    /**
     * Queues the mail that tells the member that the second step is closed, and until when: one for each lock. A mail that
     * cannot be queued changes nothing of the answer: one log line with the class of the error
     */
    private static function tellTheMember(User $user, CarbonImmutable $until, int $number, int $wrongCodes, bool $duringSetUp): void
    {
        Log::warning('Two-factor codes closed', ['user' => $user->cuid, 'lock' => $number, 'until' => $until->toIso8601String()]);
        try {
            Mail::to($user)->queue((new SecondFactorLocked($until, $user->timeZone() ?? config()->string('app.timezone'), $wrongCodes, $duringSetUp))->recordDelivery($user));
        } catch (Throwable $exception) {
            Log::warning('The mail of closed two-factor codes was not queued', ['user' => $user->cuid, 'error' => $exception::class]);
        }
    }

    private static function refusal(int $wait): ThrottleRequestsException
    {
        return new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => (string) max(1, $wait)]);
    }

    private static function key(User $user, string $period): string
    {
        return 'second-factor-tries:'.$period.':'.$user->cuid;
    }

    private static function lockKey(User $user): string
    {
        return 'second-factor-lock:'.$user->cuid;
    }

    private static function seriesKey(User $user): string
    {
        return 'second-factor-lock-series:'.$user->cuid;
    }

    /**
     * @param  array<string, array{0: int|null, 1: int}>  $counts
     */
    private static function giveBack(array $counts): void
    {
        foreach ($counts as $key => [, $seconds]) {
            RateLimiter::decrement($key, $seconds);
        }
    }
}
