<?php

namespace App\Support;

use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModerationSource;
use App\Enums\KnowiiReportItemKind;
use App\Models\ModerationCase;
use App\Models\User;
use Carbon\Carbon;
use DateTimeZone;

/**
 * The words of the statement of reasons that the author of an item reads (#1394, section 11.3 of the reports design): the
 * one source of these words, for the page "Your reports", the API and the email of the decision (#1480). They are built when
 * they are read, from a decision that acts on the person (ModerationCase::scopeDecisionsAbout()).
 *
 * The statement never says that something was removed when it was kept: a decision removes the content, or the member, or
 * both, and each sentence follows what this decision removed. It never names who reported or who decided. The note of the
 * team and the copy of the content are fields next to it.
 */
final class ModerationStatement
{
    /**
     * The first words of an item without a title, in the first sentence
     */
    private const int FIRST_WORDS_LENGTH = 60;

    /**
     * Who decides, for the author and for a reporter (App\Support\ReportResultText)
     */
    public const string DECIDED_BY_A_PERSON = 'A person of the team decided. No automated tool was used.';

    /**
     * @param  bool  $withText  Whether the reader gets the text of the item (DirectMessageWindow::textReaches()): without
     *                          it, the first sentence quotes nothing
     * @return array{decision: string, about: ?string, rule: ?string, origin: string, effect: string, contest: string}
     */
    public static function of(ModerationCase $case, ?User $reader, bool $withText): array
    {
        $contentRemoved = $case->content_action?->removes() === true;
        $memberRemoved = $case->member_removed;

        return [
            'decision' => self::decision($case, $reader, $withText, $contentRemoved, $memberRemoved),
            'about' => $contentRemoved ? null : self::about($case),
            'rule' => $case->ground !== null ? 'It breaks: '.($case->ground === KnowiiModerationGround::CommunityRules ? lcfirst($case->ground->label()) : $case->ground->label()).'. '.$case->ground->explanation() : null,
            'origin' => ($case->source === KnowiiModerationSource::Team ? 'The team found it.' : 'This started with a report of a member.')
                .' '.self::DECIDED_BY_A_PERSON,
            'effect' => implode(' ', array_filter([
                $contentRemoved ? 'Your '.$case->item_kind->label().' is removed everywhere on the platform, for good.' : null,
                $memberRemoved ? 'The removal stops you from joining the community again by yourself, until the team lets you back.' : null,
            ])),
            'contest' => self::contest($contentRemoved && $withText && $case->copyHasWords(), $memberRemoved),
        ];
    }

    private static function decision(ModerationCase $case, ?User $reader, bool $withText, bool $contentRemoved, bool $memberRemoved): string
    {
        $community = $case->community->name;
        $quote = self::quote($case, $withText);
        $what = implode(' and ', array_filter([
            $contentRemoved ? 'removed your '.$case->item_kind->label().($quote !== null ? ' "'.$quote.'"' : '') : null,
            $memberRemoved ? 'removed you from '.$community : null,
        ]));
        $date = $case->decided_at === null ? '' : self::dateFor($case->decided_at, $reader);

        return "On {$date}, the team of {$community} {$what}.";
    }

    /**
     * Which content a removal of the member only is about: the first sentence names it when the content was removed too. A
     * removal of a member outside the queue is about the profile or about what they wrote: its note, which is required, says it
     */
    private static function about(ModerationCase $case): string
    {
        if ($case->item_kind === KnowiiReportItemKind::Profile && $case->source === KnowiiModerationSource::Team) {
            return 'The decision is about your profile or about what you wrote in the community. The note of the team says more.';
        }

        return 'The decision is about your '.$case->item_kind->label().'.'
            .(trim($case->content_title.$case->content_copy) !== '' ? ' You find its copy in "Your reports".' : '');
    }

    /**
     * A date in the time zone of the reader: "December 25, 2026"
     */
    public static function dateFor(Carbon $date, ?User $reader): string
    {
        return $date->copy()->setTimezone(new DateTimeZone($reader?->timeZone() ?? 'UTC'))->format('F j, Y');
    }

    /**
     * How to contest, the one source of these words for the author and for a reporter: the statement, the result of a report,
     * the API and both emails
     *
     * @param  ?string  $undo  What the team can do for the reader when it was wrong
     */
    public static function howToContest(?string $undo = null): string
    {
        return 'If you think this is wrong, write to '.InstanceValues::contactEmail().' within six months.'
            .($undo !== null ? ' If the team was wrong, '.$undo.'.' : '').' You can also go to a court.';
    }

    /**
     * The title of the item, else its first words
     */
    private static function quote(ModerationCase $case, bool $withText): ?string
    {
        if (! $withText) {
            return null;
        }
        $title = trim((string) $case->content_title);
        $quote = $title !== '' ? $title : $case->copyExcerpt(self::FIRST_WORDS_LENGTH);

        return $quote !== '' ? $quote : null;
    }

    /**
     * @param  bool  $hasCopy  Whether the reader gets the copy of a content that was removed, with words that they can post again
     */
    private static function contest(bool $hasCopy, bool $memberRemoved): string
    {
        $undo = implode(', and ', array_filter([
            $memberRemoved ? 'it can let you back in' : null,
            $hasCopy ? 'you can post your text again from its copy in "Your reports"' : null,
        ]));

        return self::howToContest($undo !== '' ? $undo : null);
    }
}
