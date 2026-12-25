<?php

namespace App\Jobs;

use App\Enums\KnowiiReportItemKind;
use App\Mail\IllegalContentReported;
use App\Models\Report;
use App\Support\IllegalReportMailCaps;
use App\Support\ReportableItems;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The mail to the operator about a report "Against the law" (#1394, ADR 0081, point 16). The request stores the report and
 * queues this job, which takes the place of the mail in the caps (App\Support\IllegalReportMailCaps) and queues the mail. It
 * holds the cuid of the report only, and reads the rest when it runs: a report that was withdrawn before, or whose reporter
 * deleted the account (its text is gone), sends no mail. It runs on the queue `default`, with no limiter and no hold.
 *
 * While another job holds the counts, or after an error before the place is taken, the job goes back to the queue, TRIES
 * times in all. Once the report has its place, nothing sends a mail again: one report sends at most one mail. Each mail that
 * does not go leaves one line in the log, with the community and the case or the cuid of the report: never the reporter,
 * the text or the words of an error.
 */
class SendIllegalReportMail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const int TRIES = 10;

    // The wait after a try: these seconds, times the number of the try
    private const int WAIT_SECONDS = 5;

    /**
     * @var int
     */
    public $tries = self::TRIES;

    public function __construct(public readonly string $reportCuid) {}

    public function handle(): void
    {
        $contact = config()->string('legal.contact_email', '');
        if ($contact === '') {
            return;
        }

        try {
            $report = Report::query()->with(['community', 'moderationCase'])->where('cuid', $this->reportCuid)->first();
            if ($report === null) {
                Log::info('Mail of a report against the law not sent: the report is no longer there', ['report' => $this->reportCuid]);

                return;
            }
            $context = ['community' => $report->community->cuid, 'case' => $report->moderationCase->cuid];
            if ($report->reporter_id === null) {
                Log::warning('Mail of a report against the law not sent: its reporter deleted the account', $context);

                return;
            }

            $mail = self::mailOf($report);
            $refusal = IllegalReportMailCaps::take($report->reporter_id, $report->cuid);
        } catch (Throwable $exception) {
            if (! $this->tryAgain()) {
                $this->logError($exception);
            }

            return;
        }

        if ($refusal === IllegalReportMailCaps::BUSY && $this->tryAgain()) {
            return;
        }
        if ($refusal !== null) {
            Log::warning('Mail of a report against the law not sent'.($refusal === IllegalReportMailCaps::ALREADY_TAKEN ? ' again: ' : ': ').$refusal, $context);

            return;
        }

        // The report has its place from here: an error ends the job, so no try sends a second mail
        try {
            Mail::to($contact)->queue($mail->recordDelivery());
        } catch (Throwable $exception) {
            Log::warning('Mail of a report against the law not sent: the mail was not queued', [...$context, 'error' => $exception::class]);
        }
    }

    /**
     * The queue gave the job up, for example after the end of its worker
     */
    public function failed(?Throwable $exception): void
    {
        $this->logError($exception);
    }

    /**
     * Puts the job back in the queue: false on its last try, and on a connection that runs the job in the request (`sync`),
     * which cannot run it later
     */
    private function tryAgain(): bool
    {
        if ($this->job === null || $this->job instanceof SyncJob || $this->attempts() >= self::TRIES) {
            return false;
        }
        $this->release(self::WAIT_SECONDS * $this->attempts());

        return true;
    }

    private function logError(?Throwable $exception): void
    {
        Log::warning('Mail of a report against the law not sent: the job ended with an error', ['report' => $this->reportCuid, 'error' => $exception !== null ? $exception::class : null]);
    }

    /**
     * The item as it is now. An item that went since the report has no page: its copy is in the case
     */
    private static function mailOf(Report $report): IllegalContentReported
    {
        $case = $report->moderationCase;
        $item = ReportableItems::find($report->community, $case->item_kind, $case->item_cuid);

        return new IllegalContentReported(
            communityName: $report->community->name,
            itemKind: $case->item_kind->label(),
            itemUrl: $item === null || $item->isMarker ? null : $item->pageUrl,
            itemCuid: $case->item_cuid,
            reportText: (string) $report->text,
            caseCuid: $case->cuid,
            itemIsGone: $case->item_kind !== KnowiiReportItemKind::DirectMessage && ($item === null || $item->isMarker),
        );
    }
}
