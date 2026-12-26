import type { PropsWithChildren } from 'react';
import { MAIN_CONTENT_ID } from '@/Components/SkipLink';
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
    <main
      id={MAIN_CONTENT_ID}
      className={cn('page-content-boundaries mb-16 grow outline-none', props.fillsScreen && 'fill-screen-part max-md:my-2')}
    >
      {props.width === 'form' ? <div className="mx-auto w-full max-w-6xl">{props.children}</div> : props.children}
    </main>
  );
}
