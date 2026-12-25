<?php

namespace App\Enums;

/**
 * The rule that a removal applies (#1394, ADR 0081, decision 19 of the reports design): one of the rules of section 2 of
 * the content policy, or a rule of the community. It is the legal or the contractual ground of the statement of reasons
 * (article 17(3)(d) and (e) of the Digital Services Act). The team picks it in slice R2b.
 * WARNING: aligned with MODERATION_GROUNDS (report.schema.ts) and the check of the table `moderation_cases`
 */
enum KnowiiModerationGround: string
{
    case PolicyIllegal = 'policy_illegal';
    case PolicyHarassment = 'policy_harassment';
    case PolicyMinors = 'policy_minors';
    case PolicyPersonalData = 'policy_personal_data';
    case PolicyImpersonation = 'policy_impersonation';
    case PolicySpam = 'policy_spam';
    case PolicyMalware = 'policy_malware';
    case PolicyRights = 'policy_rights';
    case CommunityRules = 'community_rules';

    /**
     * The rules whose note to the author is required: it names the law or the rule, and says why
     */
    public function needsNote(): bool
    {
        return $this === self::PolicyIllegal || $this === self::CommunityRules;
    }

    /**
     * The name of the rule in the statement of reasons. WARNING: aligned with MODERATION_GROUND_LABELS (report.schema.ts)
     */
    public function label(): string
    {
        return match ($this) {
            self::PolicyIllegal => 'Illegal content',
            self::PolicyHarassment => 'Harassment and hate',
            self::PolicyMinors => 'Sexual content involving minors',
            self::PolicyPersonalData => 'Personal data of others',
            self::PolicyImpersonation => 'Impersonation',
            self::PolicySpam => 'Spam',
            self::PolicyMalware => 'Malware and phishing',
            self::PolicyRights => 'Content without the right to share it',
            self::CommunityRules => 'A rule of this community',
        };
    }

    /**
     * What the rule forbids, in one sentence: the one source of these words, for the author (the statement of reasons, in the
     * application, the API and the email) and for the team (the fields of a removal). WARNING: the words are the ones of the
     * list in section 2 of the content policy (`resources/legal-templates/content-policy.md` and the hosted text): a change of
     * the policy changes them too. ModerationGroundTest compares them.
     */
    public function explanation(): string
    {
        return match ($this) {
            self::PolicyIllegal => 'The content policy forbids illegal content, and content that encourages illegal acts.',
            self::PolicyHarassment => 'The content policy forbids harassment, threats, and content that attacks people for their origin, religion, gender, sexual orientation, disability or age.',
            self::PolicyMinors => 'The content policy forbids sexual content that involves minors, of any kind.',
            self::PolicyPersonalData => 'The content policy forbids personal data of other people without their consent (addresses, phone numbers, private messages, photos).',
            self::PolicyImpersonation => 'The content policy forbids impersonation: do not pretend to be another person or organisation.',
            self::PolicySpam => 'The content policy forbids spam: unsolicited advertising, repeated messages, link schemes, and automated posting without the agreement of the community.',
            self::PolicyMalware => 'The content policy forbids malware, phishing, and links to them.',
            self::PolicyRights => 'The content policy forbids content that you have no right to share, for example the full text of a book or a paid course.',
            self::CommunityRules => 'Each community can add its own rules. The note of the team says which rule it is, and why.',
        };
    }

    /**
     * The sentence of each rule, by its value
     *
     * @return array<string, string>
     */
    public static function explanations(): array
    {
        return array_combine(self::toStringArray(), array_map(static fn (self $ground): string => $ground->explanation(), self::cases()));
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
