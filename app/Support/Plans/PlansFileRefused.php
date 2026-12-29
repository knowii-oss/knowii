<?php

namespace App\Support\Plans;

use InvalidArgumentException;

/**
 * The file of the plans has a mistake (#1910, ADR 0090). It holds every problem, so that the operator repairs them all at once. In
 * config/plans.php it stops the start of the instance.
 */
final class PlansFileRefused extends InvalidArgumentException
{
    /**
     * @param  non-empty-list<string>  $problems
     */
    public function __construct(string $file, public readonly array $problems)
    {
        parent::__construct("PLANS_FILE ({$file}) has ".(count($problems) === 1 ? 'a mistake' : count($problems).' mistakes').":\n- ".implode("\n- ", $problems)."\nSee SELF_HOSTING.md, section \"Plans\".");
    }
}
