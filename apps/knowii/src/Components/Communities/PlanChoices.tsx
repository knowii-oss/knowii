import type { PlanOfInstance } from '@knowii/common';
import { PLAN_LIMITS } from '@knowii/common';
import { FaCheck } from 'react-icons/fa6';
import { Badge } from '@/Components/ui';
import { limitLine, money, onTopOf, PLAN_WORDS } from './plan-words';

/**
 * The plans of the instance (#1910), from small to large. Each one has at least what the one before it has, so it names only what comes
 * on top. No plan can be bought here.
 */
export function PlanChoices({ plans, current }: { plans: PlanOfInstance[]; current: string | null }) {
  return (
    <ul className="grid gap-4 md:grid-cols-3">
      {plans.map((plan, index) => {
        const before = plans[index - 1];
        const more = onTopOf(plan, before);
        return (
          <li key={plan.key} className="flex min-w-0 flex-col gap-3 rounded-lg border border-border bg-well p-4">
            <div className="flex flex-wrap items-center gap-2">
              <h3 dir="auto" className="text-lg font-extrabold wrap-anywhere">
                {plan.name}
              </h3>
              {plan.key === current && <Badge variant="info">{PLAN_WORDS.yours}</Badge>}
            </div>
            <p className="text-sm">
              {plan.prices === null ? (
                <span className="text-muted">{index === 0 ? PLAN_WORDS.costsNothing : PLAN_WORDS.noPrice}</span>
              ) : (
                <>
                  <strong className="text-base">{money(plan.prices.month, plan.prices.currency)}</strong> a month
                  <span className="block text-muted">or {money(plan.prices.year, plan.prices.currency)} a year, without tax</span>
                </>
              )}
            </p>
            <ul className="flex flex-col gap-1 text-sm">
              {PLAN_LIMITS.map((limit) => (
                <li key={limit}>{limitLine(limit, plan.limits[limit])}</li>
              ))}
            </ul>
            <ul className="flex flex-col gap-1 border-t border-border pt-3 text-sm">
              <li className="font-bold wrap-anywhere">
                {before === undefined ? (
                  PLAN_WORDS.everySpace
                ) : (
                  <>
                    Everything in <bdi>{before.name}</bdi>
                    {more.length > 0 && ', and:'}
                  </>
                )}
              </li>
              {before === undefined && !plan.private && <li>{PLAN_WORDS.everybody}</li>}
              {more.map((name) => (
                <li key={name} className="flex items-start gap-2">
                  <FaCheck aria-hidden="true" className="mt-1 size-3 shrink-0 text-success" />
                  {name}
                </li>
              ))}
            </ul>
          </li>
        );
      })}
    </ul>
  );
}
