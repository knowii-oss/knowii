<?php

namespace App\Console\Commands;

use App\Enums\KnowiiFeature;
use App\Support\CommunityPlan;
use App\Support\Features;
use App\Support\Plans\Plans;
use App\Support\Plans\PlansCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Gives each community the plan of its reasons (#1910, ADR 0090): at the start of the instance, after the migrations, because the file
 * of the plans can be another one, and each night, because a last day can be over. A second run changes nothing.
 *
 * A file without a plan that a community needs stops it before the first change, and the start of the instance with it.
 */
#[Signature('plans:settle')]
#[Description('Give each community the plan of today')]
class SettlePlansCommand extends Command
{
    public function handle(): int
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            $this->line('This instance has no plans.');

            return self::SUCCESS;
        }

        $missing = PlansCheck::missing(PlansCheck::keysOf(Plans::all()));
        if ($missing !== []) {
            $this->error('The file of the plans does not have a plan that communities need. Nothing changed.');
            foreach ($missing as $problem) {
                $this->line('- '.OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        }

        $result = CommunityPlan::settleAll();
        PlansCheck::recordRun();
        $this->line("Communities: {$result['communities']}. Their plan changed: {$result['changed']}.");

        return self::SUCCESS;
    }
}
