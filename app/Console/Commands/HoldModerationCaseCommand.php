<?php

namespace App\Console\Commands;

use App\Events\ModerationCases\ModerationCasesChanged;
use App\Models\ModerationCase;
use App\Models\Report;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The operator holds a moderation case while a complaint or a request of an authority about it is open, and releases it
 * after (#1394, section 4.1 point 4 of the reports design, ADR 0081). A held case stays whole until its release:
 * `retention:prune` neither closes an open one nor deletes a closed one, a withdrawn report stays with it, and the deletion
 * of the account of a reporter keeps the text of the report. The release does what the withdraw and the deletion do: it
 * deletes the withdrawn reports, the case when it is open and no report is left, and the texts of the reports whose
 * reporter deleted their account. A hold keeps the time of its start. The log lines name the case only.
 */
#[Signature('moderation-cases:hold {case : The cuid of the moderation case} {--release : Release the case: the retention applies again}')]
#[Description('Hold a moderation case while a complaint or a request of an authority is open, or release it')]
class HoldModerationCaseCommand extends Command
{
    public function handle(): int
    {
        $cuid = (string) $this->argument('case');
        $case = ModerationCase::query()->where('cuid', $cuid)->first();
        if ($case === null) {
            $this->error('No moderation case has this cuid.');

            return self::FAILURE;
        }

        if ($this->option('release')) {
            $this->release($case);

            return self::SUCCESS;
        }

        // The row of the case is locked, as a withdraw locks it: a withdraw sees the hold or comes before it
        DB::transaction(static function () use ($case): void {
            $locked = ModerationCase::query()->whereKey($case->id)->lockForUpdate()->first();
            if ($locked !== null && $locked->held_at === null) {
                $locked->forceFill(['held_at' => now()])->save();
            }
        });
        Log::info('Moderation case held', ['case' => $case->cuid]);
        $this->line('Held: the case stays whole until you release it (--release).');

        return self::SUCCESS;
    }

    private function release(ModerationCase $case): void
    {
        // The people who may decide on the case, read before it can go
        $changed = ModerationCasesChanged::forCases($case->community, [$case]);

        $deleted = DB::transaction(static function () use ($case): bool {
            $locked = ModerationCase::query()->whereKey($case->id)->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }
            $locked->forceFill(['held_at' => null])->save();

            Report::withoutGlobalScope(Report::NOT_WITHDRAWN)->where('moderation_case_id', $locked->id)->whereNotNull('withdrawn_at')->delete();
            Report::query()->where('moderation_case_id', $locked->id)->whereNull('reporter_id')->update(['text' => null]);
            if ($locked->isOpen() && ! Report::query()->where('moderation_case_id', $locked->id)->exists()) {
                $locked->delete();

                return true;
            }

            return false;
        });

        Log::info('Moderation case released', ['case' => $case->cuid]);
        if ($deleted) {
            Log::info('Moderation case deleted with its last report', ['case' => $case->cuid]);
            if ($changed !== null) {
                event($changed);
            }
        }
        $this->line($deleted ? 'Released: no report was left, so the case is deleted.' : 'Released: the retention applies to the case again.');
    }
}
