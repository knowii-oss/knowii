<?php

namespace App\Actions\InvitationImports;

use App\Constants;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InvitationImports\DeletesInvitationImports;
use App\Contracts\InvitationImports\ImportsAudiences;
use App\Enums\KnowiiInvitationImportOutcome;
use App\Enums\KnowiiInvitationImportRefusal;
use App\Enums\KnowiiInvitationImportState;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\InvitationImport;
use App\Models\User;
use App\Support\AdvisoryLocks;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportRefused;
use App\Support\AudienceImports\AudienceImportReport;
use App\Support\AudienceImports\AudienceMapping;
use App\Support\InvitationImports\InvitationCsvRecord;
use App\Support\InvitationImports\InvitationImportMailChecks;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class ImportAudience implements ImportsAudiences
{
    /**
     * The namespace of the session advisory lock of a run (the first key of `pg_try_advisory_lock`; the second is the id
     * of the community)
     */
    public const int LOCK_RUN = AdvisoryLocks::AUDIENCE_IMPORT;

    public const string ANOTHER_RUN = 'Another import runs for this community now.';

    public const string NO_RIGHT_ANY_MORE = 'The account that invites cannot invite people to this community any more. Nothing more was sent.';

    public const string PREVIEW_GONE = 'A set of this run was deleted before its confirm: another upload of the same account replaced it. Nothing more was sent.';

    public function __construct(
        private readonly CreatesInvitationImports $creates,
        private readonly ConfirmsInvitationImports $confirms,
        private readonly DeletesInvitationImports $deletes,
    ) {}

    /**
     * The import of an audience file (#1396, ADR 0079), through the bulk invitations of ADR 0061 only: each set of at
     * most Constants::MAX_INVITATION_IMPORT_ROWS records is a preview of CreatesInvitationImports::create() (every check
     * of a row), then a confirm of ConfirmsInvitationImports::confirm() (the invitations, the daily caps, the month, the
     * hold, the mail queue). It never creates an account.
     *
     * 1. The gate `addCommunityMember` of the account, then the mapping against the file and the community
     *    (AudienceMapping::records()): any problem refuses the run before anything changes. One run at a time per
     *    community (a session advisory lock), the dry run too.
     * 2. Before each set, the records whose address has an invitation in the community, valid or expired, are skipped
     *    ("invited already", one query per set): a reminder goes only through the send again of the import log.
     * 3. Before each confirm, the room of the caps (InvitationImportMailChecks::room()). A set with more valid rows than
     *    the room is made again with the records up to the last valid row that fits. A set with no valid row is not
     *    sent. A set with valid rows and no room stops the run, as a confirm that a cap refuses. The preview of a set is
     *    deleted whenever it is not confirmed. A second run continues where the first stopped.
     * 4. The account that loses its right, or a preview that another upload of the same account replaced, ends the run
     *    with a fixed sentence: the report still counts what was sent.
     * 5. A dry run makes every preview in a transaction that it rolls back, and counts what the caps of now let go. Its
     *    log lines carry `audience_dry_run`.
     *
     * @throws AuthorizationException
     * @throws BusinessException
     * @throws AudienceImportRefused
     */
    final public function import(User $user, Community $community, AudienceFile $file, AudienceMapping $mapping, bool $dryRun): AudienceImportReport
    {
        Gate::forUser($user)->authorize('addCommunityMember', $community);

        $plan = $mapping->records($file, $community);
        $report = new AudienceImportReport($dryRun);
        $report->rows = count($file->rows);
        $report->notSelected = $plan['not_selected'];
        $report->checked = count($plan['records']);
        foreach ($plan['duplicates'] as $duplicate) {
            $report->refuse($duplicate['row'], $duplicate['reason'], $duplicate['detail']);
        }

        if (! self::lockRun($community)) {
            throw new AudienceImportRefused(self::ANOTHER_RUN);
        }
        try {
            if ($dryRun) {
                $this->dryRun($user, $community, $plan['records'], $report);
            } else {
                $this->run($user, $community, $plan['records'], $report);
            }
        } finally {
            DB::select('select pg_advisory_unlock(?, ?)', [self::LOCK_RUN, $community->id % 2147483647]);
        }

        Log::info('Audience import run', [
            'community' => $community->cuid,
            'user' => $user->cuid,
            'dry_run' => $dryRun,
            'imports' => $report->imports,
            'invited' => $report->invited,
            'refused' => count($report->refused),
            'left' => $report->left,
            'stopped' => $report->stoppedBy !== null,
        ]);

        return $report;
    }

    /**
     * @param  list<InvitationCsvRecord>  $records
     */
    private function run(User $user, Community $community, array $records, AudienceImportReport $report): void
    {
        $count = count($records);
        $at = 0;
        while ($at < $count) {
            $slice = array_slice($records, $at, Constants::MAX_INVITATION_IMPORT_ROWS);
            [$set, $invited] = self::withoutInvited($community, $slice);
            $import = null;
            try {
                $last = null;
                if ($set !== []) {
                    $import = $this->creates->create($user, $community, $set, []);
                    $valid = self::validRows($import);
                    if ($valid !== []) {
                        $room = InvitationImportMailChecks::room($user, $community);
                        if ($room < 1) {
                            $report->stoppedBy = self::capWords($user, $community, 1);
                            break;
                        }
                        if (count($valid) > $room) {
                            // The records up to the last valid row that fits, in the order of the file
                            $last = $valid[$room - 1];
                            $set = array_values(array_filter($set, static fn (InvitationCsvRecord $record): bool => $record->rowNumber <= $last));
                            // The new preview of the same account replaces the older one
                            $import = $this->creates->create($user, $community, $set, []);
                        }
                        try {
                            $import = $this->confirms->confirm($user, $import);
                        } catch (BusinessException $e) {
                            // A cap that another request filled meanwhile: the confirm changed nothing
                            $report->stoppedBy = $e->getMessage();
                            break;
                        }
                        $report->imports[] = $import->cuid;
                    }
                    self::tally($report, $import);
                }
                self::skipInvited($report, $invited, $last);
                $at += $last === null ? count($slice) : count(array_filter($slice, static fn (InvitationCsvRecord $record): bool => $record->rowNumber <= $last));
            } catch (AuthorizationException) {
                $report->stoppedBy = self::NO_RIGHT_ANY_MORE;
                $report->failed = true;
                break;
            } catch (ModelNotFoundException) {
                $report->stoppedBy = self::PREVIEW_GONE;
                $report->failed = true;
                break;
            } finally {
                if ($import !== null) {
                    $this->discard($user, $community, $import);
                }
            }
        }
        $report->left = $count - $at;
    }

    /**
     * Every set checked as a preview in a transaction that is rolled back: no preview, no invitation, no mail stays. The
     * log lines of the previews carry `audience_dry_run`: they point to nothing
     *
     * @param  list<InvitationCsvRecord>  $records
     */
    private function dryRun(User $user, Community $community, array $records, AudienceImportReport $report): void
    {
        Log::withContext(['audience_dry_run' => true]);
        DB::beginTransaction();
        try {
            foreach (array_chunk($records, Constants::MAX_INVITATION_IMPORT_ROWS) as $slice) {
                [$set, $invited] = self::withoutInvited($community, $slice);
                if ($set !== []) {
                    self::tally($report, $this->creates->create($user, $community, $set, []));
                }
                self::skipInvited($report, $invited, null);
            }
            $valid = $report->invited;
            $report->invited = min($valid, InvitationImportMailChecks::room($user, $community));
            $report->later = $valid - $report->invited;
            if ($report->later > 0) {
                $report->stoppedBy = self::capWords($user, $community, $valid);
            }
        } finally {
            DB::rollBack();
            Log::withoutContext(['audience_dry_run']);
        }
    }

    /**
     * The records of a set that were never invited, and the others with what the report says of their choice to be hidden.
     * Invited already: the address has an invitation in the community, valid or expired; or an earlier import of the
     * community sent it one (a row queued, sent, held or failed, kept for the retention of the imports), also when a
     * manager cancelled that invitation since: a cancel is a decision about that person, and a later run does not undo
     * it. A member of the community is left to the checks of the import, which count it as a member. One query for the
     * set.
     *
     * The choice of a record is not carried only when an invitation of the address is there, and neither that invitation
     * nor an earlier import of the community carried the choice for the address. A choice that a join applied (the join
     * clears it on the invitation) was carried.
     *
     * @param  list<InvitationCsvRecord>  $slice
     * @return array{0: list<InvitationCsvRecord>, 1: list<array{record: InvitationCsvRecord, invitation: bool, carried: bool}>}
     */
    private static function withoutInvited(Community $community, array $slice): array
    {
        $emails = array_values(array_unique(array_map(static fn (InvitationCsvRecord $record): string => mb_strtolower(trim($record->email)), $slice)));
        // A member is counted as one by the checks of the import: both parts leave the members out
        $sentRows = DB::table('invitation_import_rows')
            ->join('invitation_imports', 'invitation_imports.id', '=', 'invitation_import_rows.invitation_import_id')
            ->where('invitation_imports.community_id', $community->id)
            ->whereIn('invitation_import_rows.outcome', [
                KnowiiInvitationImportOutcome::Queued->value,
                KnowiiInvitationImportOutcome::Sent->value,
                KnowiiInvitationImportOutcome::Held->value,
                KnowiiInvitationImportOutcome::Failed->value,
            ])
            ->whereIn(DB::raw('lower(invitation_import_rows.email)'), $emails)
            ->whereNotExists(self::memberOf($community, 'invitation_import_rows.email'))
            ->select([
                DB::raw('lower(invitation_import_rows.email) as address'),
                DB::raw('false as invitation'),
                DB::raw('invitation_import_rows.hidden_from_member_list as carried'),
            ]);
        $invited = DB::table('community_invitations')
            ->where('community_id', $community->id)
            ->whereIn(DB::raw('lower(email)'), $emails)
            ->whereNotExists(self::memberOf($community, 'community_invitations.email'))
            ->select([DB::raw('lower(email) as address'), DB::raw('true as invitation'), DB::raw('hidden_from_member_list as carried')])
            ->unionAll($sentRows);

        /** @var array<string, array{invitation: bool, carried: bool}> $existing */
        $existing = [];
        foreach ($invited->get() as $found) {
            if (is_string($found->address ?? null)) {
                $before = $existing[$found->address] ?? ['invitation' => false, 'carried' => false];
                $existing[$found->address] = [
                    'invitation' => $before['invitation'] || (bool) ($found->invitation ?? false),
                    'carried' => $before['carried'] || (bool) ($found->carried ?? false),
                ];
            }
        }

        $set = [];
        $invited = [];
        foreach ($slice as $record) {
            $address = mb_strtolower(trim($record->email));
            if (array_key_exists($address, $existing)) {
                $invited[] = ['record' => $record, ...$existing[$address]];
            } else {
                $set[] = $record;
            }
        }

        return [$set, $invited];
    }

    /**
     * The subquery of the account of the address in this column when it is the owner or a member of the community
     *
     * @param  literal-string  $column
     * @return Closure(QueryBuilder): QueryBuilder
     */
    private static function memberOf(Community $community, string $column): Closure
    {
        return static fn (QueryBuilder $query): QueryBuilder => $query->from('users')
            ->whereRaw('lower(users.email) = lower('.$column.')')
            ->where(static fn (QueryBuilder $member) => $member
                ->where('users.id', $community->owner_id)
                ->orWhereIn('users.id', DB::table('community_members')->where('community_id', $community->id)->select('user_id')));
    }

    /**
     * Count the records skipped for an invitation that is there already or that an earlier import sent, up to the last row
     * of the set that was sent
     *
     * @param  list<array{record: InvitationCsvRecord, invitation: bool, carried: bool}>  $invited
     */
    private static function skipInvited(AudienceImportReport $report, array $invited, ?int $last): void
    {
        foreach ($invited as ['record' => $record, 'invitation' => $invitation, 'carried' => $carried]) {
            if ($last !== null && $record->rowNumber > $last) {
                continue;
            }
            $report->invitedAlready++;
            if ($record->hiddenFromMemberList && $invitation && ! $carried) {
                $report->notCarried++;
            }
        }
    }

    /**
     * Delete the preview of a set that was not confirmed, through the action: the account of the run, else the owner of
     * the community (an account that lost its right cannot). A preview that cannot go is pruned after 24 hours
     */
    private function discard(User $user, Community $community, InvitationImport $import): void
    {
        $fresh = InvitationImport::query()->find($import->id);
        if ($fresh === null || $fresh->state !== KnowiiInvitationImportState::Preview) {
            return;
        }
        $owner = $community->owner;
        foreach ([$user, $owner] as $account) {
            try {
                $this->deletes->delete($account, $fresh);

                return;
            } catch (AuthorizationException|BusinessException) {
                continue;
            }
        }
    }

    /**
     * The row numbers of the valid rows of a preview, in the order of the file
     *
     * @return list<int>
     */
    private static function validRows(InvitationImport $import): array
    {
        /** @var list<int> $rows */
        $rows = $import->rows()->where('outcome', KnowiiInvitationImportOutcome::Valid->value)->orderBy('row_number')->pluck('row_number')->all();

        return $rows;
    }

    /**
     * Count the rows of an import: valid (a dry run) or sent to the queue are invited; a member and a pending invitation
     * are skipped; any other reason is refused
     */
    private static function tally(AudienceImportReport $report, InvitationImport $import): void
    {
        foreach ($import->rows()->orderBy('row_number')->get(['row_number', 'outcome', 'reason', 'detail', 'hidden_from_member_list']) as $row) {
            if ($row->outcome !== KnowiiInvitationImportOutcome::Refused) {
                $report->invited++;
                if ($row->hidden_from_member_list) {
                    $report->hidden++;
                }
            } elseif ($row->reason === KnowiiInvitationImportRefusal::AlreadyMember) {
                $report->alreadyMember++;
            } elseif ($row->reason === KnowiiInvitationImportRefusal::PendingInvitation) {
                // An invitation that came between the read of the set and its checks
                $report->invitedAlready++;
                if ($row->hidden_from_member_list) {
                    $report->notCarried++;
                }
            } elseif ($row->reason !== null) {
                $report->refuse($row->row_number, $row->reason, $row->detail);
            }
        }
    }

    /**
     * One run at a time per community, until the end of the run: a session advisory lock, not one of a transaction
     */
    private static function lockRun(Community $community): bool
    {
        $result = DB::selectOne('select pg_try_advisory_lock(?, ?) as locked', [self::LOCK_RUN, $community->id % 2147483647]);

        return is_object($result) && ($result->locked ?? false) === true;
    }

    /**
     * The words of the check that refuses $count more invitation mails now (the hold, the month, a daily cap), with the
     * time from when they can go (ADR 0061 decision 18). Read in a transaction of its own, for the locks of the caps
     */
    private static function capWords(User $user, Community $community, int $count): string
    {
        try {
            DB::transaction(static fn () => InvitationImportMailChecks::assertCanSend($user, $community, $count));
        } catch (BusinessException $e) {
            return $e->getMessage();
        }

        return 'The daily caps of the invitation emails leave no room now.';
    }
}
