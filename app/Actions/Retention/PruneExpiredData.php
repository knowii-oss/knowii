<?php

namespace App\Actions\Retention;

use App\Constants;
use App\Contracts\Reports\ClosesModerationCases;
use App\Contracts\Retention\PrunesExpiredData;
use App\Enums\KnowiiInvitationImportState;
use App\Enums\KnowiiModerationCaseStatus;
use App\Models\AccessGroupGrant;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\CommunityInvitation;
use App\Models\EmailSuppression;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\InvitationImport;
use App\Models\InviteLinkUse;
use App\Models\MailDelivery;
use App\Models\MailWebhookEvent;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationEmailSetting;
use App\Models\OwnershipOffer;
use App\Models\User;
use App\Support\ExportFolder;
use App\Support\Films\FilmsThatGo;
use App\Support\InvitationMailCaps;
use App\Support\Removals\RemovalList;
use App\Support\Retention;
use App\Support\Rooms\RecordingParts;
use App\Support\TextKey;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Deletes the data that Knowii keeps only for a time (ADR 0030, #1306), with the periods of App\Support\Retention:
 *
 * - community invitations, some days after they expire
 * - imports of invitations from a file (#1390): a preview that nobody sent some hours after the upload, a sent import as
 *   long as an invitation lives after its confirm
 * - the count of the daily caps of the invitation mails (#1390): a row 24 hours after its mail went to the queue
 * - the keys of the texts that people sent (#1981): 24 hours after the text was saved
 * - personal API tokens, some days after their expiry date
 * - failed background jobs (their payload can hold personal data)
 * - password reset tokens after their validity
 * - sessions (IP address, browser) after the session lifetime, when they are stored in the database: Laravel
 *   deletes them only at random on some requests
 * - notifications (#1474): the rows that the member read, some days after they read them, and the rows that they never read,
 *   some days after they were written
 * - answers of members to events (#1515, ADR 0053), some days after the end of their event
 * - the kept places of a cohort, and the people who left it or were taken out of it (#2063, ADR 0108), some days after its last day
 * - the records of the joins through an invite link (#1391, ADR 0062), some days after the join
 * - the reasons for access groups that ended (#1452, ADR 0088), some days after their end
 * - reports (#1394, ADR 0081): an open case whose content went, that nobody may decide or that waited too long closes,
 *   without its copy; a closed case goes with its reports some days after its close. A case that the operator holds stays
 * - the raw files of the recordings of live rooms (#1939), some days after the end of the recording
 * - a question about a new owner of a community, some days after it ended, with the message about it (#1910)
 * - the list of what people deleted or took out (#1941), when the oldest backup is younger
 * - community exports (zip files of `php artisan communities:export`, #1353) after their retention period
 * - a new email address that waits for its confirmation (#1706, ADR 0058), some days after the request: the address and
 *   the time of the request are cleared, the account stays
 * - the delivery log of the mail and the ids of the reports of the mail provider (#1478), some days after they were
 *   written; a count of soft bounces that stopped nothing, some days after the last bounce, and a suppression row about
 *   an address that the account does not have any more
 * - the end of a pause of the notification email (#1393, ADR 0084), once it is over: the other email settings stay
 * - cache entries after their expiry (sign-in link tokens, rate limit counters by IP address), when the cache is the
 *   database: an expired entry stays in the table until someone reads its key again
 */
final class PruneExpiredData implements PrunesExpiredData
{
    final public function prune(bool $dryRun = false): array
    {
        $counts = [
            'invitations' => $this->apply(
                CommunityInvitation::query()->where('created_at', '<', now()->subDays(Retention::invitationValidityDays() + Retention::expiredInvitationsDays()))->toBase(),
                $dryRun
            ),
            // A preview that nobody sent, and the record of a sent import as long as an invitation lives (#1390, ADR 0061). The
            // rows go by the cascade
            'invitation_imports' => $this->apply(
                InvitationImport::query()
                    ->where(fn ($query) => $query
                        ->where(fn ($preview) => $preview->where('state', KnowiiInvitationImportState::Preview->value)->where('created_at', '<', now()->subHours(Retention::invitationImportPreviewHours())))
                        ->orWhere('confirmed_at', '<', now()->subDays(Retention::invitationImportsDays())))
                    ->toBase(),
                $dryRun
            ),
            // The count of the daily caps of the invitation mails (#1390, ADR 0061): a row that counts no more
            'invitation_mails' => $this->apply(
                DB::table('invitation_mails')->where('created_at', '<', now()->subHours(InvitationMailCaps::WINDOW_HOURS)),
                $dryRun
            ),
            // The keys of the texts that people sent (#1981): a key that counts no more
            'sent_texts' => $this->apply(
                DB::table('sent_texts')->where('created_at', '<=', now()->subHours(TextKey::HOURS)),
                $dryRun
            ),
            'api_tokens' => $this->apply(
                PersonalAccessToken::query()->whereNotNull('expires_at')->where('expires_at', '<', now()->subDays(Retention::expiredApiTokensDays()))->toBase(),
                $dryRun
            ),
            'failed_jobs' => $this->apply(
                $this->table(config('queue.failed.database'), config('queue.failed.table'), 'failed_jobs')
                    ->where('failed_at', '<', now()->subDays(Retention::failedJobsDays())),
                $dryRun
            ),
            'password_reset_tokens' => $this->apply(
                $this->table(null, config('auth.passwords.users.table'), 'password_reset_tokens')
                    ->where('created_at', '<', now()->subMinutes(Retention::passwordResetMinutes())),
                $dryRun
            ),
            'sessions' => config('session.driver') === 'database'
                ? $this->apply(
                    $this->table(config('session.connection'), config('session.table'), 'sessions')
                        ->where('last_activity', '<', now()->subMinutes(Retention::sessionMinutes())->getTimestamp()),
                    $dryRun
                )
                : 0,
            'cache' => $this->pruneCache($dryRun),
            // Read rows by their read date, unread rows by their creation date (ADR 0042)
            'notifications' => $this->apply(
                Notification::query()
                    ->where(fn ($query) => $query
                        ->where('read_at', '<', now()->subDays(Retention::notificationsReadDays()))
                        ->orWhere(fn ($unread) => $unread->whereNull('read_at')->where('created_at', '<', now()->subDays(Retention::notificationsUnreadDays()))))
                    ->toBase(),
                $dryRun
            ),
            // An answer says what a member planned to do: it has no use long after the event (ADR 0053)
            'event_answers' => $this->apply(
                EventAnswer::query()
                    ->whereIn('event_id', Event::query()->where('ends_at', '<', now()->subDays(Retention::eventAnswersDays()))->select('id'))
                    ->toBase(),
                $dryRun
            ),
            // A kept place, and that a person left a cohort or was taken out (#2063): for its hosts, until the notice of the entry ends
            'cohort_places' => $this->apply(CohortPlace::query()->whereIn('cohort_id', self::cohortsThatEnded())->toBase(), $dryRun),
            'cohort_ends' => $this->apply(CohortMember::query()->whereNotNull('ended_at')->whereIn('cohort_id', self::cohortsThatEnded())->toBase(), $dryRun),
            // Who joined through an invite link (#1391, ADR 0062): the count of the link stays
            'invite_link_uses' => $this->apply(
                InviteLinkUse::query()->where('created_at', '<', now()->subDays(Retention::inviteLinkUsesDays()))->toBase(),
                $dryRun
            ),
            // The question about a new owner that ended (#1910, ADR 0035), with the message about it
            'ownership_offers' => $this->apply(OwnershipOffer::query()->where('ends_at', '<', now()->subDays(Constants::OWNERSHIP_ENDS_DAYS))->toBase(), $dryRun),
            // The reasons for access groups that ended (#1452, ADR 0088). One that holds stays, and nobody leaves a group here
            'ended_grants' => $this->apply(
                AccessGroupGrant::query()->where('ended_at', '<', now()->subDays(Retention::endedGrantsDays()))->toBase(),
                $dryRun
            ),
            // Reports (#1394, ADR 0081): an open case whose content went, that nobody may decide or that waited too long
            // closes, and its copy goes. A closed case goes with its reports after its period. A held case stays
            'moderation_cases_gone' => app(ClosesModerationCases::class)->closeGone($dryRun),
            'moderation_undecided' => app(ClosesModerationCases::class)->closeNotDecided($dryRun),
            'moderation_cases' => $this->apply(
                ModerationCase::query()
                    ->where('status', '<>', KnowiiModerationCaseStatus::Open->value)
                    ->where('closed_at', '<', now()->subDays(Retention::reportsDays()))
                    ->whereNull('held_at')
                    ->toBase(),
                $dryRun
            ),
            // Email delivery (#1478, ADR 0054): the delivery log and the ids of the reports of the mail provider
            'mail_deliveries' => $this->apply(
                MailDelivery::query()->where('created_at', '<', now()->subDays(Retention::mailDeliveriesDays()))->toBase(),
                $dryRun
            ),
            'mail_webhook_events' => $this->apply(
                MailWebhookEvent::query()->where('created_at', '<', now()->subDays(Retention::mailWebhookEventsDays()))->toBase(),
                $dryRun
            ),
            // A count of soft bounces that stopped nothing, after its period, and a row about another address than the
            // address of the account (it applies no more). A suppressed row of the current address stays
            'email_suppressions' => $this->apply(
                EmailSuppression::query()
                    ->where(fn ($query) => $query
                        ->where(fn ($counting) => $counting->whereNull('suppressed_at')->where('last_event_at', '<', now()->subDays(Retention::emailSoftBouncesDays())))
                        ->orWhereNotExists(fn (Builder $same) => $same->select(DB::raw(1))->from('users')->whereColumn('users.id', 'email_suppressions.user_id')->whereRaw('lower(users.email) = email_suppressions.email')))
                    ->toBase(),
                $dryRun
            ),
            // The voices and the pictures of people (#1939, ADR 0094): the row and the proofs of the yes stay with the event
            'recording_parts' => RecordingParts::prune($dryRun),
            // The films that show somebody who went out, after their last day (#1941, ADR 0104). `rooms:settle` does it each minute
            'replays_taken_out' => FilmsThatGo::prune($dryRun),
            // Offline, and not deleted: nobody answered a person who did not agree
            'replays_not_answered' => FilmsThatGo::takeOffline($dryRun),
            // No backup can hold what these lines are about any more
            'removals' => RemovalList::prune($dryRun),
            'exports' => $this->pruneExports($dryRun),
            'pending_emails' => $this->prunePendingEmails($dryRun),
            'email_pauses' => $this->pruneEmailPauses($dryRun),
        ];

        Log::info($dryRun ? 'Expired data found' : 'Expired data deleted', $counts);

        return $counts;
    }

    /**
     * The export files are copies of personal data: they stay only for a few days (data rule 8)
     */
    private function pruneExports(bool $dryRun): int
    {
        $disk = Storage::disk(ExportFolder::DISK);
        $limit = now()->subDays(Retention::exportsDays())->getTimestamp();
        $deleted = 0;

        foreach ($disk->files(ExportFolder::DIRECTORY) as $file) {
            if ($disk->lastModified($file) >= $limit) {
                continue;
            }
            if ($dryRun || $disk->delete($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * A change of the email address that was never confirmed (#1706): the account keeps its address, and the pending one goes
     */
    private function prunePendingEmails(bool $dryRun): int
    {
        $query = User::query()
            ->where(fn ($pending) => $pending->whereNotNull('pending_email')->orWhereNotNull('pending_email_requested_at'))
            ->where(fn ($old) => $old->whereNull('pending_email_requested_at')->orWhere('pending_email_requested_at', '<=', now()->subDays(Retention::pendingEmailDays())))
            ->toBase();

        return $dryRun ? $query->count() : $query->update(['pending_email' => null, 'pending_email_requested_at' => null]);
    }

    /**
     * A pause of the notification email that is over (#1393, ADR 0084): its date goes, the other settings stay
     */
    private function pruneEmailPauses(bool $dryRun): int
    {
        $query = NotificationEmailSetting::query()->where('paused_until', '<=', now())->toBase();

        return $dryRun ? $query->count() : $query->update(['paused_until' => null]);
    }

    final public function pruneExpiredCache(bool $dryRun = false): int
    {
        return $this->pruneCache($dryRun);
    }

    private function pruneCache(bool $dryRun): int
    {
        $store = config('cache.default');
        if (! is_string($store) || config("cache.stores.{$store}.driver") !== 'database') {
            return 0;
        }

        $connection = config("cache.stores.{$store}.connection");
        $table = config("cache.stores.{$store}.table");
        $lockConnection = config("cache.stores.{$store}.lock_connection") ?? $connection;
        $lockTable = config("cache.stores.{$store}.lock_table");
        $now = now()->getTimestamp();

        $entries = $this->apply($this->table($connection, $table, 'cache')->where('expiration', '<', $now), $dryRun);
        $locks = $this->apply($this->table($lockConnection, $lockTable, 'cache_locks')->where('expiration', '<', $now), $dryRun);

        return $entries + $locks;
    }

    private function table(mixed $connection, mixed $table, string $default): Builder
    {
        return DB::connection(is_string($connection) && $connection !== '' ? $connection : null)
            ->table(is_string($table) && $table !== '' ? $table : $default);
    }

    /**
     * The cohorts whose last day, in their own time zone, is more than the days of the notice ago
     *
     * @return EloquentBuilder<Cohort>
     */
    private static function cohortsThatEnded(): EloquentBuilder
    {
        return Cohort::query()->whereRaw('ends_on < (?::timestamptz AT TIME ZONE time_zone)::date - ?::int', [now(), Constants::COHORT_DAYS_AFTER_THE_END])->select('id');
    }

    private function apply(Builder $query, bool $dryRun): int
    {
        return $dryRun ? $query->count() : $query->delete();
    }
}
