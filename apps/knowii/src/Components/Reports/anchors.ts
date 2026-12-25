/**
 * The anchors of a report and of a decision on the page "Your reports" (#1394, #1480). WARNING: aligned with
 * ModerationMessages.php, which builds the same addresses for the emails
 */
export const reportAnchor = (cuid: string) => `report-${cuid}`;

export const decisionAnchor = (cuid: string) => `decision-${cuid}`;
