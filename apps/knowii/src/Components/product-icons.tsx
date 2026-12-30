import type { IconType } from 'react-icons';
import {
  FaBell,
  FaBookmark,
  FaCalendarDays,
  FaEnvelope,
  FaFlag,
  FaHardDrive,
  FaKey,
  FaLayerGroup,
  FaListCheck,
  FaPeopleRoof,
  FaRoute,
  FaUsers,
} from 'react-icons/fa6';

/**
 * The icon of each main thing of the product (#1602). A new screen takes it from here, so that a person learns one sign for one
 * thing. It has `aria-hidden`: the words beside it say what it is. It is muted (`text-muted`), and in the title of a dialog it has
 * the color of the title.
 */
export const PRODUCT_ICONS = {
  /** On its card and where a person creates one. Never in a path or in a list of choices */
  community: FaPeopleRoof,
  /** The members, and any list of people */
  members: FaUsers,
  program: FaRoute,
  event: FaCalendarDays,
  /** A link that somebody keeps for the others */
  resource: FaBookmark,
  quiz: FaListCheck,
  report: FaFlag,
  plan: FaLayerGroup,
  storage: FaHardDrive,
  notification: FaBell,
  /** A direct message */
  message: FaEnvelope,
  /** An access group, and what it gives */
  access: FaKey,
} satisfies Record<string, IconType>;
