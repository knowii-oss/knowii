import { describe, expect, it } from 'vitest';
import type { Community, Space } from '@knowii/common';
import cases from '../../../../../tests/Fixtures/readers.json';
import type { Readers } from './readers';
import { readersOf } from './readers';

/*
 * Who reads a text (#1581). WARNING: the table of cases is the one of ReadersTableTest.php, which asks the policies of the server who
 * reads each text. A rule that changes on one side fails here or there.
 */

interface Case {
  text: string;
  free?: 'lesson' | 'page';
  pass_mark?: number;
  answered?: boolean;
  state?: string;
  show_locked?: boolean;
  community: [string, string];
  space: [string, string];
  says: string;
  reads: string[];
}

const EVERY_READER = ['visitor', 'account', 'member', 'member with access', 'moderator without access', 'admin', 'owner'];

// What each answer promises, in the people of the table
const PROMISES: Record<Exclude<Readers['who'], 'after_quiz'>, string[]> = {
  only_you: ['owner'],
  members: EVERY_READER.slice(2),
  access: ['member with access', 'admin', 'owner'],
  accounts: EVERY_READER.slice(1),
  internet: EVERY_READER,
};

const askFor = ({ text, free, pass_mark = 0, show_locked = false, community, space }: Case) =>
  readersOf(
    { name: 'Balcony Garden', visibility: community[0], join_policy: community[1] } as Community,
    { type: space[0], visibility: space[1], show_locked } as Space,
    // As the forms ask: the mark is about the text of the page, the quiz is about its comments
    { free: text === 'page' ? free : null, afterQuiz: text === 'comment of a lesson' && pass_mark > 0 },
  );

describe.each(Object.entries(cases as unknown as Record<string, Case>))('the readers of %s', (_name, row) => {
  it('are the ones of the table', () => {
    const readers = askFor(row);
    expect(readers && `${readers.who}${readers.anyoneCanJoin ? '_and_open' : ''}`).toBe(row.says);
    expect(readers?.community).toBe('Balcony Garden');
    // Only in a space with access groups is one text for more people than its space
    expect(readers?.free ?? null).toBe(row.text === 'page' && row.space[1] === 'groups' ? (row.free ?? null) : null);
  });

  it('are the people who read it', () => {
    const who = askFor(row)?.who as Readers['who'];
    if (who === 'after_quiz') {
      // Never more than it says: nobody outside the community, and a member only after an answer
      expect(row.reads).not.toContain('visitor');
      expect(row.reads).not.toContain('account');
      expect(row.reads.includes('member') || row.reads.includes('member with access')).toBe(row.answered === true);
    } else if (row.state === 'draft') {
      // The sentence speaks of the moment after "Publish"
      expect(PROMISES[who]).toEqual(expect.arrayContaining(row.reads));
    } else {
      expect(row.reads).toEqual(PROMISES[who]);
    }
  });
});

describe('the readers of a space', () => {
  const community = { name: 'Balcony Garden', visibility: 'private', join_policy: 'open' } as Community;
  const space = { type: 'discussion', visibility: 'members' } as Space;

  it('are not known without the data: no sentence is better than a wrong one', () => {
    const { visibility: _community, ...noCommunity } = community;
    const { visibility: _space, ...noSpace } = space;
    const { join_policy: _join, ...noJoinPolicy } = community;
    expect(readersOf(noCommunity as Community, space)).toBeNull();
    expect(readersOf(community, noSpace as Space)).toBeNull();
    expect(readersOf(noJoinPolicy as Community, space)).toBeNull();
    expect(readersOf(community, { ...space, visibility: 'later' } as unknown as Space)).toBeNull();
    // Whether anyone can join says something about the members only
    expect(readersOf(noJoinPolicy as Community, { ...space, visibility: 'groups' } as Space)?.who).toBe('access');
    expect(readersOf(noJoinPolicy as Community, { ...space, visibility: 'public' } as Space)?.who).toBe('internet');
  });

  it('are more than the members of today in a private community that anyone can join', () => {
    expect(readersOf(community, space)?.anyoneCanJoin).toBe(true);
  });

  it('are one person in a personal community, also at a quiz with a grade', () => {
    expect(readersOf({ ...community, visibility: 'personal' }, { ...space, type: 'course' }, { afterQuiz: true })?.who).toBe('only_you');
  });

  it('are the same for a manager, who gets the names of the access groups, and for a member, who does not', () => {
    const groups = { ...space, visibility: 'groups' } as Space;
    const asManager = { ...groups, access_groups: [{ cuid: 'g1', name: 'Paid since May' }], show_locked: true } as Space;
    expect(readersOf(community, asManager)).toEqual(readersOf(community, groups));
    expect(JSON.stringify(readersOf(community, asManager))).not.toContain('Paid');
  });
});
