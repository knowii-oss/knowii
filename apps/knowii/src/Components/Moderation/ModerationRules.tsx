import type { ReactNode } from 'react';
import { createContext, useContext, useMemo } from 'react';
import type { Community, ModerationGround } from '@knowii/common';

// Null without a provider. A provider with no rules is another case: the server gave none to this person
const ModerationRulesContext = createContext<{ rules: Community['moderation_rules'] } | null>(null);

/**
 * What each rule of a removal forbids, in the words of the server (`moderation_rules` of the community, #1480), for the
 * dialogs of a removal on the pages of a community. `CommunityShell` gives them to its content; a dialog outside it (a page
 * without the shell, or a dialog after it) needs a provider of its own. A person who does not decide gets none.
 */
export function ModerationRulesProvider({ community, children }: { community: Community; children: ReactNode }) {
  const rules = community.moderation_rules;
  const value = useMemo(() => ({ rules }), [rules]);
  return <ModerationRulesContext.Provider value={value}>{children}</ModerationRulesContext.Provider>;
}

/**
 * The sentence of the rule, or null when no rule is chosen or the server gave none. Without a provider, the sentence would be
 * missing and nobody would see it: an error in development and in the tests. In production the removal still works
 */
export function useModerationRule(ground: ModerationGround | null): string | null {
  const context = useContext(ModerationRulesContext);
  if (context === null && import.meta.env.DEV) {
    throw new Error('The fields of a removal need a <ModerationRulesProvider>');
  }
  return ground === null ? null : (context?.rules?.[ground] ?? null);
}
