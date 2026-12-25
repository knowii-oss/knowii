import type { ReactNode } from 'react';
import { createContext, useContext } from 'react';
import type { Community, ModerationGround } from '@knowii/common';

const ModerationRulesContext = createContext<Community['moderation_rules']>(undefined);

/**
 * What each rule of a removal forbids, in the words of the server (`moderation_rules` of the community, #1480), for the
 * dialogs of a removal on the pages of a community. `CommunityShell` gives them; a person who does not decide gets none.
 */
export function ModerationRulesProvider({ community, children }: { community: Community; children: ReactNode }) {
  return <ModerationRulesContext.Provider value={community.moderation_rules}>{children}</ModerationRulesContext.Provider>;
}

/**
 * The sentence of the rule, or null when no rule is chosen or the server gave none
 */
export function useModerationRule(ground: ModerationGround | null): string | null {
  const rules = useContext(ModerationRulesContext);
  return ground === null ? null : (rules?.[ground] ?? null);
}
