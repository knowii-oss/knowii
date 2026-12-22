import { Link } from '@inertiajs/react';
import { USER_REPORTS_DECISION_QUERY_PARAM, USER_REPORTS_URL, USER_REPORTS_VIEW_QUERY_PARAM } from '@knowii/common';

/**
 * The element of one decision on the page "Your reports"
 */
export const decisionAnchor = (cuid: string) => `decision-${cuid}`;

export interface RemovalNoteProps {
  communityName: string;
  /**
   * The decision that removed the item: the server sends it to the author of the item only
   */
  caseCuid: string;
}

/**
 * "Removed by the team of <community>. See why", on the marker of a removed post or comment, for its author only (#1394,
 * reports design 7.1 point 3). The link opens the statement on the page "Your reports".
 */
export function RemovalNote({ communityName, caseCuid }: RemovalNoteProps) {
  // The parameters in the order of the alphabet, as the server writes them in its answer: the router keeps the fragment only
  // when both addresses are the same, and the fragment gives the focus to the decision
  const href = route(USER_REPORTS_URL, { [USER_REPORTS_DECISION_QUERY_PARAM]: caseCuid, [USER_REPORTS_VIEW_QUERY_PARAM]: 'decisions' });
  return (
    <p className="text-sm">
      Removed by the team of {communityName}.{' '}
      <Link
        href={`${href}#${decisionAnchor(caseCuid)}`}
        className="touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
      >
        See why
      </Link>
    </p>
  );
}
