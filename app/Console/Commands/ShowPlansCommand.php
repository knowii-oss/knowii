<?php

namespace App\Console\Commands;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Support\ByteSizes;
use App\Support\CommunityUse;
use App\Support\Features;
use App\Support\InstancePlans;
use App\Support\Plans\Plans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * What an operator reads about the plans (#1910, ADR 0090): each community that has more than the first plan, or one community with what
 * it can use, how much it uses and every plan that was given to it by hand. It changes nothing.
 */
#[Signature('plans:show {community? : The short name of the community in its address, or its cuid. Without it, each community that has more than the first plan}')]
#[Description('Show which plan the communities have, or one community with its use and its history')]
class ShowPlansCommand extends Command
{
    private const int CHUNK = 200;

    public function handle(): int
    {
        $hasPlans = Features::exists(KnowiiFeature::Plans);
        if (! $hasPlans) {
            $this->line('This instance has no plans.');
        }
        $name = $this->argument('community');
        if (! is_string($name)) {
            return $hasPlans ? $this->all() : self::SUCCESS;
        }
        $community = InstancePlans::community($name);
        if ($community === null) {
            $this->error('No community has this short name or this cuid.');

            return self::FAILURE;
        }

        // Without plans too: an operator who writes the first file needs the cuid for an exemption
        $this->write("{$community->name}, {$community->slug} ({$community->cuid})");

        return $hasPlans ? $this->one($community) : self::SUCCESS;
    }

    private function all(): int
    {
        $first = Plans::first()->key;
        $others = 0;
        $communities = Community::query()->where('visibility', '!=', KnowiiCommunityVisibility::Personal)
            ->where(static fn (Builder $more) => $more->whereNull('plan_key')->orWhere('plan_key', '!=', $first)->orWhereNotNull('kept_plan_key'));
        foreach ($communities->lazyById(self::CHUNK) as $community) {
            $others++;
            $this->write("{$community->slug} ({$community->cuid}): ".InstancePlans::inWords($community));
        }
        $this->write(($others === 0 ? 'Every community has' : 'Every other community has').' '.InstancePlans::name($first).'.');

        return self::SUCCESS;
    }

    private function one(Community $community): int
    {
        $this->write('What counts now: '.InstancePlans::inWords($community));
        $exemption = Plans::exemptionOf($community);
        if ($exemption !== null) {
            $this->write('Exempt in the file'.($exemption['until'] === null ? '' : " to {$exemption['until']}").": \"{$exemption['reason']}\"");
        }

        $features = array_filter(KnowiiFeature::cases(), static fn (KnowiiFeature $feature): bool => $feature->canBeInAPlan() && Features::allows($community, $feature));
        $this->write('Features: '.($features === [] ? 'none that a plan holds' : implode(', ', array_column($features, 'value'))));
        $this->write('Can be private or by invitation: '.(Features::canBePrivate($community) ? 'yes' : 'no'));
        $use = CommunityUse::of($community);
        foreach (KnowiiLimit::cases() as $limit) {
            $most = Features::limit($community, $limit);
            $number = static fn (int $value): string => $limit === KnowiiLimit::Storage ? ByteSizes::limitInWords($value) : (string) $value;
            $this->write(ucfirst($limit->value).': '.$number($use[$limit->value]).($most === null ? ', no limit' : ' of '.$number($most)));
        }

        $grants = CommunityPlanGrant::query()->where('community_id', $community->id)->with(['givenBy', 'endedBy'])->orderByDesc('id')->get();
        $this->write($grants->isEmpty() ? 'No plan was given by hand.' : 'Given by hand, the last one first:');
        foreach ($grants as $grant) {
            $this->write('- '.InstancePlans::line($grant));
        }

        return self::SUCCESS;
    }

    private function write(string $line): void
    {
        $this->line(OutputFormatter::escape($line));
    }
}
