<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiNotificationKind;
use App\Mail\ContentDecision;
use App\Mail\ReportHandled;
use App\Models\MailDelivery;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Report;
use App\Models\User;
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
