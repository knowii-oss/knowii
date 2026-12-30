import { Link } from '@inertiajs/react';
import type { CommunityPlan } from '@knowii/common';
import { COMMUNITY_STORAGE_URL } from '@knowii/common';
import { FaTriangleExclamation } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { Badge, cn } from '@/Components/ui';
import { inUse, LIMIT_NAMES, limitHelp, usedInWords } from './plan-words';
import { STORAGE_WORDS } from './storage-words';

/**
 * The bar changes its color near the limit, and a color never says something alone (#1602)
 */
const NEARLY_FULL_BADGE = { variant: 'warning', icon: <FaTriangleExclamation />, children: 'Almost full' } satisfies BadgeProps;

/**
 * How much of each limit the community uses (#1910). The words carry all of it, and the bar is for the eye only. Without a limit there
 * is no bar.
 */
export function PlanLimits({ plan, communitySlug, isOwner }: { plan: CommunityPlan; communitySlug: string; isOwner: boolean }) {
  return (
    <ul className="grid gap-6 sm:grid-cols-2">
      {plan.limits.map((one) => {
        const { limit, used, most, state } = one;
        return (
          <li key={limit} className="flex min-w-0 flex-col gap-2">
            <p>
              <span className="block text-sm font-bold">{LIMIT_NAMES[limit]}</span>
              <strong className="text-2xl font-extrabold">{usedInWords(limit, used)}</strong>{' '}
              <span className="text-muted">{inUse(limit, most)}</span>
              {/* At the limit, the sentence under the bar says it (#1602) */}
              {state === 'nearly_full' && (
                <>
                  {' '}
                  <Badge {...NEARLY_FULL_BADGE} />
                </>
              )}
            </p>
            {most !== null && (
              <span
                aria-hidden="true"
                data-testid={`${limit}-bar`}
                className="flex h-3 overflow-hidden rounded-full bg-overlay/10 forced-colors:border"
              >
                {used > 0 && (
                  <span
                    className={cn('min-w-0.5 rounded-full forced-colors:bg-[Highlight]', state === 'room' ? 'bg-primary' : 'bg-warning')}
                    style={{ width: `${Math.min(100, (100 * used) / most)}%` }}
                  />
                )}
              </span>
            )}
            <p className={cn('text-sm wrap-anywhere', state === 'full' ? 'font-bold' : 'text-muted')}>{limitHelp(one, plan, isOwner)}</p>
            {limit === 'storage' && (
              <p className="text-sm">
                <Link href={route(COMMUNITY_STORAGE_URL, { communitySlug })} className="simple-link touch-target">
                  {STORAGE_WORDS.seeFiles}
                </Link>
              </p>
            )}
          </li>
        );
      })}
    </ul>
  );
}
