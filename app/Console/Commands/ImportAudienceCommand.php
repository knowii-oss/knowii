<?php

namespace App\Console\Commands;

use App\Contracts\InvitationImports\ImportsAudiences;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\User;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportRefused;
use App\Support\AudienceImports\AudienceImportReport;
use App\Support\AudienceImports\AudienceMapping;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Invites the people of an audience file, the CSV export of the tool that a community leaves, with a mapping file
 * (#1396, ADR 0079). It invites through the bulk invitations, in the name of a manager of the community, and stops at a
 * daily cap: the same command runs again later and continues. The report holds row numbers and reasons, never an
 * address. See documentation/runbooks/audience-import.md.
 *
 * Exit codes: 0 when every row was handled (or a dry run), 1 when the run is refused or stops on an error, 2 when a cap
 * stopped it and rows are left for a later run.
 */
#[Signature('communities:import-audience
    {community : The slug of the community}
    {file : The path of the audience file (CSV, UTF-8)}
    {--mapping= : The path of the mapping file (JSON)}
    {--as= : The email address of the account that invites: the owner or a manager of the members}
    {--dry-run : Check and count, and change nothing}
    {--force : Do not ask before the invitations go out}')]
#[Description('Invite the people of an audience file to a community, with a mapping file')]
class ImportAudienceCommand extends Command
{
    public const int ROWS_LEFT = 2;

    public function handle(ImportsAudiences $imports): int
    {
        $community = Community::query()->where('slug', $this->argument('community'))->first();
        if ($community === null) {
            $this->error('No community has this slug.');

            return self::FAILURE;
        }
        $as = $this->option('as');
        // The stored address is in lower case: the command finds the account with any casing of the address
        $user = is_string($as) && $as !== '' ? User::query()->where('email', mb_strtolower($as))->first() : null;
        if ($user === null) {
            $this->error('No account has this email address.');

            return self::FAILURE;
        }
        $mappingPath = $this->option('mapping');
        if (! is_string($mappingPath) || $mappingPath === '') {
            $this->error('Give the mapping file with --mapping.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');

        try {
            $mapping = AudienceMapping::read($mappingPath);
            // Only the cells of the columns that the mapping reads stay in memory
            $file = AudienceFile::read((string) $this->argument('file'), $mapping->columnNames());
            if (! $dryRun && ! $this->option('force')) {
                $planned = $mapping->records($file, $community);
                if (! $this->confirm('Invite up to '.count($planned['records']).' people to this community now?')) {
                    $this->line('Nothing was changed.');

                    return self::SUCCESS;
                }
            }
            $report = $imports->import($user, $community, $file, $mapping, $dryRun);
        } catch (AudienceImportRefused $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));
            foreach ($e->problems as $problem) {
                $this->line('- '.OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        } catch (AuthorizationException) {
            $this->error('This account cannot invite people to this community. Use the owner or a manager of the members.');

            return self::FAILURE;
        } catch (BusinessException $e) {
            $this->error(OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        $this->print($report);

        return match (true) {
            $report->failed => self::FAILURE,
            ! $report->dryRun && $report->left > 0 => self::ROWS_LEFT,
            default => self::SUCCESS,
        };
    }

    private function print(AudienceImportReport $report): void
    {
        if ($report->dryRun) {
            $this->line('Dry run: nothing was changed.');
        }
        $this->line('Rows of the file: '.$report->rows);
        $this->line('Not selected by the mapping: '.$report->notSelected);
        if ($report->dryRun) {
            $this->line('Can be invited now: '.$report->invited);
            $this->line('Can be invited on a later run: '.$report->later);
        } else {
            $this->line('Invited: '.$report->invited);
        }
        $this->line('With the choice to be hidden: '.$report->hidden);
        $this->line('Skipped, a member already: '.$report->alreadyMember);
        $this->line('Skipped, invited already: '.$report->invitedAlready);
        $this->line('The choice to be hidden not carried, another invitation is there: '.$report->notCarried);
        $this->line('Refused: '.count($report->refused));
        foreach ($report->refusedByRow() as $row) {
            $this->line(OutputFormatter::escape('  Row '.$row['row'].': '.$row['reason']->value.': '.$row['reason']->text($row['detail'])));
        }

        if ($report->dryRun) {
            if ($report->stoppedBy !== null) {
                $this->line('The caps of now: '.OutputFormatter::escape($report->stoppedBy));
            }

            return;
        }
        $this->line('Left for a later run: '.$report->left);
        if ($report->imports !== []) {
            $this->line('Imports in the log of the community: '.implode(', ', $report->imports));
        }
        if ($report->stoppedBy !== null) {
            $this->warn('Stopped: '.OutputFormatter::escape($report->stoppedBy));
            $this->line($report->failed
                ? 'Fix the cause, then run the same command again: the people who are invited already are skipped.'
                : 'Run the same command again later: the people who are invited already are skipped.');
        }
    }
}
