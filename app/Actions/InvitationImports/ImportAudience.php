<?php

namespace App\Actions\InvitationImports;

use App\Constants;
use App\Contracts\InvitationImports\ConfirmsInvitationImports;
use App\Contracts\InvitationImports\CreatesInvitationImports;
use App\Contracts\InvitationImports\DeletesInvitationImports;
use App\Contracts\InvitationImports\ImportsAudiences;
use App\Enums\KnowiiInvitationImportOutcome;
use App\Enums\KnowiiInvitationImportRefusal;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\InvitationImport;
use App\Models\User;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportRefused;
use App\Support\AudienceImports\AudienceImportReport;
use App\Support\AudienceImports\AudienceMapping;
use App\Support\InvitationImports\InvitationCsvRecord;
use App\Support\InvitationImports\InvitationImportMailChecks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class ImportAudience implements ImportsAudiences
{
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
     *    (AudienceMapping::records()): any problem refuses the run before anything changes.
     * 2. Before each confirm, the room of the caps (InvitationImportMailChecks::room()). A set with more valid rows than
     *    the room is made again with the records up to the last valid row that fits. A set with no valid row is not
     *    sent: its preview is deleted, and the run goes on. A set with valid rows and no room stops the run, as a confirm
     *    that a cap refuses: the preview is deleted, and the report holds the words of the cap and the rows left. A
     *    second run continues: the rows of the first one have a pending invitation and are skipped.
     * 3. A dry run makes every preview in a transaction that it rolls back, and counts what the caps of now let go.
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

        if ($dryRun) {
            $this->dryRun($user, $community, $plan['records'], $report);
        } else {
            $this->run($user, $community, $plan['records'], $report);
        }

        Log::info('Audience import run', [
            'community' => $community->cuid,
            'user' => $user->cuid,
            'dry_run' => $dryRun,
            'imports' => $report->imports,
            'invited' => $report->invited,
            'refused' => count($report->refused),
            'left' => $report->left,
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
            $set = array_slice($records, $at, Constants::MAX_INVITATION_IMPORT_ROWS);
            $import = $this->creates->create($user, $community, $set, []);
            $valid = self::validRows($import);

            if ($valid === []) {
                self::tally($report, $import);
                $this->deletes->delete($user, $import);
                $at += count($set);

                continue;
            }

            $room = InvitationImportMailChecks::room($user, $community);
            if ($room < 1) {
                $this->deletes->delete($user, $import);
                $report->stoppedBy = self::capWords($user, $community, 1);
                break;
            }
            if (count($valid) > $room) {
                // The records up to the last valid row that fits, in the order of the file
                $last = $valid[$room - 1];
                $set = array_values(array_filter($set, static fn (InvitationCsvRecord $record): bool => $record->rowNumber <= $last));
                $import = $this->creates->create($user, $community, $set, []);
            }

            try {
                $import = $this->confirms->confirm($user, $import);
            } catch (BusinessException $e) {
                // A cap that another request filled meanwhile: the confirm changed nothing
                $this->deletes->delete($user, $import);
                $report->stoppedBy = $e->getMessage();
                break;
            }
            self::tally($report, $import);
            $report->imports[] = $import->cuid;
            $at += count($set);
        }
        $report->left = $count - $at;
    }

    /**
     * Every set checked as a preview in a transaction that is rolled back: no preview, no invitation, no mail stays
     *
     * @param  list<InvitationCsvRecord>  $records
     */
    private function dryRun(User $user, Community $community, array $records, AudienceImportReport $report): void
    {
        DB::beginTransaction();
        try {
            foreach (array_chunk($records, Constants::MAX_INVITATION_IMPORT_ROWS) as $set) {
                self::tally($report, $this->creates->create($user, $community, $set, []));
            }
            $valid = $report->invited;
            $report->invited = min($valid, InvitationImportMailChecks::room($user, $community));
            $report->later = $valid - $report->invited;
            if ($report->later > 0) {
                $report->stoppedBy = self::capWords($user, $community, $valid);
            }
        } finally {
            DB::rollBack();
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
        foreach ($import->rows()->orderBy('row_number')->get(['row_number', 'outcome', 'reason', 'detail']) as $row) {
            if ($row->outcome !== KnowiiInvitationImportOutcome::Refused) {
                $report->invited++;
            } elseif ($row->reason === KnowiiInvitationImportRefusal::AlreadyMember) {
                $report->alreadyMember++;
            } elseif ($row->reason === KnowiiInvitationImportRefusal::PendingInvitation) {
                $report->invitedAlready++;
            } elseif ($row->reason !== null) {
                $report->refuse($row->row_number, $row->reason, $row->detail);
            }
        }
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
