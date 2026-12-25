<?php

namespace App\Actions\Reports;

use App\Constants;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Reports\ReportsContent;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportReason;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Jobs\SendIllegalReportMail;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use App\Support\InstanceValues;
use App\Support\ItemReaders;
use App\Support\PlainText;
use App\Support\ReportableItem;
use App\Support\ReportableItems;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;
use Visus\Cuid2\Cuid2;

/**
 * A member reports an item of a community (#1394, ADR 0081, slice R1 of the reports design).
 *
 * The answers, in this order: a field that names no item (400); an item that does not exist in the community, or that
 * the person cannot read (404, the same answer: a report tells nothing about an item that the person cannot see); a person
 * who reads the item and is not a member (403); the own item, a marker, and the content of the owner of the community
 * (422, nothing is stored); the other fields (400); a second report on the open case of the item (the first report,
 * unchanged); a new report on an item that the team kept after a report of the same person, and that did not change since
 * (422); the daily limit (429); a new report.
 *
 * The first report of an item opens its case, with a copy of the item and its author: the case keeps them when the
 * author edits or deletes the item. The partial unique index keeps one open case per item when two first reports arrive at
 * once, and the lock of the row of the case orders the reports, the withdraws and the second click of one person.
 *
 * The log lines hold the cuids of the community and of the case only: never the reporter, the reason or the text.
 */
class ReportContent implements ReportsContent
{
    public const string ALREADY_KEPT_MESSAGE = 'The team kept this :kind after your report. You can report it again if it changes.';

    /**
     * The answer of the daily limit (6.2 point 10 of the reports design): the dialog shows it as it comes
     */
    public static function dailyLimitMessage(): string
    {
        return 'You sent many reports today. You can send more tomorrow, or write to '.InstanceValues::contactEmail().'.';
    }

    /**
     * The seconds until the person can send a new report in the community again
     */
    public static function dailyRetryAfter(User $user, Community $community): int
    {
        return max(1, RateLimiter::availableIn(self::dailyKey($user, $community)));
    }

    /**
     * The daily count: a new report of the account in the community counts for this many seconds
     */
    public const int DAY_SECONDS = 86400;

    final public function report(User $user, Community $community, array $input): Report
    {
        Log::info('Processing request to report content', ['community' => $community->cuid]);

        /** @var array{item_kind: string, item_cuid: string} $target */
        $target = Validator::make($input, [
            'item_kind' => ['required', 'string', Rule::enum(KnowiiReportItemKind::class)],
            'item_cuid' => ['required', 'string', 'max:255'],
        ])->validate();
        $kind = KnowiiReportItemKind::from($target['item_kind']);

        $item = ReportableItems::find($community, $kind, $target['item_cuid']);
        if ($item === null || ! ReportableItems::readable($user, $item)) {
            throw (new ModelNotFoundException)->setModel(Report::class, [$target['item_cuid']]);
        }
        self::assertReportable($user, $item);

        PlainText::clean($input, [], ['text']);
        /** @var array{reason: string, text?: string|null, good_faith?: bool} $validated */
        $validated = Validator::make($input, [
            'reason' => ['required', 'string', Rule::enum(KnowiiReportReason::class)],
            'text' => ['nullable', 'string', 'max:'.Constants::REPORT_TEXT_MAX_LENGTH, Rule::requiredIf(fn () => KnowiiReportReason::tryFrom(is_string($input['reason'] ?? null) ? $input['reason'] : '')?->needsText() === true)],
            'good_faith' => ['boolean', 'accepted_if:reason,'.KnowiiReportReason::Illegal->value],
        ], [
            'text.required' => 'Say what is wrong.',
            'good_faith.accepted_if' => 'Confirm that your report is correct and complete.',
        ])->validate();
        $reason = KnowiiReportReason::from($validated['reason']);

        $report = DB::transaction(function () use ($user, $community, $item, $reason, $validated): Report {
            // The community before the membership of a profile, as every action that locks memberships
            Community::query()->whereKey($community->id)->lock('for key share')->first(['id']);
            $case = self::openCase($community, $item);
            $existing = $case !== null ? self::reportOf($user, $case) : null;
            if ($existing !== null) {
                return $existing;
            }

            self::assertChangedSinceKept($user, $community, $item);

            if ($case === null) {
                // A delete at the same moment ends first: a report never opens a case on an item that just went
                $item = ReportableItems::lock($community, $item->kind, $item->cuid(), 'for no key update')
                    ?? throw (new ModelNotFoundException)->setModel(Report::class, [$item->cuid()]);
                self::assertReportable($user, $item);
                // Another request of the same person can open the case first: its report is then the answer
                $case = self::createCase($community, $item);
                $existing = self::reportOf($user, $case);
                if ($existing !== null) {
                    return $existing;
                }
            }

            // The place of the daily limit is taken last, in one step: two new reports at once never both take the last one
            self::takeDailyPlace($user, $community);

            return Report::query()->create([
                'community_id' => $community->id,
                'moderation_case_id' => $case->id,
                'reporter_id' => $user->id,
                'reason' => $reason,
                'text' => $validated['text'] ?? null,
                'good_faith' => $reason === KnowiiReportReason::Illegal && ($validated['good_faith'] ?? false),
                // The export of the author leaves out a report on an item that only its reporters could read
                'readers_at_report' => ItemReaders::ofItem($item),
            ]);
        }, TeamRemovals::ATTEMPTS);

        $report->load(['moderationCase', 'community']);
        if (! $report->wasRecentlyCreated) {
            Log::info('Content reported already by the same person', ['community' => $community->cuid, 'case' => $report->moderationCase->cuid]);

            return $report;
        }

        Log::info('Content reported', ['community' => $community->cuid, 'case' => $report->moderationCase->cuid]);
        self::updateTheTeam($community, $report);

        if ($reason === KnowiiReportReason::Illegal) {
            self::tellOperator($community, $report);
        }

        return $report;
    }

