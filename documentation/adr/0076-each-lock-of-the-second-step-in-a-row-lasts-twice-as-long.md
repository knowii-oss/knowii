# 0076. Each lock of the second step in a row lasts twice as long

- Status: Accepted
- Date: 2026-12-18
- Issue: none
- Pull request: none
- Amends: [0071](0071-the-two-factor-code-is-the-last-check-and-a-closed-second-step-sends-a-mail.md) (point 2: the mail of a closed second step)

## Context

The wrong codes of two-factor authentication of an account count together on every place that checks a code (`App\Support\SecondFactorTries`, ADR 0071): 5 a minute and 10 an hour. The 10th wrong code of an hour closes the second step of the sign-in until the hour is over, and the member gets a mail. Only a person with the first factor (the password, a sign-in link, the provider) can enter a code. When the hour is over, the count starts again.

## Decision

1. Each lock in a row lasts twice as long as the one before. The first lock of a series stays as it was: 10 wrong codes in an hour close the second step until the end of that hour. The next lock lasts 2 hours, then 4, 8, 16, and at most 24 hours (`Constants::SECOND_FACTOR_LOCK_MAX_HOURS`), from the wrong code that makes it. 20 wrong codes in a day also close the second step (`Constants::SECOND_FACTOR_TRIES_PER_DAY`), as a lock of the series (the first one lasts one hour): the count of the day starts at its first wrong code and ends 24 hours later, with a lock that it makes, or with a new password. The number of locks in a row is kept per account, in the cache. Every place that checks a code shares the series, and the answer of each one during a lock stays the same: "Too many tries" with the wait, a 429 with `Retry-After` on the API sign-in. The answer to the wrong code that closes the second step already says that it is closed, and for how long: "Too many tries" with the wait of the next code (`SecondFactorTries::closedRefusal()`, `SecondFactorTries::closedWords()`), with the status of a wrong code of its place (on the API sign-in, a 401 with these words and the `Retry-After` of the next answer) (#1776).
2. The series ends after 24 hours without a lock (`Constants::SECOND_FACTOR_LOCK_SERIES_END_HOURS`), and at once when the member changes or resets the password: the lock that runs ends then too, with the counts of wrong codes (`SecondFactorTries::endLock()`, called by `UpdateUserPassword` and `ResetUserPassword`). A right code ends neither the lock that runs nor the series.
3. Each lock queues one mail (`App\Mail\SecondFactorLocked`) with the time when the second step opens again, in the time zone of the member and rounded up to the minute, and the words say that a change of the password opens it at once. The mail says what was closed: when the code that made the lock came from the set-up of the second factor, the words name the set-up ("Someone who is signed in to your account ... entered 10 wrong codes while they set up two-factor authentication"), else the second step of the sign-in. The lock is the same.

## Consequences

1. An account takes fewer codes a day while its locks come in a row, and the member keeps one way out at any time: a new password.
2. A member who enters wrong codes in many hours in a row waits longer each time, at most 24 hours, and gets one mail for each lock.
3. A new place that sets a password of an account calls `SecondFactorTries::endLock()` after the write.

## Alternatives considered

1. Keep the closed hour only: each lock lasts one hour at most, whatever came before it.
2. A right code ends the series: a code is not a new proof of the first factor, and the wrong codes of the series came after the first factor.
3. A lock without an end until a new password: a member who only mistyped the codes would wait for a new password.
