<?php

namespace App\Support\AudienceImports;

use App\Enums\KnowiiInvitationImportRefusal;

/**
 * The result of the import of an audience file (#1396, ADR 0079), counted from the rows of its imports. It holds row
 * numbers, reasons and counts, never an address or a name: the operator holds the file, and the row number points to it.
 */
final class AudienceImportReport
{
    /**
     * The data rows of the file
     */
    public int $rows = 0;

    /**
     * The rows that the column `invite` of the mapping leaves out
     */
    public int $notSelected = 0;

    /**
     * The rows that went to the checks: the selected rows without the later duplicates
     */
    public int $checked = 0;

    /**
     * Invited by this run (a real run), or valid now (a dry run)
     */
    public int $invited = 0;

    /**
     * Dry run: the valid rows that the caps of now leave for a later run
     */
    public int $later = 0;

    /**
     * Of the invited rows (a dry run: of the valid rows), those that carry the choice to be hidden from the member list
     */
    public int $hidden = 0;

    public int $alreadyMember = 0;

    /**
     * The address has an invitation in the community, valid or expired (an earlier run, or a manager), or an earlier
     * import of the community sent it one that a manager cancelled since
     */
    public int $invitedAlready = 0;

    /**
     * Of the rows invited already, those whose row carries the choice to be hidden while an invitation of the address is
     * there that does not carry it, and no earlier import of the community carried it: the choice is not carried
     */
    public int $notCarried = 0;

    /**
     * The run stopped on an error, not on a cap
     */
    public bool $failed = false;

    /**
     * @var list<array{row: int, reason: KnowiiInvitationImportRefusal, detail: string|null}>
     */
    public array $refused = [];

    /**
     * The rows that this run did not reach: a cap stopped it
     */
    public int $left = 0;

    /**
     * The words of the cap that stopped the run, or that the dry run meets
     */
    public ?string $stoppedBy = null;

    /**
     * The cuids of the imports that this run sent: they are in the import log of the community
     *
     * @var list<string>
     */
    public array $imports = [];

    public function __construct(public readonly bool $dryRun) {}

    public function refuse(int $row, KnowiiInvitationImportRefusal $reason, ?string $detail): void
    {
        $this->refused[] = ['row' => $row, 'reason' => $reason, 'detail' => $detail];
    }

    /**
     * The refused rows in the order of the file
     *
     * @return list<array{row: int, reason: KnowiiInvitationImportRefusal, detail: string|null}>
     */
    public function refusedByRow(): array
    {
        $refused = $this->refused;
        usort($refused, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);

        return $refused;
    }
}