    /**
     * The refusals that need no field, then the policy, which holds the whole rule
     */
    private static function assertReportable(User $user, ReportableItem $item): void
    {
        if (! $user->belongsToCommunity($item->community)) {
            throw new AuthorizationException('Only the members of the community report its content');
        }
        if ($item->authorId === $user->id) {
            throw new BusinessException('You cannot report your own '.$item->kind->label().'.');
        }
        if ($item->isMarker) {
            throw new BusinessException('This '.$item->kind->label().' is no longer there.');
        }
        if ($item->isOwnersContent()) {
            throw new BusinessException(self::ownersContentMessage($item));
        }
        Gate::forUser($user)->authorize('create', [Report::class, $item]);
    }

    /**
     * The team of a community cannot decide on what its owner writes: the person writes to the operator (decision 7 of the
     * reports design). When the configuration names the owner as the account of the operator, the words say it.
     */
    public static function ownersContentMessage(ReportableItem $item): string
    {
        $operator = config()->string('legal.operator', '');
        $message = ':name runs this community, so its team cannot decide on what they write. To report it, write to :operator, who runs this platform: :contact.';
        $owner = $item->community->owner;
        $words = str_replace(
            [':name', ':operator', ':contact'],
            [$owner->name, $operator, config()->string('legal.contact_email', '')],
            $message,
        );

        if (InstanceValues::isOperatorAccount($owner)) {
            $words .= ' The owner of this community also runs this platform. Your email goes to them.';
        }

        return $words;
    }

    /**
     * The report of the person on the case: the case is locked, so the report of another request of the same person is
     * there once it is committed
     */
    private static function reportOf(User $user, ModerationCase $case): ?Report
    {
        return Report::query()->where('moderation_case_id', $case->id)->where('reporter_id', $user->id)->first();
    }

