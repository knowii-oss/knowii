<?php

namespace App\Support;

use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The words of the email about the end of an access (#1452, design 4.4), in one place: another language changes this file. It
 * says the group, the end, what stays and whom to ask. Every name is one clean line, and the views escape them.
 */
final class AccessEndMailWords
{
    public const string BUTTON = 'See your access';

    /**
     * The footer: this email has no stop link of its own
     */
    public const string STOP_NOTE = NewReportMailWords::STOP_NOTE;

    /**
     * "Your access to Club ends on 3 January 2027", with the time when the end is not the end of a day for the reader
     */
    public static function headline(AccessGroupGrant $grant, User $reader): string
    {
        return MailText::subject('Your access to '.MailText::subject($grant->accessGroup->name).' ends on '.AccessLength::inWords(self::end($grant), NotificationMailChoices::zoneOf($reader), withYear: true));
    }

    /**
     * How long they have it, and what stays
     */
    public static function details(AccessGroupGrant $grant, User $reader): string
    {
        $until = AccessLength::isEndOfDay(self::end($grant), NotificationMailChoices::zoneOf($reader)) ? 'the end of that day' : 'that time';

        return 'You have '.MailText::subject($grant->accessGroup->name).' until '.$until.'. What you wrote and what you did stays.';
    }

    public static function ask(Community $community): string
    {
        return 'Do you want to stay? Ask the team of '.self::name($community).'.';
    }

    /**
     * The name of the button. With several groups, each one names its community
     */
    public static function button(Community $community, int $count): string
    {
        return $count === 1 ? self::BUTTON : 'See your access in '.self::name($community);
    }

    /**
     * @param  list<string>  $headlines
     */
    public static function subject(array $headlines): string
    {
        return count($headlines) === 1 ? $headlines[0] : 'Your access to '.count($headlines).' groups ends soon';
    }

    /**
     * The community, or the instance for several ones
     *
     * @param  Collection<int, Community>  $communities
     */
    public static function sender(Collection $communities): string
    {
        return NewReportMailWords::sender($communities);
    }

    /**
     * "You got this email because you have an access to The Note Garden that ends."
     *
     * @param  Collection<int, Community>  $communities
     */
    public static function reason(Collection $communities): string
    {
        return 'You got this email because you have an access to '.$communities->map(self::name(...))->join(', ', ' and ').' that ends.';
    }

    private static function end(AccessGroupGrant $grant): CarbonInterface
    {
        return $grant->ends_at ?? throw new LogicException('A reminder is about an end');
    }

    private static function name(Community $community): string
    {
        return MailText::subject($community->name);
    }
}
