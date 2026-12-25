import type { ReactNode } from 'react';
import type { Community } from '@knowii/common';
import { ModerationRulesProvider } from '@/Components/Moderation/ModerationRules';

/**
 * What the server gives for "Spam" in a test
 */
export const SPAM_RULE = 'The content policy forbids spam, in the words of the server.';

export const MODERATION_RULES = { policy_spam: SPAM_RULE } as NonNullable<Community['moderation_rules']>;

/**
 * The `wrapper` of a dialog or a form that chooses a rule, in the test of the component alone. The test of a page never uses
 * it: the page gives the rules itself, and the fields throw when it does not (useModerationRule)
 */
export function WithModerationRules({ children }: { children: ReactNode }) {
  return <ModerationRulesProvider community={{ moderation_rules: MODERATION_RULES } as Community}>{children}</ModerationRulesProvider>;
}
