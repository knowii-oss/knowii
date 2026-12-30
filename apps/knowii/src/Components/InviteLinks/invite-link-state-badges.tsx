import type { InviteLinkStatus } from '@knowii/common';
import { FaCheck } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { INVITE_LINK_WORDS } from './invite-link-words';

/**
 * The label of each state of an invite link: its word, its variant and its icon, in one place (#1602). A link that ended or that
 * is full asks nobody to act, so it is a fact
 */
export const INVITE_LINK_STATE_BADGES = {
  active: { variant: 'success', icon: <FaCheck />, children: INVITE_LINK_WORDS.status.active },
  off: { children: INVITE_LINK_WORDS.status.off },
  ended: { children: INVITE_LINK_WORDS.status.ended },
  full: { children: INVITE_LINK_WORDS.status.full },
} satisfies Record<InviteLinkStatus, BadgeProps>;
