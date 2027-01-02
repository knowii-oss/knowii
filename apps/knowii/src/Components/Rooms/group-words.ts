import { isolate } from '@knowii/common';

const list = (names: readonly string[]): string =>
  names.length < 2 ? isolate(names[0] ?? '') : `${names.slice(0, -1).map(isolate).join(', ')} and ${isolate(names.at(-1) ?? '')}`;
const minutes = (count: number): string => (count === 1 ? '1 minute' : `${count} minutes`);

interface Numbered {
  number: number;
}
const nameOf = ({ number }: Numbered): string => `Group ${number}`;

/**
 * Every word of the small groups of a live room (#2049), in one place, as the design has them (rooms design 18.10)
 */
export const GROUP_WORDS = {
  name: nameOf,

  // The question
  yours: (group: Numbered) => `Your group: ${nameOf(group)}`,
  othersAreAway: 'The others are in small groups',
  with: (names: readonly string[]) => (names.length === 0 ? 'You are the first one there.' : `With ${list(names)}.`),
  until: (time: string, left: number) => `Until ${time}, in ${minutes(left)}. Then we bring you back.`,
  youGoWith: 'You go with',
  whoHears: 'Only the people in your group hear and see you. The team of the session can come in, and you see them then.',
  notRecorded: 'We record nothing in a small group.',
  go: (group: Numbered) => `Go to ${nameOf(group)}`,
  stayHere: 'Stay here',
  // For a person who is in no group
  othersUntil: (time: string) => `The others are in small groups until ${time}.`,
  // At the door, after the page was loaded again
  comeBack: (group: Numbered) => `Come back to ${nameOf(group)}`,

  going: (group: Numbered) => `You are going to ${nameOf(group)}.`,
  goingBack: 'You are going back to the session.',
  goingLate: 'This takes longer than it should. You stay where you are until it works.',
  notGone: (group: Numbered) => `We could not bring you to ${nameOf(group)}. You are still where you were.`,
  notBack: 'We could not bring you back to the session yet. We try again.',
  tryAgain: 'Try again',

  // In a group
  inGroup: (group: Numbered, hasMicrophone: boolean) => `You are in ${nameOf(group)}. Your microphone is ${hasMicrophone ? 'on' : 'off'}.`,
  partOf: (session: string, time: string) => `Small group of ${isolate(session)}, until ${time}`,
  left: (left: number) => (left <= 1 ? 'Last minute' : `${minutes(left)} left`),
  notRecordedShort: 'Not recorded',
  back: 'Back to the session',
  firstThere: (names: readonly string[]) =>
    `You are the first one here. ${list(names)} ${names.length === 1 ? 'was' : 'were'} asked to come too.`,
  alone: 'Nobody else is in this group now.',
  cameIn: (name: string) => `${isolate(name)} came in.`,
  hostCameIn: (name: string) => `${isolate(name)}, who runs the session, came in.`,
  oneMinute: 'One minute left. Then we bring you back to the session.',
  isBack: 'You are back in the session. Your microphone is off.',
  chat: { note: 'Everybody in the session reads this chat, not only your group.', send: 'Send to everybody' },
  leaveTitle: 'Where do you want to go?',
  leaveAll: 'Leave the session',
} as const;
