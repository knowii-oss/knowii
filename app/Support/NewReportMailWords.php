<?php

namespace App\Support;

use App\Enums\KnowiiReportItemKind;
use App\Models\Community;
use App\Models\ModerationCase;
use App\Models\Notification;
use Illuminate\Support\Collection;

/**
 * The words of the email about new reports (#1480, ADR 0081), in one place: another language changes this file. The headline of
 * a report is its line in the application (ModerationMessages::ofNewReport()). The email never says who reported, who wrote the
 * item, its title or its text. Every name is one clean line, and the views escape them.
 */
final class NewReportMailWords
{
    public const string BUTTON = 'Open the report';

    /**
     * The footer: this email has no stop link of its own
     */
    public const string STOP_NOTE = 'This email has no switch of its own. The pause of your emails and the stop of the emails of one community, in your email settings, apply to it.';

    /**
     * The name of the button. With several reports, each one has the name of its report: a list of the links tells them apart
     */
    public static function button(string $headline, int $count): string
    {
        return $count === 1 ? self::BUTTON : 'Open the '.lcfirst($headline);
    }

    public static function headline(Notification $line, ModerationCase $case): string
    {
        return MailText::subject(ModerationMessages::ofNewReport($case, $line->reportReasons));
    }

    /**
     * What was reported, and where: "A comment in Notes"
     */
    public static function place(KnowiiReportItemKind $kind, Community $community): string
    {
        return ucfirst($kind->withArticle()).' in '.self::name($community);
    }

    /**
     * The headline of one report, "3 reports in Notes", or "3 reports" for several communities
     *
     * @param  list<string>  $headlines
     * @param  Collection<int, Community>  $communities
     */
    public static function subject(array $headlines, Collection $communities): string
    {
        if (count($headlines) === 1) {
            return $headlines[0];
        }
        $community = $communities->count() === 1 ? $communities->first() : null;

        return count($headlines).' reports'.($community === null ? '' : ' in '.self::name($community));
    }

    /**
     * The community, or the instance for several ones. Never a person
     *
     * @param  Collection<int, Community>  $communities
     */
    public static function sender(Collection $communities): string
    {
        $community = $communities->count() === 1 ? $communities->first() : null;

        return $community === null ? MailText::subject(config()->string('app.name')) : self::name($community);
    }

    /**
     * "You got this email because you moderate Notes and Garden."
     *
     * @param  Collection<int, Community>  $communities
     */
    public static function reason(Collection $communities): string
    {
        return 'You got this email because you moderate '.$communities->map(self::name(...))->join(', ', ' and ').'.';
    }

    /**
     * The reports of a community that are not in the email, with the link to its queue
     */
    public static function more(int $count, Community $community): string
    {
        return 'and '.$count.' more '.($count === 1 ? 'report' : 'reports').' in '.self::name($community);
    }

    private static function name(Community $community): string
    {
        return MailText::subject($community->name);
    }
}
