<?php

namespace App\Support;

use App\Actions\Notifications\Notify;
use App\Constants;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReportReason;
use App\Mail\ContentDecision;
use App\Mail\ReportHandled;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Who is told about a decision on a report, and how it is written (#1480, ADR 0081): the author of the content, when the
 * decision removed the content or the author, and each reporter, when the case is closed.
 *
 * The role of the person in the case is the whole rule: not the membership (a person who left or was removed is told, and
 * keeps the line), not a mute, not a block and not a choice of emails. A withdrawn report and a deleted account have no role.
 *
 * The line about a new report is for the people who may decide on its case, and it stands only while the case waits for them
 * (ModerationCases::awaitedDeciders()).
 */
final class ModerationNotices
{
    /**
     * Writes the line and queues the email of every person of the case. A second run for the same case writes nothing.
     */
    public static function tell(ModerationCase $case): void
    {
        foreach (self::recipients($case) as [$userId, $kind]) {
            self::tellOne($case, $userId, $kind);
        }
    }

    /**
     * Writes the line about a new report for each person whom its case waits for, but not for the person who sent it. A second
     * run for the same report writes nothing.
     */
    public static function tellTeam(Report $report): void
    {
        foreach (ModerationCases::awaitedDeciders([$report->moderation_case_id])[$report->moderation_case_id] ?? [] as $userId) {
            if ($userId !== $report->reporter_id) {
                self::tellDecider($report, $userId);
            }
        }
    }

    /**
     * Whether the person has the role that the kind of line is for
     */
    public static function hasRole(ModerationCase $case, int $userId, KnowiiNotificationKind $kind): bool
    {
        return self::roles([$case->id], [$userId], $kind) !== [];
    }

    /**
     * The rows, among the given ones, whose recipient has the role of the line in its case, by the id of the row. At most one
     * query for each of the three kinds, for each part of 500 cases.
     *
     * @param  Collection<int, Notification>  $rows
     * @return array<int, true>
     */
    public static function withStandingRole(Collection $rows): array
    {
        $standing = [];
        foreach ([...KnowiiNotificationKind::ofModeration(), KnowiiNotificationKind::ReportNew] as $kind) {
            $ofKind = $rows->filter(static fn (Notification $row): bool => $row->kind === $kind && $row->moderation_case_id !== null);
            if ($ofKind->isEmpty()) {
                continue;
            }
            $roles = self::roles(array_values($ofKind->map(static fn (Notification $row): int => (int) $row->moderation_case_id)->all()), array_values($ofKind->map(static fn (Notification $row): int => $row->user_id)->all()), $kind);
            foreach ($ofKind as $row) {
                if (isset($roles[$row->moderation_case_id.':'.$row->user_id])) {
                    $standing[$row->id] = true;
                }
            }
        }

        return $standing;
    }

    /**
     * The cuid of the report of the member, by the id of its case, for the lines about a result
     *
     * @param  Collection<int, Notification>  $rows  the rows of one member
     * @return array<int, string>
     */
    public static function reportCuids(User $user, Collection $rows): array
    {
        $caseIds = $rows->filter(static fn (Notification $row): bool => $row->kind === KnowiiNotificationKind::ReportResult)->pluck('moderation_case_id')->unique()->values()->all();
        if ($caseIds === []) {
            return [];
        }

        return Report::query()->where('reporter_id', $user->id)->whereIn('moderation_case_id', $caseIds)->get(['id', 'cuid', 'moderation_case_id'])
            ->mapWithKeys(static fn (Report $report): array => [$report->moderation_case_id => $report->cuid])->all();
    }

    /**
     * The different reasons of the reports of other people that stand, in the order of the enum, by the id of the case, for the
     * lines about new reports. A report that was withdrawn leaves them
     *
     * @param  Collection<int, Notification>  $rows  the rows of one member
     * @return array<int, list<KnowiiReportReason>>
     */
    public static function reportReasons(int $userId, Collection $rows): array
    {
        $caseIds = $rows->filter(static fn (Notification $row): bool => $row->kind === KnowiiNotificationKind::ReportNew)->pluck('moderation_case_id')->unique()->values()->all();
        if ($caseIds === []) {
            return [];
        }

        $found = Report::query()
            ->whereIn('moderation_case_id', $caseIds)
            ->where(static fn (Builder $others) => $others->whereNull('reporter_id')->orWhere('reporter_id', '!=', $userId))
            ->distinct()
            ->get(['moderation_case_id', 'reason'])
            ->groupBy('moderation_case_id');

        $reasons = [];
        foreach ($found as $caseId => $reports) {
            $reasons[(int) $caseId] = array_values(array_filter(KnowiiReportReason::cases(), static fn (KnowiiReportReason $reason): bool => $reports->contains('reason', $reason)));
        }

        return $reasons;
    }

    /**
     * Why no email about a decision goes to this account, whatever the case (a code of NotificationMailGate), or null. The
     * line in the application stays. No choice of the member is read: this is account mail
     */
    public static function mailRefusal(User $user): ?string
    {
        return match (true) {
            ! $user->hasVerifiedEmail() => NotificationMailGate::ADDRESS_NOT_VERIFIED,
            EmailSuppression::appliesTo($user) => NotificationMailGate::ADDRESS_SUPPRESSED,
            default => null,
        };
    }

    /**
     * The people of the case: the author of an acting decision, and each reporter of a closed case. The person who decided
     * knows the result of their own report.
     *
     * @return list<array{0: int, 1: KnowiiNotificationKind}>
     */
    private static function recipients(ModerationCase $case): array
    {
        if ($case->status === KnowiiModerationCaseStatus::Open) {
            return [];
        }

        $recipients = [];
        if ($case->author_id !== null && self::hasRole($case, $case->author_id, KnowiiNotificationKind::ModerationDecision)) {
            $recipients[] = [$case->author_id, KnowiiNotificationKind::ModerationDecision];
        }
        $reporters = Report::query()->where('moderation_case_id', $case->id)->whereNotNull('reporter_id')->orderBy('id')->pluck('reporter_id')->unique();
        foreach ($reporters as $reporterId) {
            if (is_numeric($reporterId) && (int) $reporterId !== $case->decided_by) {
                $recipients[] = [(int) $reporterId, KnowiiNotificationKind::ReportResult];
            }
        }

        return $recipients;
    }

    /**
     * The people who have the role of the kind in one of the cases, as "<case id>:<user id>"
     *
     * @param  list<int>  $caseIds
     * @param  list<int>  $userIds
     * @return array<string, true>
     */
    private static function roles(array $caseIds, array $userIds, KnowiiNotificationKind $kind): array
    {
        if ($kind === KnowiiNotificationKind::ReportNew) {
            $standing = [];
            foreach (ModerationCases::awaitedDeciders(array_values(array_unique($caseIds)), array_values(array_unique($userIds))) as $caseId => $deciderIds) {
                foreach ($deciderIds as $deciderId) {
                    $standing[$caseId.':'.$deciderId] = true;
                }
            }

            return $standing;
        }

        $pairs = $kind === KnowiiNotificationKind::ModerationDecision
            ? ModerationCase::query()->actingDecisions()->whereIn('id', $caseIds)->whereIn('author_id', $userIds)->get(['id', 'author_id'])
                ->map(static fn (ModerationCase $case): string => $case->id.':'.$case->author_id)
            : Report::query()->whereIn('moderation_case_id', $caseIds)->whereIn('reporter_id', $userIds)->get(['id', 'moderation_case_id', 'reporter_id'])
                ->map(static fn (Report $report): string => $report->moderation_case_id.':'.$report->reporter_id);

        return array_fill_keys(array_values($pairs->all()), true);
    }

    /**
     * One person: the line, the row of the delivery log and the queued email, in one transaction, under the lock of the
     * account (the limit of the emails is counted under it). The lock lets the inserts that name the account go on
     */
    private static function tellOne(ModerationCase $case, int $userId, KnowiiNotificationKind $kind): void
    {
        $line = DB::transaction(static function () use ($case, $userId, $kind): ?Notification {
            $user = User::query()->whereKey($userId)->lock('for no key update')->first();
            if ($user === null || Notification::query()->where('user_id', $userId)->where('kind', $kind->value)->where('moderation_case_id', $case->id)->exists()) {
                return null;
            }

            $line = Notification::query()->create([
                'user_id' => $userId,
                'community_id' => $case->community_id,
                'kind' => $kind,
                'moderation_case_id' => $case->id,
                'dedupe_key' => $kind->value.':'.$case->id,
            ]);
            if (self::mailRefusal($user) === null) {
                self::queueMail($case, $user, $line);
            }

            return $line;
        });

        if ($line !== null) {
            NotificationEvents::changed([$line]);
        }
    }

    /**
     * One person of the team: their line about the case, in one transaction, under the lock of the account, then the one of the
     * case, then the one of the last line: a line that is read or deleted at the same moment does not take the news with it. The case stays open until the commit, so a decision at the same moment comes after the line, and its own job takes
     * the line away. The case stays: the lock is not the one of a delete.
     *
     * A line that is not read says "New" again. After a line that was read, a new line comes. A line that was written or moved at
     * or after the date of the report says it already: the job ran before.
     *
     * The email about the line is queued in the same transaction (NewReportMails).
     */
    private static function tellDecider(Report $report, int $userId): void
    {
        $line = DB::transaction(static function () use ($report, $userId): ?Notification {
            $user = User::query()->whereKey($userId)->lock('for no key update')->first();
            $case = ModerationCase::query()->whereKey($report->moderation_case_id)->lock('for no key update')->first();
            // Changed since the list of the people: the case is closed, the right is gone, or the report is withdrawn (the withdraw
            // holds the lock of the case)
            if ($user === null || $case === null || ModerationCases::awaitedDeciders([$case->id], [$userId]) === [] || ! Report::query()->whereKey($report->id)->exists()) {
                return null;
            }

            $last = Notification::query()->where('user_id', $userId)->where('kind', KnowiiNotificationKind::ReportNew->value)->where('moderation_case_id', $case->id)->latest('id')->lockForUpdate()->first();
            if ($last !== null && $report->created_at !== null && $last->updated_at >= $report->created_at) {
                return null;
            }
            if ($last !== null && $last->read_at === null) {
                DB::update(Notify::BUNDLE, ['actor' => null, 'now' => now(), 'older' => $report->created_at, 'date' => $report->created_at, 'id' => $last->id]);

                $line = $last;
            } else {
                $line = Notification::query()->create([
                    'user_id' => $userId,
                    'community_id' => $case->community_id,
                    'kind' => KnowiiNotificationKind::ReportNew,
                    'moderation_case_id' => $case->id,
                    'dedupe_key' => KnowiiNotificationKind::ReportNew->value.':'.$case->id,
                    'unseen_since' => $report->created_at,
                ]);
            }
            NewReportMails::queue($user, $line);

            return $line;
        });

        if ($line !== null) {
            NotificationEvents::changed([$line]);
        }
    }

    /**
     * The limit counts the emails of the account in the last 24 hours, by their kind on the delivery log. Over it, the line
     * is the message: the log names the case, not the account. The email names its line, as the notification email does
     */
    private static function queueMail(ModerationCase $case, User $user, Notification $line): void
    {
        $mail = $line->kind === KnowiiNotificationKind::ModerationDecision ? new ContentDecision($user, $case) : new ReportHandled($user, $case);
        $sent = MailDelivery::query()
            ->where('user_id', $user->id)
            ->where('kind', MailKinds::of($mail::class))
            ->where('created_at', '>', now()->subDay())
            ->count();
        if ($sent >= Constants::MODERATION_MAILS_PER_ACCOUNT_PER_DAY) {
            Log::info('An email about a decision on a report is not sent: the limit of its account', ['case' => $case->cuid, 'kind' => $line->kind->value]);

            return;
        }

        Mail::queue($mail->recordDelivery($user));
        MailDelivery::query()->where('cuid', $mail->deliveryCuid)->sole()->items()->create(['notification_id' => $line->id, 'through_item_id' => $case->id]);
    }
}
