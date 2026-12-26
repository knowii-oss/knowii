import type { ReactElement, Ref } from 'react';
import type { BreadcrumbItem } from '@/Components/ui';
import { Breadcrumb } from '@/Components/ui';

interface Props {
  pageTitle?: string | undefined;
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
 * The title bar under the header: the title, or the path with the page actions. On a phone (#1873) it is one row of 44 px:
 * the path, the page actions from `sm` (under it, `CommunityShell` has them in its drawer), then the end of the bar.
 */
export default function PageTitle(props: Props) {
  if (props.pageTitle) {
    return <h1 className="text-2xl font-extrabold tracking-tight max-md:py-1.5 sm:text-3xl">{props.pageTitle}</h1>;
  }

  const items = [...(props.home ? [props.home] : []), ...(props.breadcrumbItems ?? [])];

  return (
    // On a phone with very large text, the end of the bar goes to a second row: the path keeps a readable width
    <div className="flex w-full items-start justify-between gap-x-2 max-md:flex-wrap md:items-center md:gap-2">
      <Breadcrumb items={items} titleInContent={props.titleInContent} className="max-w-full max-md:grow max-md:basis-32" />
      {/* From md, no box around the actions: they share the bar with the path */}
      <div className="ml-auto flex shrink-0 items-center gap-1 md:contents">
        {props.pageActions && (
          <div className="flex items-center gap-1 max-md:[&>*]:h-11 max-sm:hidden md:contents">{props.pageActions}</div>
        )}
        <div ref={props.endRef} className="contents" />
      </div>
    </div>
  );
}
