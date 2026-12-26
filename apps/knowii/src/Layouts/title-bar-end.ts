import type { ReactElement } from 'react';
import { createContext } from 'react';

export interface TitleBarEnd {
  /**
   * The end of the title bar, after the page actions. Null until the bar is in the page
   */
  end: HTMLElement | null;
  /**
   * The page actions. Under `sm` (600 px) the bar has no room for them: the content shows them in its own menu
   */
  actions: ReactElement | null;
}

/**
 * The place at the end of the title bar of `AppLayout`, for a control of the content (#1873): `CommunityShell` puts its
 * button "Spaces" there on a phone, so that the path and the button share one row. Undefined outside `AppLayout` (a test, a
 * story): the control then stays in the content.
 */
export const TitleBarEndContext = createContext<TitleBarEnd | undefined>(undefined);
