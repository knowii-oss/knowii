import { createContext, useContext } from 'react';
import type { ReportItemKind } from '@knowii/common';

/**
 * An item that a member can report from the screen that shows it
 */
export interface ReportTarget {
  kind: ReportItemKind;
  /**
   * The cuid of the item; of the member for a profile
   */
  cuid: string;
  /**
   * Who wrote it (the curator of a resource, the host of an event, the member of a profile). Null for a deleted account
   */
  author: { name: string; username: string } | null;
  /**
   * A direct message: the reader and the author are the only people in the conversation
   */
  onlyTwoPeople?: boolean;
}

export interface ReportActions {
  /**
   * Whether the reader can report the item: a member of a shared community, on an item of another person
   */
  canReport: (target: ReportTarget) => boolean;
  /**
   * Opens the dialog. `opener` gets the focus back once the dialog is closed
   */
  report: (target: ReportTarget, opener: HTMLElement | null) => void;
}

const NO_REPORT: ReportActions = { canReport: () => false, report: () => undefined };

/**
 * The report dialog of the page. Outside a community page (no provider) nothing can be reported
 */
export const ReportContext = createContext<ReportActions>(NO_REPORT);

export const useReport = (): ReportActions => useContext(ReportContext);
