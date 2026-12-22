<?php

namespace App\Support;

use App\Enums\KnowiiModerationGround;
use App\Enums\KnowiiModerationSource;
use App\Models\ModerationCase;
use App\Models\User;
use DateTimeZone;

/**
 * The words of the statement of reasons that the author of an item reads (#1394, section 11.3 of the reports design): the
 * one source of these words, for the page "Your reports", the API and later the account mail (#1480). They are built when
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
     * @param  bool  $withText  Whether the reader gets the text of the item (DirectMessageWindow::textReaches()): without
     *                          it, the first sentence quotes nothing
     * @return array{decision: string, rule: ?string, origin: string, effect: string, contest: string}
     */
    public static function of(ModerationCase $case, ?User $reader, bool $withText): array
    {
        $contentRemoved = $case->content_action?->removes() === true;
        $memberRemoved = $case->member_removed;

        return [
            'decision' => self::decision($case, $reader, $withText, $contentRemoved, $memberRemoved),
            'rule' => $case->ground !== null ? 'It breaks: '.($case->ground === KnowiiModerationGround::CommunityRules ? lcfirst($case->ground->label()) : $case->ground->label()).'.' : null,
            'origin' => ($case->source === KnowiiModerationSource::Team ? 'The team found it.' : 'This started with a report of a member.')
                .' A person of the team decided. No automated tool was used.',
            'effect' => implode(' ', array_filter([
                $contentRemoved ? 'Your '.$case->item_kind->label().' is removed everywhere on the platform, for good.' : null,
                $memberRemoved ? 'The removal stops you from joining the community again by yourself, until the team lets you back.' : null,
            ])),
            'contest' => self::contest($contentRemoved && $withText, $memberRemoved),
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
        $date = $case->decided_at?->copy()->setTimezone(new DateTimeZone($reader?->timeZone() ?? 'UTC'))->format('F j, Y');

        return "On {$date}, the team of {$community} {$what}.";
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
        $quote = $title !== '' ? $title : Excerpt::of((string) $case->content_copy, self::FIRST_WORDS_LENGTH);

        return $quote !== '' ? $quote : null;
    }

    /**
     * @param  bool  $hasCopy  Whether the reader gets the copy of a content that was removed
     */
    private static function contest(bool $hasCopy, bool $memberRemoved): string
    {
        $undo = implode(', and ', array_filter([
            $memberRemoved ? 'it can let you back in' : null,
            $hasCopy ? 'you can post your text again from the copy below' : null,
        ]));

        return 'If you think this is wrong, write to '.InstanceValues::contactEmail().' within six months.'
            .($undo !== '' ? ' If the team was wrong, '.$undo.'.' : '').' You can also go to a court.';
    }
}
