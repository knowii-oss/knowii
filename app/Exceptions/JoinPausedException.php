<?php

namespace App\Exceptions;

use App\Models\Community;
use App\Models\User;
use App\Support\AccessLength;
use App\Support\NotificationMailChoices;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * Nobody new can join the community by themselves for some days (#1910, ADR 0044, "Who can join", point 8). The answer says until when, and
 * nothing more. It is a normal answer, so the log has no error for it.
 */
final class JoinPausedException extends BusinessException implements ShouldntReport
{
    /**
     * The value of `metadata.reason`. WARNING: aligned with JOINS_PAUSED_REASON (constants.ts)
     */
    public const string REASON = 'joins_paused';

    public function __construct(Community $community, User $person, CarbonInterface $until)
    {
        $end = AccessLength::inWords($until, NotificationMailChoices::zoneOf($person), true);

        // The name of a community can have another direction than the sentence
        parent::__construct("Nobody new can join \u{2068}{$community->name}\u{2069} until {$end}.", metadata: [
            'reason' => self::REASON,
            'until' => $until->toIso8601ZuluString(),
        ]);
    }
}
