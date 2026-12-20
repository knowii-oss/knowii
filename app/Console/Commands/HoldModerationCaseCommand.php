<?php

namespace App\Console\Commands;

use App\Models\ModerationCase;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The operator holds a moderation case while a complaint or a request of an authority about it is open, and releases it
 * after (#1394, section 4.1 point 4 of the reports design, ADR 0081). `retention:prune` keeps a held case: it neither
 * closes an open one nor deletes a closed one. A hold keeps the time of its start. The log line names the case only.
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
            $case->forceFill(['held_at' => null])->save();
            Log::info('Moderation case released', ['case' => $case->cuid]);
            $this->line('Released: the retention applies to the case again.');

            return self::SUCCESS;
        }

        if ($case->held_at === null) {
            $case->forceFill(['held_at' => now()])->save();
        }
        Log::info('Moderation case held', ['case' => $case->cuid]);
        $this->line('Held: retention:prune keeps the case until you release it (--release).');

        return self::SUCCESS;
    }
}
