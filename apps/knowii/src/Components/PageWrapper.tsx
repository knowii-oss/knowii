import type { PropsWithChildren } from 'react';
import { SkipLink } from '@/Components/SkipLink';
import { cn } from '@/Components/ui';

interface Props {
  /**
   * On a small screen (under md), the page has the height of the screen (#1582): see `fill-screen-part` in styles.css
   */
  fillsScreen?: boolean | undefined;
}

export default function PageWrapper({ fillsScreen = false, children }: PropsWithChildren<Props>) {
  return (
    <div
      className={cn('flex min-h-screen w-full flex-col bg-background text-primary', fillsScreen && 'max-md:h-dvh max-md:min-h-0')}
      data-fills-screen={fillsScreen || undefined}
    >
      {/* The first stop of the keyboard (#1598) */}
      <SkipLink />
      {children}
    </div>
  );
}
