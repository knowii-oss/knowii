import type { PlanNotice } from '@knowii/common';
import { Callout, LinkButton } from '@/Components/ui';
import { PLAN_REFUSAL_WORDS } from './plan-refusal-words';

export interface PlanRefusalProps {
  notice: PlanNotice;
  /**
   * Beside something that the person writes: the page of the plans opens in a new tab, and the text stays
   */
  inForm?: boolean;
  className?: string;
}

/**
 * What the plan of a community does not give, before a person presses something (#1910): it stands where the button would be, and never
 * hides what is there already. The words are of the server. Only the owner and the admins get a way to the plans
 */
export function PlanRefusal({ notice, inForm = false, className }: PlanRefusalProps) {
  return (
    <Callout className={className}>
      <p>{notice.message}</p>
      {notice.plan_url !== undefined && (
        <LinkButton
          href={notice.plan_url}
          variant="secondary"
          size="sm"
          className="touch-target mt-2"
          {...(inForm ? { target: '_blank', rel: 'noreferrer' } : {})}
        >
          {PLAN_REFUSAL_WORDS.seePlans} {inForm && <span className="sr-only">{PLAN_REFUSAL_WORDS.inNewTab}</span>}
        </LinkButton>
      )}
    </Callout>
  );
}
