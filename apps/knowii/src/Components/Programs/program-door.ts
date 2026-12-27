import type { Program, ProgramDoor, ProgramDoorGroup, ProgramInput } from '@knowii/common';
import { characterCount, MAX_GROUPS_PER_PROGRAM_DOOR, MAX_LENGTH_PROGRAM_WAY_IN_NAME, MAX_LENGTH_SPACE_URL } from '@knowii/common';
import { webAddressIn } from './web-address';

/**
 * Who can start a program, and the link for the others, while a person edits them (#1867). With "Every member", the groups and
 * the link count for nothing. They stay in the page until a save, so a person who changes their mind loses nothing
 */
export interface DoorDraft {
  who: ProgramDoor;
  groups: ProgramDoorGroup[];
  wayInName: string;
  wayInUrl: string;
}

export type DoorField = 'groups' | 'wayInName' | 'wayInUrl';

export const isDoorField = (place: string): place is DoorField => ['groups', 'wayInName', 'wayInUrl'].includes(place);

export type DoorErrors = Partial<Record<DoorField, string | undefined>>;

export const DOOR_FOR_ALL: DoorDraft = { who: 'members', groups: [], wayInName: '', wayInUrl: '' };

export const doorOf = ({ door = 'members', access_groups, way_in_name, way_in_url }: Program): DoorDraft => ({
  who: door,
  groups: access_groups ?? [],
  wayInName: way_in_name ?? '',
  wayInUrl: way_in_url ?? '',
});

export const cuidsOf = (groups: ProgramDoorGroup[]): string[] => groups.map(({ cuid }) => cuid).sort();

/**
 * The body of a save: the whole door
 */
export const doorInput = ({ who, groups, wayInName, wayInUrl }: DoorDraft): Omit<ProgramInput, 'title'> =>
  who === 'members'
    ? { door: who }
    : {
        door: who,
        access_groups: cuidsOf(groups),
        way_in_name: wayInName.trim() || null,
        way_in_url: webAddressIn(wayInUrl) ?? (wayInUrl.trim() || null),
      };

/**
 * Whether two doors are the same one for the server
 */
export const isSameDoor = (one: DoorDraft, other: DoorDraft): boolean =>
  JSON.stringify(doorInput(one)) === JSON.stringify(doorInput(other));

export const hasNobody = ({ who, groups }: DoorDraft): boolean => who === 'groups' && groups.length === 0;

/**
 * What the server would refuse, also in a draft. WARNING: aligned with ProgramInputRules.php and ProgramDoor.php
 */
export function doorErrorsOf(door: DoorDraft): DoorErrors {
  const { who, groups, wayInName, wayInUrl } = door;
  if (who === 'members') {
    return {};
  }
  const [name, url] = [wayInName.trim(), wayInUrl.trim()];
  const address = webAddressIn(url);
  const nameError =
    name === '' && url !== ''
      ? 'Write the words of the link.'
      : characterCount(name) > MAX_LENGTH_PROGRAM_WAY_IN_NAME
        ? 'This text is too long.'
        : undefined;
  const urlError =
    url === ''
      ? name === ''
        ? undefined
        : 'Write the web address of the link.'
      : address === null
        ? 'Write a web address, for example https://example.com/gold.'
        : address.length > MAX_LENGTH_SPACE_URL
          ? 'This address is too long.'
          : undefined;
  return {
    ...(groups.length > MAX_GROUPS_PER_PROGRAM_DOOR ? { groups: `Choose ${MAX_GROUPS_PER_PROGRAM_DOOR} groups at most.` } : {}),
    ...(nameError === undefined ? {} : { wayInName: nameError }),
    ...(urlError === undefined ? {} : { wayInUrl: urlError }),
  };
}

const PLACES: [RegExp, DoorField][] = [
  [/^(door|access_groups(\.\d+)?)$/, 'groups'],
  [/^way_in_name$/, 'wayInName'],
  [/^way_in_url$/, 'wayInUrl'],
];

/**
 * The refusals of the server, by the field that they are about
 */
export function refusedDoor(errors: Record<string, string[]>): DoorErrors {
  const found: DoorErrors = {};
  for (const [name, [text]] of Object.entries(errors)) {
    const field = PLACES.find(([place]) => place.test(name))?.[1];
    if (field !== undefined && text !== undefined) {
      found[field] ??= text;
    }
  }
  return found;
}

/**
 * In the order of the page
 */
export const firstDoorError = (errors: DoorErrors): [DoorField, string] | undefined =>
  (['groups', 'wayInName', 'wayInUrl'] as const).flatMap((field): [DoorField, string][] =>
    errors[field] === undefined ? [] : [[field, errors[field]]],
  )[0];

const whoIn = ({ who, groups }: DoorDraft): string =>
  who === 'members'
    ? 'Every member'
    : groups.length === 0
      ? 'No access group'
      : `Only these access groups: ${groups.map(({ name }) => name).join(', ')}`;

const linkIn = ({ who, wayInName, wayInUrl }: DoorDraft): string =>
  who === 'members' || (wayInName.trim() === '' && wayInUrl.trim() === '') ? 'no link' : `${wayInName.trim()} (${wayInUrl.trim()})`;

/**
 * What changed in the door, as lines for a person
 */
export const doorChanges = (before: DoorDraft, now: DoorDraft): { text: string; before: string }[] => [
  ...(whoIn(before) === whoIn(now) ? [] : [{ text: whoIn(now), before: whoIn(before) }]),
  ...(linkIn(before) === linkIn(now) ? [] : [{ text: `The link for the others: ${linkIn(now)}`, before: linkIn(before) }]),
];
