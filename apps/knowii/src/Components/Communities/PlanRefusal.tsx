import type { PlanNotice } from '@knowii/common';
import type { CalloutTone } from '@/Components/ui';
import { Callout, cn, LinkButton } from '@/Components/ui';
import { inOneNotice, PLAN_REFUSAL_WORDS } from './plan-refusal-words';

export interface PlanRefusalProps {
  notice: PlanNotice;
  /**
   * Beside something that the person writes: the page of the plans opens in a new tab, and the text stays
   */
  inForm?: boolean;
  tone?: CalloutTone;
  /**
   * Of the words: a choice that the plan does not give names them in `aria-describedby`
   */
  id?: string | undefined;
  className?: string;
}

/**
 * The way to the plans, for the owner and the admins only
 */
export function SeePlans({ href, inForm = false, className }: { href: string; inForm?: boolean; className?: string }) {
  return (
    <LinkButton
      href={href}
      variant="secondary"
      size="sm"
      className={cn('touch-target', className)}
      {...(inForm ? { target: '_blank', rel: 'noreferrer' } : {})}
    >
      {PLAN_REFUSAL_WORDS.seePlans} {inForm && <span className="sr-only">{PLAN_REFUSAL_WORDS.inNewTab}</span>}
    </LinkButton>
  );
}

/**
 * What the plan of a community does not give, before a person presses something (#1910): it stands where the button would be, and never
 * hides what is there already. The words are of the server. Only the owner and the admins get a way to the plans
 */
export function PlanRefusal({ notice, inForm = false, tone, id, className }: PlanRefusalProps) {
  return (
    <Callout tone={tone} className={className}>
      <p id={id}>{notice.message}</p>
      {notice.plan_url !== undefined && <SeePlans href={notice.plan_url} inForm={inForm} className="mt-2" />}
    </Callout>
  );
}

/**
 * More than one limit of the plan at one place, such as the members and the team: one box, one line for each, and one way to the plans
 */
export function PlanRefusals({
  notices,
  inForm = false,
  className,
}: {
  notices: readonly (PlanNotice | undefined)[];
  inForm?: boolean;
  className?: string;
}) {
  const { messages, planUrl } = inOneNotice(notices.filter((notice) => notice !== undefined));
  return (
    messages.length > 0 && (
      <Callout className={className}>
        <div className="flex flex-col gap-1">
          {messages.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
        {planUrl !== undefined && <SeePlans href={planUrl} inForm={inForm} className="mt-2" />}
      </Callout>
    )
  );
}

/**
 * The same after a press, in a dialog above its buttons (the dialog scrolls to an alert) or at the choice: what the person wrote stays
 */
export function PlanRefusalAlert({ notice, id, className }: { notice: PlanNotice | null; id?: string | undefined; className?: string }) {
  return (
    notice && (
      <div role="alert" className={className}>
        <PlanRefusal notice={notice} id={id} inForm tone="warning" />
      </div>
    )
  );
}
