<?php

namespace App\Console\Commands;

use App\Enums\KnowiiFeature;
use App\Support\Features;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansCheck;
use App\Support\Plans\PlansFileRefused;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Checks a file of plans before the instance reads it (#1910, ADR 0090), with the rules of the start: every problem, with its place.
 * Without a file it reads the one of the instance again, so a change is checked before the next start. It changes nothing.
 *
 * It says more than the start: an exemption that ends soon, a community that is not there, and what the communities of a plan would
 * lose. These are warnings.
 *
 * Exit codes: 0 when the file is right, 1 when it has a mistake.
 */
#[Signature('plans:check {file? : The path of the file to check. Without it, the file of this instance}')]
#[Description('Check a file of plans before the instance reads it')]
class CheckPlansCommand extends Command
{
    public function handle(): int
    {
        $given = $this->argument('file');
        $file = is_string($given) && $given !== '' ? $given : Plans::file();
        if ($file === null || ($given === null && ! file_exists($file))) {
            $this->line('This instance has no plans'.($file === null ? '.' : ": {$file} is not there."));

            return self::SUCCESS;
        }

        try {
            $read = Plans::readFile($file);
        } catch (PlansFileRefused $e) {
            $this->error(OutputFormatter::escape('The file has '.(count($e->problems) === 1 ? 'a mistake' : count($e->problems).' mistakes').'. An instance does not start with it.'));
            foreach ($e->problems as $problem) {
                $this->line('- '.OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        }

        $this->line(OutputFormatter::escape('The file is right. Plans: '.implode(', ', array_column($read['plans'], 'name')).'. Packs: '.count($read['packs']).'. Exemptions: '.count($read['exempt']).'.'));
        if (Features::isSwitchedOff(KnowiiFeature::Plans)) {
            $this->warn('- This instance has no plans, because FEATURES_OFF names them. Nothing else reads the file.');
        }
        foreach (PlansCheck::warnings($read) as $warning) {
            $this->warn(OutputFormatter::escape('- '.$warning));
        }

        return self::SUCCESS;
    }
}
