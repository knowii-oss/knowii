<?php

namespace App\Console\Commands;

use App\Contracts\Plans\EndsCommunityPlans;
use App\Enums\KnowiiFeature;
use App\Exceptions\BusinessException;
use App\Models\CommunityPlanGrant;
use App\Support\Features;
use App\Support\InstancePlans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Ends a plan, or an exemption, that was given by hand (#1910, ADR 0090, SELF_HOSTING.md, "Plans"). The owner gets an email with the
 * reason. What the community could do until now is kept for it.
 */
#[Signature('plans:end {grant? : The id that plans:show prints for this plan} {--reason= : Why. The owner of the community reads it} {--as= : The email address of the administrator who ends it. Without it nobody is named}')]
#[Description('End a plan that was given to a community by hand, with a reason')]
class EndPlanCommand extends Command
{
    public function handle(EndsCommunityPlans $ender): int
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            $this->error('This instance has no plans.');

            return self::FAILURE;
        }
        $grant = CommunityPlanGrant::query()->where('cuid', (string) $this->argument('grant'))->first();
        if ($grant === null) {
            $this->error('No plan that was given by hand has this id. `plans:show <community>` prints them.');

            return self::FAILURE;
        }
        $as = $this->option('as');
        $administrator = is_string($as) ? InstancePlans::administrator($as) : null;
        if ($as !== null && $administrator === null) {
            $this->error('This is not the address of an administrator of the instance. They are the accounts of COMMUNITY_RESERVED_NAMES_OWNERS, with a verified address.');

            return self::FAILURE;
        }

        $input = ['reason' => $this->option('reason')];
        try {
            $ended = $administrator === null ? $ender->endFromTheServer($grant, $input) : $ender->end($administrator, $grant, $input);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $problem) {
                $this->error(OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        } catch (BusinessException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $community = $ended->community->refresh();
        $this->line(OutputFormatter::escape("{$community->name}: ".InstancePlans::line($ended)));
        $this->line(OutputFormatter::escape('What counts now: '.InstancePlans::inWords($community).'.'));
        $this->line(InstancePlans::mail($community));

        return self::SUCCESS;
    }
}
