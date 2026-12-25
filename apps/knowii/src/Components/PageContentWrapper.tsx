import type { PropsWithChildren } from 'react';
import { cn } from '@/Components/ui';

export type PageContentWidth = 'wide' | 'form';

interface Props {
  width?: PageContentWidth | undefined;
  /**
   * On a small screen (under md), the content takes the height that the bars of the page leave (#1582)
   */
  fillsScreen?: boolean | undefined;
}

export default function PageContentWrapper(props: PropsWithChildren<Props>) {
  return (
    <main className={cn('page-content-boundaries mb-16 grow', props.fillsScreen && 'fill-screen-part max-md:my-2')}>
      {props.width === 'form' ? <div className="mx-auto w-full max-w-6xl">{props.children}</div> : props.children}
    </main>
  );
}
