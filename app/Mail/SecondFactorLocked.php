<?php

namespace App\Mail;

use App\Constants;
use App\Jobs\Middleware\HideMailErrorText;
use App\Mail\Concerns\HasDeliveryRow;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the member that the second step of the sign-in of the account is closed (App\Support\SecondFactorTries): the first
 * factor was right, then wrong codes of two-factor authentication reached the limit of the hour or of the day. It says
 * until when (rounded up to the minute), that
 * a change of the password opens the second step again at once (ADR 0076), and links to the page of a password reset. When
 * the wrong codes came during the set-up of the second factor, the words name the set-up, not the sign-in. One
 * mail for each lock. An account mail (ADR 0054): the default
 * queue, never held, and not under the caps of the account mails that a form asks for. It holds no IP address and no place.
 * It goes through the queue, encrypted, and a mail that fails keeps no recipient address (HideMailErrorText, ADR 0069). It
 * prints no text that a person typed: the zone of the time is a name of the IANA list (KnownTimeZone).
 */
class SecondFactorLocked extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    /**
     * @param  CarbonImmutable  $until  When the second step opens again
     * @param  string  $timeZone  The zone in which the mail shows that time: the one of the member, else the one of the
     *                            instance
     * @param  int  $wrongCodes  The number of wrong codes that closed it: the limit of the hour or the one of the day
     * @param  bool  $duringSetUp  The code that closed it came from the set-up of the second factor
     */
    public function __construct(public CarbonImmutable $until, public string $timeZone, public int $wrongCodes = Constants::SECOND_FACTOR_TRIES_PER_HOUR, public bool $duringSetUp = false) {}

    /**
     * A mail that fails keeps no recipient address: neither the log nor `failed_jobs` gets the text of the error
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HideMailErrorText];
    }

    /**
     * @return $this
     */
    public function build(): static
    {
        // The time is shown to the minute, rounded up: the mail never names a time before the end of the lock
        $until = $this->until->setTimezone($this->timeZone);
        if ($until->second > 0 || $until->microsecond > 0) {
            $until = $until->startOfMinute()->addMinute();
        }

        return $this->markdown('emails.second-factor-locked', [
            'setUp' => $this->duringSetUp,
            'count' => $this->wrongCodes,
            'closedUntil' => $until->format('Y-m-d H:i').' ('.$this->timeZone.')',
            'resetUrl' => route('password.request'),
        ])->subject(__('Wrong two-factor codes on your account on Knowii'));
    }
}
