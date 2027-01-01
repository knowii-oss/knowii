<?php

namespace App\Console\Commands;

use App\Exceptions\BusinessException;
use App\Support\Removals\ApplyRemovals;
use App\Support\ServerUser;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * What people deleted or took out stays so after a restore (#1941, ADR 0104, point 14). The image runs it at each start, after the migrations and
 * before the site opens. Without Docker, it is a step of a restore and of an update (SELF_HOSTING.md).
 *
 * The exit code is 1 only when a replay that must be offline can be online: then the site does not open.
 */
#[Signature('removals:apply')]
#[Description('Delete and take out again what people deleted or took out, after an older database came back')]
class ApplyRemovalsCommand extends Command
{
    public function handle(): int
    {
        try {
            ServerUser::refuseRoot();
        } catch (BusinessException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        ['done' => $done, 'failed' => $failed, 'broken' => $broken, 'isSafe' => $isSafe] = ApplyRemovals::run();
        if ($done + $failed > 0) {
            $this->line("Removals of before the restore: {$done} done again, {$failed} failed.");
        }
        if ($broken > 0) {
            $this->error("Files of the list that cannot be read: {$broken}. Nothing was done for them. Look at them with: php artisan app:health --only=removals");
        }
        if ($failed > 0) {
            $this->error('The log has the reason. An account that was deleted can still be there. Repair it, and run this command again.');
        }
        if (! $isSafe) {
            $this->error('A replay that must be offline can be online, so the site must not open.');
        }

        return $isSafe ? self::SUCCESS : self::FAILURE;
    }
}
