import type { AccessReason } from '@knowii/common';

/**
 * One reason for access (#1452), as the server gives it: from the 4th of January 2027, and removable when people gave it
 */
export function accessReason(kind: AccessReason['kind'], changes: Partial<AccessReason> = {}): AccessReason {
  const isHidden = kind === 'other';
  return {
    cuid: isHidden ? null : `reason-${kind}`,
    kind,
    granted_by: null,
    invite_link: null,
    account: null,
    starts_at: isHidden ? null : '2027-01-04T10:00:00+00:00',
    ends_at: null,
    note: null,
    removable: !isHidden && kind !== 'rule',
    ended_at: null,
    ended_by: null,
    ...changes,
  };
}
