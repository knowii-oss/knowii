import type { Cohort } from '@knowii/common';
import { FaCheck, FaPenRuler, FaPenToSquare } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';

/** The mark on what another person changed while the page was open (#2063) */
export const COHORT_BADGES = {
  changed: { variant: 'warning', icon: <FaPenToSquare />, children: COHORT_WORDS.changedMark },
} satisfies Record<string, BadgeProps>;

/** The state of a cohort for who runs it (#2064) */
export const COHORT_STATE_BADGES = {
  draft: { variant: 'warning', icon: <FaPenRuler />, children: 'Draft' },
  open: { variant: 'success', icon: <FaCheck />, children: 'Open' },
  closed: { children: 'Entry closed' },
  ended: { children: 'Ended' },
} satisfies Record<NonNullable<Cohort['state']> | 'ended', BadgeProps>;
