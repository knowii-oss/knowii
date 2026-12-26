import { describe, expect, it } from 'vitest';
import { MAX_GROUPS_PER_PROGRAM_DOOR, MAX_LENGTH_PROGRAM_OFFER_NAME, MAX_LENGTH_SPACE_URL } from '@knowii/common';
import { programOf } from '@/test-utils/programs';
import type { DoorDraft } from './program-door';
import { doorChanges, doorErrorsOf, doorInput, doorOf, isSameDoor, refusedDoor } from './program-door';
import { missingOf, draftOf } from './path-editor';

const [GOLD, EDITORS] = [
  { cuid: 'g2', name: 'Gold' },
  { cuid: 'g1', name: 'Editors' },
];
const door = (changes: Partial<DoorDraft> = {}): DoorDraft => ({ who: 'groups', groups: [GOLD], offerName: '', offerUrl: '', ...changes });

describe('the door of a program in the editor', () => {
  it('reads a program that says nothing about its door as one for every member', () => {
    expect(doorOf(programOf([]))).toEqual({ who: 'members', groups: [], offerName: '', offerUrl: '' });
    expect(doorOf(programOf([], { door: 'groups', access_groups: null, offer: null }))).toEqual(door({ groups: [] }));
  });

  it('sends the whole door, and only "members" for every member', () => {
    expect(doorInput(door({ groups: [GOLD, EDITORS], offerName: ' See Gold ', offerUrl: 'example.com' }))).toEqual({
      door: 'groups',
      access_groups: ['g1', 'g2'],
      offer_name: 'See Gold',
      offer_url: 'https://example.com/',
    });
    expect(doorInput(door())).toEqual({ door: 'groups', access_groups: ['g2'], offer_name: null, offer_url: null });
    expect(doorInput(door({ who: 'members', offerName: 'See Gold' }))).toEqual({ door: 'members' });
  });

  it('compares what the server would store', () => {
    expect(isSameDoor(door({ groups: [GOLD, EDITORS] }), door({ groups: [EDITORS, GOLD] }))).toBe(true);
    expect(isSameDoor(door({ who: 'members' }), door({ who: 'members', groups: [], offerName: 'x' }))).toBe(true);
    expect(isSameDoor(door(), door({ groups: [] }))).toBe(false);
    expect(isSameDoor(door(), door({ offerName: 'x' }))).toBe(false);
  });

  it.each<[string, Partial<DoorDraft>, ReturnType<typeof doorErrorsOf>]>([
    ['no link', {}, {}],
    ['a link', { offerName: 'a'.repeat(MAX_LENGTH_PROGRAM_OFFER_NAME), offerUrl: 'https://example.com' }, {}],
    [
      'long words',
      { offerName: 'a'.repeat(MAX_LENGTH_PROGRAM_OFFER_NAME + 1), offerUrl: 'https://example.com' },
      { offerName: 'This text is too long.' },
    ],
    [
      'a long address',
      { offerName: 'a', offerUrl: `https://example.com/${'a'.repeat(MAX_LENGTH_SPACE_URL)}` },
      { offerUrl: 'This address is too long.' },
    ],
    [
      'too many groups',
      { groups: Array.from({ length: MAX_GROUPS_PER_PROGRAM_DOOR + 1 }, (_, at) => ({ cuid: `g${at}`, name: `G${at}` })) },
      { groups: 'Choose 20 groups at most.' },
    ],
    ['every member', { who: 'members', offerName: 'a' }, {}],
  ])('says what is wrong: %s', (_what, changes, errors) => {
    expect(doorErrorsOf(door(changes))).toEqual(errors);
  });

  it('finds the refusals of the server by field', () => {
    expect(refusedDoor({ 'access_groups.3': ['a'], offer_name: ['b'], offer_url: ['c'], title: ['d'] })).toEqual({
      groups: 'a',
      offerName: 'b',
      offerUrl: 'c',
    });
  });

  it('needs a group before the publication. A published program that lost its last group is still saved', () => {
    const draft = draftOf(programOf([], { door: 'groups', access_groups: [], offer: null }));
    const line = (saved?: DoorDraft) => missingOf(draft, saved).find(({ at }) => at === 'groups');
    expect(line(door())).toEqual({ at: 'groups', text: 'Choose at least one group, or open the program to every member.' });
    expect(line(draft.door)).toMatchObject({ onlyToPublish: true });
  });

  it('says what changed', () => {
    expect(doorChanges(door({ who: 'members' }), door({ offerName: 'See Gold', offerUrl: 'https://example.com' }))).toEqual([
      { text: 'Only these access groups: Gold', before: 'Every member' },
      { text: 'The link for the others: See Gold (https://example.com)', before: 'no link' },
    ]);
    expect(doorChanges(door(), door({ groups: [] }))).toEqual([{ text: 'No access group', before: 'Only these access groups: Gold' }]);
    expect(doorChanges(door(), door())).toEqual([]);
  });
});
