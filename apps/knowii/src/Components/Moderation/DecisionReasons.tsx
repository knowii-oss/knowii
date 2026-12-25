import type { ModerationCase } from '@knowii/common';
import { MODERATION_GROUND_LABELS } from '@knowii/common';

import { cn } from '@/Components/ui/cn';
import { MODERATION_WORDS } from './moderation-words';

export interface DecisionReasonsProps {
  decision: Pick<ModerationCase, 'ground' | 'note'>;
  /**
   * Two lines of the note at most, for a list: the page of the case has the whole note
   */
  short?: boolean;
}

/**
 * Why the team removed an item or a member: the rule and the note to the author, for the team. Nothing for a "keep", which
 * has neither
 */
export function DecisionReasons({ decision, short = false }: DecisionReasonsProps) {
  return (
    <>
      {decision.ground && <p className="text-sm">{`${MODERATION_WORDS.ruleLabel}: ${MODERATION_GROUND_LABELS[decision.ground]}`}</p>}
      {decision.note && (
        <p className={cn('text-sm wrap-anywhere', short ? 'line-clamp-2' : 'whitespace-pre-wrap')}>
          {`${MODERATION_WORDS.noteLabel}: `}
          <span dir="auto">{decision.note}</span>
        </p>
      )}
    </>
  );
}
