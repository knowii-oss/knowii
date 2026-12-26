import type { HTMLAttributes, Ref } from 'react';
import { cn } from './cn';

export interface PageHeadingProps extends HTMLAttributes<HTMLHeadingElement> {
  ref?: Ref<HTMLHeadingElement>;
  /**
   * For a page that fills a small screen (a chat): under `md`, the title is as small as the text of the page
   */
  dense?: boolean | undefined;
}

/**
 * The title of a page: its one `h1`, always on the screen, the first thing of the content (#1598). The headings of the parts
 * of the page start at `h2`. The page also says `titleInContent` to its layout, so that the path of a phone does not repeat
 * the title.
 *
 * Not the title of a card or of a section (`CardHeader`), nor of a dialog.
 */
export function PageHeading({ dense = false, className, ...props }: PageHeadingProps) {
  return (
    <h1
      className={cn(
        'min-w-0 font-extrabold tracking-tight wrap-anywhere text-primary',
        dense ? 'text-base leading-5 md:text-3xl md:leading-9' : 'text-2xl leading-7 sm:text-3xl sm:leading-9',
        className,
      )}
      {...props}
    />
  );
}
