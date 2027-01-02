import { FaPenToSquare } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';

/** The mark on what another person changed while the page was open (#2063) */
export const COHORT_BADGES = {
  changed: { variant: 'warning', icon: <FaPenToSquare />, children: COHORT_WORDS.changedMark },
} satisfies Record<string, BadgeProps>;
