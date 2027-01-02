<?php

namespace App\Support;

use App\Constants;
use App\Models\Cohort;
use App\Models\User;

/**
 * "Who sees what you do": the text that a person reads before they enter a cohort (#2063, ADR 0108). The number of the text is stored with the
 * yes, so each number keeps its words for ever. Other words, or a host who reads more, are a new number: the people who are in the cohort
 * then said yes to the older one only.
 *
 * WARNING: aligned with the privacy policy, and with its template
 */
final class CohortNotice
{
    public const int VERSION = 1;

    public const string TITLE = 'Who sees what you do';

    /**
     * The text of a number: each line starts with its subject
     *
     * @return list<array{subject: string, text: string}>
     */
    public static function lines(int $version): array
    {
        // A text stays here as long as a row can have its number
        return match ($version) {
            1 => [
                ['subject' => 'The hosts of this cohort', 'text' => 'see which steps of this program you did, also before today. No other member sees them.'],
                ['subject' => 'They do not see', 'text' => 'when you did a step, your quizzes, the pages that you open, or anything from other programs.'],
                ['subject' => 'The people of this cohort', 'text' => 'and the people who manage the programs of this community see your name, your username and your picture, and that you are in it, also after its last day.'],
                ['subject' => 'The hosts stop seeing your steps', 'text' => 'when you leave the cohort, when a host takes you out, and '.Constants::COHORT_DAYS_AFTER_THE_END.' days after its last day.'],
                ['subject' => 'When you leave', 'text' => 'you are not in the list of its people any more. Until '.Constants::COHORT_DAYS_AFTER_THE_END.' days after its last day, the hosts still see that you left or that a host took you out, and on which day.'],
                ['subject' => 'The hosts and the days', 'text' => 'can change later. The page of the cohort always shows the ones of now.'],
            ],
            default => [],
        };
    }

    /**
     * What the person read, in one word: the text, the hosts that it speaks of, and the days. The yes sends it back, so a yes is always about the
     * hosts and the days of now. The title, the places and the entry change nothing of it
     */
    public static function key(Cohort $cohort): string
    {
        $hosts = $cohort->hosts->map(static fn (User $host): string => $host->cuid)->sort()->implode(',');

        return self::VERSION.'-'.substr(hash('sha256', implode('|', [$cohort->cuid, $hosts, $cohort->starts_on->toDateString(), $cohort->ends_on->toDateString(), $cohort->time_zone])), 0, 32);
    }
}
