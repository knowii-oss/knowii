<?php

namespace App\Actions\Reports;

use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Reports\WithdrawsReports;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * The reporter withdraws their report while its case is open (#1394, ADR 0081, decision 17 of the reports design). A
 * report of another person, or of another community, is the answer of a report that does not exist (404). A case that is
 * closed keeps its reports (422). The last report of an open case takes the case and its copy with it: a click by mistake
 * leaves no record about another person. The report still counts in the daily limit of the reporter. A case that the
 * operator holds stays whole until its release: the report leaves the list of its reporter and stays with the case, and
 * the release does the rest (HoldModerationCaseCommand).
 *
 * The row of the case is locked: a report of another person at the same moment either joins the case before the withdraw,
 * or opens a new case after it. The people who may decide on the case get a live update of their queue, and their line about
 * the report goes when no report of another person is left (#1480).
 */
class WithdrawReport implements WithdrawsReports
{
    public const string CLOSED_MESSAGE = 'This report is closed. It can no longer be withdrawn.';

    final public function withdraw(User $user, Community $community, Report $report): void
    {
        Log::info('Processing request to withdraw a report', ['community' => $community->cuid]);

        if ($report->community_id !== $community->id || $report->reporter_id !== $user->id) {
            throw (new ModelNotFoundException)->setModel(Report::class, [$report->cuid]);
        }

        // The people who may decide on the case, read before the case can go and before its row is locked. A report never
        // changes them: they follow the author and the space of the item
        $changed = ModerationCasesChanged::forCases($community, ModerationCase::query()->whereKey($report->moderation_case_id)->get());

        DB::transaction(function () use ($user, $report): void {
            $case = ModerationCase::query()->whereKey($report->moderation_case_id)->lockForUpdate()->first();
            $locked = Report::query()->whereKey($report->id)->first();
            if ($case === null || $locked === null) {
                throw (new ModelNotFoundException)->setModel(Report::class, [$report->cuid]);
            }
            if (! $case->isOpen()) {
                throw new BusinessException(self::CLOSED_MESSAGE);
            }
            $locked->setRelation('moderationCase', $case);
            Gate::forUser($user)->authorize('delete', $locked);

            // A held case stays whole until its release: the report leaves the list of its reporter and stays with the case
            if ($case->held_at !== null) {
                $locked->forceFill(['withdrawn_at' => now()])->save();
                app(PrunesNotifications::class)->forModerationCases([$case->id]);

                return;
            }

            $locked->delete();
            app(PrunesNotifications::class)->forModerationCases([$case->id]);
            if (! Report::query()->where('moderation_case_id', $case->id)->exists()) {
                $case->delete();
            }
        }, TeamRemovals::ATTEMPTS);

        Log::info('Report withdrawn', ['community' => $community->cuid]);
        if ($changed !== null) {
            event($changed);
        }
    }
}
