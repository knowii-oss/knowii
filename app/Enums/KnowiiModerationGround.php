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
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
