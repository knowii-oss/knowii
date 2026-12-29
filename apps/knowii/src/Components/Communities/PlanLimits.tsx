import { Link } from '@inertiajs/react';
import type { CommunityPlan } from '@knowii/common';
import { COMMUNITY_STORAGE_URL } from '@knowii/common';
import { cn } from '@/Components/ui';
import { LIMIT_NAMES, limitHelp, mostInWords, usedInWords } from './plan-words';
import { STORAGE_WORDS } from './storage-words';

/**
 * How much of each limit the community uses (#1910). The words carry all of it, and the bar is for the eye only. Without a limit there
 * is no bar.
 */
export function PlanLimits({ plan, communitySlug }: { plan: CommunityPlan; communitySlug: string }) {
  return (
    <ul className="grid gap-6 sm:grid-cols-2">
      {plan.limits.map((one) => {
        const { limit, used, most, state } = one;
        return (
          <li key={limit} className="flex min-w-0 flex-col gap-2">
            <p>
              <span className="block text-sm font-bold">{LIMIT_NAMES[limit]}</span>
              <strong className="text-2xl font-extrabold">{usedInWords(limit, used)}</strong>{' '}
              <span className="text-muted">{most === null ? 'in use' : `of ${mostInWords(limit, most)} in use`}</span>
            </p>
            {most !== null && (
              <span
                aria-hidden="true"
                data-testid={`${limit}-bar`}
                className="flex h-3 overflow-hidden rounded-full bg-overlay/15 forced-colors:border"
              >
                {used > 0 && (
                  <span
                    className={cn(
                      'min-w-0.5 rounded-full forced-colors:bg-[Highlight]',
                      state === 'room' ? 'bg-secondary-text' : 'bg-warning',
                    )}
                    style={{ width: `${Math.min(100, (100 * used) / most)}%` }}
                  />
                )}
              </span>
            )}
            <p className={cn('text-sm wrap-anywhere', state === 'full' ? 'font-bold' : 'text-muted')}>{limitHelp(one, plan)}</p>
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
