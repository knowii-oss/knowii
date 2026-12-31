import type { EventAnswerValue, SpaceEvent } from '@knowii/common';
import { FaBan, FaCheck, FaCircle, FaEyeSlash, FaPenRuler, FaTriangleExclamation } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';
import { EVENT_WORDS } from './event-words';

/**
 * The label of each state of an event: its word, its variant and its icon, in one place (#1602). A published event that is not
 * in progress has none. A new state needs its row here
 */
export const EVENT_STATE_BADGES = {
  draft: { variant: 'warning', icon: <FaPenRuler />, children: EVENT_WORDS.draft },
  cancelled: { variant: 'danger', icon: <FaBan />, children: EVENT_WORDS.cancelled },
  happeningNow: { variant: 'success', icon: <FaCircle />, children: EVENT_WORDS.happeningNow },
} satisfies Record<Exclude<SpaceEvent['state'], 'published'> | 'happeningNow', BadgeProps>;

/**
 * The answer of the reader. Only "yes" is a yes: the two others are facts
 */
export const EVENT_ANSWER_BADGES = {
  yes: { variant: 'success', icon: <FaCheck />, children: EVENT_WORDS.youSaid('yes') },
  replay: { children: EVENT_WORDS.youSaid('replay') },
  no: { children: EVENT_WORDS.youSaid('no') },
} satisfies Record<EventAnswerValue, BadgeProps>;

/**
 * The state of the replay of an event, for the people who run it
 */
export const REPLAY_BADGES = {
  missing: { children: EVENT_WORDS.replayBadges.missing },
  none: { children: EVENT_WORDS.replayBadges.none },
  uploading: { children: EVENT_WORDS.replayBadges.uploading },
  waiting: { children: EVENT_WORDS.replayBadges.waiting },
  making: { children: EVENT_WORDS.replayBadges.making },
  failed: { variant: 'danger', icon: <FaTriangleExclamation />, children: EVENT_WORDS.replayBadges.failed },
  again: { children: EVENT_WORDS.replayBadges.again },
  kept: { variant: 'warning', icon: <FaEyeSlash />, children: EVENT_WORDS.replayBadges.kept },
  unpublished: { variant: 'warning', icon: <FaEyeSlash />, children: EVENT_WORDS.replayBadges.unpublished },
  published: { variant: 'success', icon: <FaCheck />, children: EVENT_WORDS.replayBadges.published },
} satisfies Record<keyof typeof EVENT_WORDS.replayBadges, BadgeProps>;
