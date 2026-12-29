import { useCallback, useEffect, useRef, useState } from 'react';
import type { Community, CommunityPlan } from '@knowii/common';
import { COMMUNITY_PLAN_URL, knowiiApiClient } from '@knowii/common';
import { FaLayerGroup } from 'react-icons/fa6';
import { Card, CardBody, CardHeader, LinkButton, LoadError, Skeleton } from '@/Components/ui';
import { dayInWords, inUse, LIMIT_NAMES, PLAN_WORDS, planName, usedInWords } from './plan-words';

/**
 * In the settings, for the owner and the admins (#1910): the plan, what is nearly used up, and the way to the page "Plan"
 */
export function PlanCard({ community }: { community: Pick<Community, 'cuid' | 'slug'> }) {
  const title = useRef<HTMLSpanElement>(null);
  const [plan, setPlan] = useState<CommunityPlan | null>(null);
  const [status, setStatus] = useState<'loading' | 'loaded' | 'failed' | 'retrying'>('loading');

  const load = useCallback(
    () =>
      knowiiApiClient.communities.plan(community.cuid).then((result) => {
        if (result.ok) {
          setPlan(result.data);
        }
        setStatus(result.ok ? 'loaded' : 'failed');
      }),
    [community.cuid],
  );
  useEffect(() => {
    void load();
  }, [load]);

  const near = plan?.limits.filter(({ state }) => state === 'nearly_full' || state === 'full') ?? [];

  return (
    <Card as="section" aria-labelledby="plan-title">
      <CardHeader
        title={
          <span id="plan-title" ref={title} tabIndex={-1}>
            {PLAN_WORDS.title}
          </span>
        }
        icon={<FaLayerGroup aria-hidden="true" />}
        actions={
          <LinkButton
            variant="secondary"
            size="sm"
            className="touch-target"
            href={route(COMMUNITY_PLAN_URL, { communitySlug: community.slug })}
          >
            {PLAN_WORDS.see}
          </LinkButton>
        }
      />
      <CardBody>
        {plan !== null && (
          <p className="wrap-anywhere">
            <strong className="text-2xl font-extrabold">{plan.plan === null ? PLAN_WORDS.noPlan : planName(plan.plan)}</strong>
            {plan.ends_on !== null && <span className="text-muted"> until {dayInWords(plan.ends_on)}</span>}
          </p>
        )}
        {near.length > 0 && (
          <ul className="mt-2 flex flex-col gap-1 text-sm">
            {near.map(({ limit, used, most }) => (
              <li key={limit}>
                {LIMIT_NAMES[limit]}: {usedInWords(limit, used)} {inUse(limit, most)}
              </li>
            ))}
          </ul>
        )}
        {status === 'loading' && <Skeleton label="The plan loads" lines={1} />}
        {(status === 'failed' || status === 'retrying') && (
          <LoadError
            message="The plan did not load."
            retrying={status === 'retrying'}
            onRetry={() => {
              setStatus('retrying');
              void load();
            }}
            focusAfterLoad={() => title.current}
          />
        )}
      </CardBody>
    </Card>
  );
}
