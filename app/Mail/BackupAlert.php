<?php

namespace App\Mail;

use App\Jobs\Middleware\HideMailErrorText;
use App\Mail\Concerns\HasDeliveryRow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * The backups of the instance need a look (#1182, ADR 0030): `backups:watch` sends it to the addresses of MAIL_ALERT_TO only, as the alert
 * of the mail budget (MailBudgetAlert), and never to a member.
 */
class BackupAlert extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    public function __construct(public string $problem) {}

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
        return $this->markdown('emails.backup-alert', ['site' => config()->string('app.name')])
            ->subject(__('The backups of :site need a look', ['site' => config()->string('app.name')]));
    }
}