    /**
     * The open case of the item, locked until the end of the transaction, or null
     */
    private static function openCase(Community $community, ReportableItem $item): ?ModerationCase
    {
        return ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $item->kind->value)
            ->where('item_cuid', $item->cuid())
            ->where('status', KnowiiModerationCaseStatus::Open->value)
            ->lockForUpdate()
            ->first();
    }

    /**
     * The first report of an item: its case, with the copy and the author of this moment. Two first reports at once meet
     * the partial unique index: the second insert does nothing, and both read the one open case, locked.
     */
    private static function createCase(Community $community, ReportableItem $item): ModerationCase
    {
        DB::table('moderation_cases')->insertOrIgnore([
            'cuid' => (new Cuid2(24))->toString(),
            'community_id' => $community->id,
            'item_kind' => $item->kind->value,
            ...$item->column(),
            'item_cuid' => $item->cuid(),
            'space_id' => $item->spaceId,
            'conversation_id' => $item->conversationId,
            'author_id' => $item->authorId,
            'source' => 'report',
            'status' => KnowiiModerationCaseStatus::Open->value,
            'content_title' => $item->copyTitle(),
            'content_copy' => $item->copy,
            'content_copied_at' => now(),
            'member_removed' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return self::openCase($community, $item)
            ?? throw (new ModelNotFoundException)->setModel(ModerationCase::class, [$item->cuid()]);
    }

    /**
     * After the team kept an item that the person reported, a new report of the same person needs a change of the item
     * (decision 5 of the reports design): for a post, a comment and a message, an edit after the decision; for a resource,
     * an event and a profile, which have no time of edit, a copy that differs from the copy of the kept case (ADR 0081,
     * point 14)
     */
    private static function assertChangedSinceKept(User $user, Community $community, ReportableItem $item): void
    {
        $kept = ModerationCase::query()
            ->where('community_id', $community->id)
            ->where('item_kind', $item->kind->value)
            ->where('item_cuid', $item->cuid())
            ->where('status', KnowiiModerationCaseStatus::Decided->value)
            ->whereHas('reports', fn ($reports) => $reports->where('reporter_id', $user->id))
            ->latest('decided_at')
            ->latest('id')
            ->first();
        if ($kept === null || $kept->content_action !== KnowiiModerationContentAction::Kept || $kept->decided_at === null) {
            return;
        }

        if (! $item->changedSince($kept->content_title, $kept->content_copy, $kept->decided_at)) {
            throw new BusinessException(str_replace(':kind', $item->kind->label(), self::ALREADY_KEPT_MESSAGE));
        }
    }

    /**
     * 10 new reports a day in one community (section 9 of the reports design). Only a new report takes a place: a second
     * report on the same case and the refusals before it do not. A withdrawn report keeps its place. The count and the
     * check are one step, so two requests at once never both take the last place
     */
    private static function takeDailyPlace(User $user, Community $community): void
    {
        $key = self::dailyKey($user, $community);
        if (RateLimiter::increment($key, self::DAY_SECONDS) > Constants::REPORTS_PER_DAY) {
            throw new ThrottleRequestsException(self::dailyLimitMessage(), null, ['Retry-After' => (string) self::dailyRetryAfter($user, $community)]);
        }
    }

    public static function dailyKey(User $user, Community $community): string
    {
        return 'reports-daily:'.$user->id.':'.$community->id;
    }

    /**
     * A report "Against the law" is a notice to the operator too (decision 23 of the reports design): one mail to its
     * contact address, without the name, the username or the cuid of the reporter. The case stays in the queue of the
     * community. The request only queues the job (SendIllegalReportMail), after the commit: the job counts the mail in the
     * caps and sends it, so the answer to the reporter never waits for the mail and never depends on it
     */
    private static function tellOperator(Community $community, Report $report): void
    {
        if (config()->string('legal.contact_email', '') === '') {
            return;
        }

        DB::afterCommit(static function () use ($community, $report): void {
            try {
                dispatch(new SendIllegalReportMail($report->cuid));
            } catch (Throwable $exception) {
                Log::warning('Mail of a report against the law not sent: its job was not queued', [...self::logContext($community, $report), 'error' => $exception::class]);
            }
        });
    }

    /**
     * A new case, or a new person on it: the queue of the people who may decide loads again, and each of them is told. The
     * report is stored: an update that cannot be sent changes nothing of the answer
     */
    private static function updateTheTeam(Community $community, Report $report): void
    {
        try {
            ModerationCasesChanged::dispatchFor($community, [$report->moderationCase]);
        } catch (Throwable $exception) {
            Log::warning('Live update of the queue of the reports not sent', [...self::logContext($community, $report), 'error' => $exception::class]);
        }
        // Their line (#1480)
        try {
            app(Notifies::class)->notifyReport($report);
        } catch (Throwable $exception) {
            Log::warning('The team was not told about a new report', [...self::logContext($community, $report), 'error' => $exception::class]);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function logContext(Community $community, Report $report): array
    {
        return ['community' => $community->cuid, 'case' => $report->moderationCase->cuid];
    }
}
