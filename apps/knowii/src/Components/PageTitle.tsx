import type { ReactElement, Ref } from 'react';
import type { BreadcrumbItem } from '@/Components/ui';
import { Breadcrumb } from '@/Components/ui';

interface Props {
  breadcrumbItems?: BreadcrumbItem[] | undefined;
  home?: BreadcrumbItem | undefined;
  pageActions?: ReactElement | null | undefined;
  /**
   * The page shows its own title in its content
   */
  titleInContent?: boolean | undefined;
  /**
   * The place at the end of the bar, for a control of the content (`TitleBarEndContext`)
   */
  endRef?: Ref<HTMLDivElement> | undefined;
}

/**
 * The bar under the header: the path with the page actions, each in a landmark of its own. The title of the page is in its content (`PageHeading`, #1598).
 * On a phone (#1873) the bar is one row of 44 px: the path, the page actions from `sm` (under it, `CommunityShell` has them
 * in its drawer), then the end of the bar.
 */
export default function PageTitle({ home, breadcrumbItems, pageActions, titleInContent, endRef }: Props) {
  const items = [...(home ? [home] : []), ...(breadcrumbItems ?? [])];

  return (
    // On a phone with very large text, the end of the bar goes to a second row: the path keeps a readable width
    <div className="flex w-full items-start justify-between gap-x-2 max-md:flex-wrap md:items-center md:gap-2">
      <Breadcrumb items={items} titleInContent={titleInContent} className="max-w-full max-md:grow max-md:basis-32 md:mr-auto" />
      {/* From md, no box around the actions: they stand at the end of the bar, one after the other */}
      <div className="ml-auto flex shrink-0 items-center gap-1 md:contents">
        {pageActions && (
          <section aria-label="Page actions" className="flex items-center gap-1 max-md:[&>*]:h-11 max-sm:hidden md:contents">
            {pageActions}
          </section>
        )}
        <div ref={endRef} data-slot="title-bar-end" className="contents" />
      </div>
    </div>
  );
}
