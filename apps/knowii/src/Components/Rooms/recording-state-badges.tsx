import { FaCircleDot } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { ROOM_WORDS } from './room-words';

/**
 * The label of a recording that runs, for this person: its word, its variant and its icon, in one place (#1939, #1602). "Look at it" for
 * everybody who can be in the recording, and a fact for a person who is not
 */
export const RECORDING_BADGES = {
  recorded: { variant: 'warning', icon: <FaCircleDot />, children: ROOM_WORDS.recorded },
  notYou: { icon: <FaCircleDot />, children: ROOM_WORDS.recordedNotYou },
} satisfies Record<'recorded' | 'notYou', BadgeProps>;
