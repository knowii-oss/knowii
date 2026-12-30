import type { Program } from '@knowii/common';
import { FaCheck, FaPenRuler } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

/**
 * The label of each state of a program: its word, its variant and its icon, in one place (#1602)
 */
export const PROGRAM_STATE_BADGES = {
  draft: { variant: 'warning', icon: <FaPenRuler />, children: PROGRAM_WORDS.states.draft },
  published: { variant: 'success', icon: <FaCheck />, children: PROGRAM_WORDS.states.published },
  archived: { children: PROGRAM_WORDS.states.archived },
} satisfies Record<NonNullable<Program['state']>, BadgeProps>;
