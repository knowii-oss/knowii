<?php

namespace App\Mail;

use App\Actions\Auth\MagicLinks;
use App\Jobs\Middleware\HideMailErrorText;
use App\Mail\Concerns\HasDeliveryRow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * The email with a link that confirms a sensitive action of a signed-in account (ADR 0078): it never signs a person in. It
 * holds the token, so it is encrypted in the queue (ADR 0064). A mail that fails keeps no recipient address: neither the log
 * nor `failed_jobs` gets the text of the error (HideMailErrorText).
 */
class ProofLink extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    public function __construct(public string $token) {}

    /**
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
        return $this->markdown('emails.proof-link', [
            'url' => route('login.link.show', ['token' => $this->token]),
            'minutes' => MagicLinks::VALIDITY_MINUTES,
        ])->subject(__('Confirm a change to your account on Knowii'));
    }
}
