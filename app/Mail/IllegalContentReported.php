<?php

namespace App\Mail;

use App\Jobs\Middleware\HideMailErrorText;
use App\Mail\Concerns\HasDeliveryRow;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * A member reported content as against the law (#1394, ADR 0081, decision 23 of the reports design): one mail to the
 * contact address of the operator, never to a member. It holds the community, the kind, the cuid and the address of the
 * item (a direct message has none: only the participants of its conversation open it), the text of the report and the cuid of the case, and never the name, the username or the cuid of the reporter. The values
 * are texts, not models: once App\Jobs\SendIllegalReportMail queued the mail, the withdraw of the report does not stop it. It holds the words of a person, so
 * it is encrypted in the queue (ADR 0064). A mail that fails keeps no recipient address (HideMailErrorText).
 */
class IllegalContentReported extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use HasDeliveryRow, Queueable, SerializesModels;

    public function __construct(
        public string $communityName,
        public string $itemKind,
        // Null for a direct message: only the participants of its conversation open it
        public ?string $itemUrl,
        public string $itemCuid,
        public string $reportText,
        public string $caseCuid,
        // The item went between the report and the mail: it has no page, and the mail says so
        public bool $itemIsGone = false,
    ) {}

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
        // The public properties also reach the view: these names are other ones
        return $this->markdown('emails.illegal-content-reported', [
            'community' => $this->communityName,
            'kind' => $this->itemKind,
            // "a post", "an event"
            'aKind' => (in_array($this->itemKind[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ').$this->itemKind,
            'url' => $this->itemUrl,
            'gone' => $this->itemIsGone,
            'item' => $this->itemCuid,
            'words' => $this->reportText,
            'case' => $this->caseCuid,
        ])->subject(__('A report of illegal content in :community', ['community' => MailText::subject($this->communityName)]));
    }
}
