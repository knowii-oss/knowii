<?php

namespace App\Console\Commands;

use App\Contracts\Plans\GivesCommunityPlans;
use App\Enums\KnowiiFeature;
use App\Exceptions\BusinessException;
use App\Support\Features;
use App\Support\InstancePlans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Gives a plan, or an exemption, to a community by hand (#1910, ADR 0090, SELF_HOSTING.md, "Plans"). The owner gets an email with the
 * reason, and the community keeps the act with its date.
 */
#[Signature('plans:give {community? : The short name of the community in its address, or its cuid} {plan? : The key of the plan in the file, or "all" for everything, as an exemption} {--reason= : Why. The owner of the community reads it} {--until= : The last day, as 2027-06-30, in UTC. Without it there is no last day} {--as= : The email address of the administrator who gives it. Without it nobody is named}')]
#[Description('Give a plan to a community by hand, with a reason and an optional last day')]
class GivePlanCommand extends Command
{
    public function handle(GivesCommunityPlans $giver): int
    {
        if (! Features::exists(KnowiiFeature::Plans)) {
            $this->error('This instance has no plans.');

            return self::FAILURE;
        }
        $community = InstancePlans::community((string) $this->argument('community'));
        if ($community === null) {
            $this->error('No community has this short name or this cuid.');

            return self::FAILURE;
        }
        $as = $this->option('as');
        $administrator = is_string($as) ? InstancePlans::administrator($as) : null;
        if ($as !== null && $administrator === null) {
            $this->error('This is not the address of an administrator of the instance. They are the accounts of COMMUNITY_RESERVED_NAMES_OWNERS, with a verified address.');

            return self::FAILURE;
        }

        $input = ['plan' => $this->argument('plan'), 'reason' => $this->option('reason'), 'until' => $this->option('until')];
        try {
            $grant = $administrator === null ? $giver->giveFromTheServer($community, $input) : $giver->give($administrator, $community, $input);
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $problem) {
                $this->error(OutputFormatter::escape($problem));
            }

            return self::FAILURE;
        } catch (BusinessException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(OutputFormatter::escape("{$community->name} got ".InstancePlans::line($grant)));
        $this->line(OutputFormatter::escape('What counts now: '.InstancePlans::inWords($community->refresh()).'.'));
        $this->line(InstancePlans::mail($community));

        return self::SUCCESS;
    }
}
