<?php

namespace App\Console\Commands;

use App\Enums\KnowiiFeature;
use App\Support\Features;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansCheck;
use App\Support\Plans\PlansFileRefused;
use App\Support\Plans\PlansPreview;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Checks a file of plans before the instance reads it (#1910, ADR 0090), with the rules of the start: every problem, with its place.
 * Without a file it reads the one of the instance again, so a change is checked before the next start. It changes nothing.
 *
 * It says more than the start: an exemption that ends soon, a community that is not there, and what the communities of a plan would
 * lose. These are warnings. Then it names the communities for which the file closes something, so that the operator writes to their
 * owners first (PlansPreview).
 *
 * Exit codes: 0 when the file is right, 1 when it has a mistake or, with the plans on, lacks a plan that
 * communities have.
 */
#[Signature('plans:check {file? : The path of the file to check. Without it, the file of this instance} {--all : Print the name of every community in the list, and not only the first 50}')]
#[Description('Check a file of plans before the instance reads it')]
class CheckPlansCommand extends Command
{
    public function handle(): int
    {
        $given = $this->argument('file');
        $file = is_string($given) && $given !== '' ? $given : Plans::file();
        if ($file !== null && $given === null && Plans::exist() && ! file_exists($file)) {
            $this->error(OutputFormatter::escape("The file of this instance is gone: {$file}. With PLANS_FILE, the next start stops. Without it, the instance has no plans from the next start."));

            return self::FAILURE;
        }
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
        $isOff = Features::isSwitchedOff(KnowiiFeature::Plans);
        if ($isOff) {
            $this->warn('- This instance has no plans, because FEATURES_OFF names them. The start still reads the file, so a mistake in it still stops the start.');
        }
        $warnings = PlansCheck::warnings($read, withPlans: ! $isOff);
        foreach ($warnings as $warning) {
            $this->warn(OutputFormatter::escape('- '.$warning));
        }

        if ($this->isMissingAPlan(array_column($read['plans'], 'key'))) {
            // The instance does not start with this file, so it gives nobody anything
            return self::FAILURE;
        }
        try {
            // While the plans are off, nobody needs the plan that is not there. Turned on with this file, they do
            $missing = $isOff ? PlansCheck::missing(array_column($read['plans'], 'key')) : [];
            foreach ($missing as $problem) {
                $this->warn(OutputFormatter::escape('- '.$problem.'. With the plans on, `plans:settle` refuses the file without it.'));
            }
            foreach ($missing === [] ? PlansPreview::lines($read, (bool) $this->option('all')) : [] as $line) {
                $this->line(OutputFormatter::escape($line));
            }
        } catch (QueryException) {
            // An operator never reads "The file is right" alone when nobody looked at the communities
            if (! in_array(PlansCheck::NOT_COMPARED, $warnings, true)) {
                $this->warn('- '.PlansCheck::NOT_COMPARED);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Whether communities need a plan that the file does not have. While the plans are off this is no mistake (handle()
     * says it as a warning), and without a database nobody knows it
     *
     * @param  list<string>  $keys
     */
    private function isMissingAPlan(array $keys): bool
    {
        if (Features::isSwitchedOff(KnowiiFeature::Plans)) {
            return false;
        }
        try {
            $missing = PlansCheck::missing($keys);
        } catch (QueryException) {
            return false;
        }
        foreach ($missing as $problem) {
            $this->error(OutputFormatter::escape($problem.'. `plans:settle` refuses the file without it, and with Docker the instance does not start.'));
        }

        return $missing !== [];
    }
}
