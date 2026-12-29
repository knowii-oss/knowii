import { describe, expect, it } from 'vitest';
import type { CommunityPlan, PlanLimit } from '@knowii/common';
import { actOf, givenPlanOf, limitOf, planOf, PLANS } from './plan-fixtures';
import { actInWords, dayInWords, keepsInWords, limitHelp, limitLine, money, moreInLargerPlans, planName } from './plan-words';

const GB = 1024 * 1024 * 1024;
const plus = { key: 'plus', name: 'Plus' };
const kept = (changes: Partial<NonNullable<CommunityPlan['kept_plan']>> = {}) => ({
  key: 'all',
  name: null,
  since: '2027-03-12',
  private: true,
  features: ['programs' as const, 'rooms' as const],
  ...changes,
});

describe('the words of the plan of a community (#1910)', () => {
  it.each<[string, PlanLimit, CommunityPlan, string]>([
    ['what it counts', limitOf('team', 1, 3), planOf(), 'The admins and the moderators, without the owner.'],
    ['near it', limitOf('spaces', 8, 10, { state: 'nearly_full' }), planOf(), 'Nothing changes until all of them are in use.'],
    ['at it', limitOf('spaces', 10, 10, { state: 'full' }), planOf(), 'They stay as they are. For one more, you need a larger plan.'],
    // Nobody can follow the advice "a larger plan" on the largest one, or on a site with one plan
    [
      'at the largest number',
      limitOf('spaces', 100, 100, { state: 'full' }),
      planOf({ plan: plus }),
      'They stay as they are. For one more, write to the team of this site.',
    ],
    [
      'on the only plan',
      limitOf('team', 3, 3, { state: 'full' }),
      planOf({ plans: PLANS.slice(0, 1) }),
      'Everybody keeps the role. For one more, write to the team of this site.',
    ],
    [
      'a larger plan without a limit',
      limitOf('team', 3, 3, { state: 'full' }),
      planOf({ plans: PLANS.slice(0, 2).map((one) => ({ ...one, limits: { ...one.limits, team: one.key === 'free' ? 3 : null } })) }),
      'Everybody keeps the role. For one more, you need a larger plan.',
    ],
    ['nobody new', limitOf('members', 500, 500, { state: 'full' }), planOf(), 'Nobody new can join. Everybody who is in stays.'],
    // The page "Storage" has the same sentence
    [
      'the storage',
      limitOf('storage', 1.99 * GB, 2 * GB, { state: 'full' }),
      planOf(),
      'There is almost no room for new files. Nothing is deleted, and everything else goes on.',
    ],
    // The community keeps the number of a larger plan, also when that one is a number
    [
      'no limit, and the plan has one',
      limitOf('spaces', 14, null, { of_the_plan: 10 }),
      planOf(),
      'Every space, of every kind. Free has 10.',
    ],
    [
      'another number than the plan',
      limitOf('spaces', 29, 30, { of_the_plan: 10, state: 'nearly_full' }),
      planOf(),
      'Nothing changes until all of them are in use. Free has 10.',
    ],
    [
      'another number, at it',
      limitOf('storage', 200 * GB, 200 * GB, { of_the_plan: 2 * GB, state: 'full' }),
      planOf(),
      'There is almost no room for new files. Nothing is deleted, and everything else goes on. Free has 2 GB.',
    ],
  ])('says about a limit: %s', (_, limit, plan, words) => {
    expect(limitHelp(limit, plan)).toBe(words);
  });

  it('names each limit of a plan', () => {
    expect([limitLine('members', 500), limitLine('team', 1), limitLine('spaces', 1), limitLine('storage', 200 * GB)]).toEqual([
      '500 members',
      '1 admin or moderator',
      '1 space',
      '200 GB of storage',
    ]);
    expect([limitLine('members', null), limitLine('team', null), limitLine('spaces', null), limitLine('storage', null)]).toEqual([
      'No limit on members',
      'No limit on the team',
      'No limit on spaces',
      'No limit on storage',
    ]);
  });

  it('names everything that the community keeps and its plan does not have', () => {
    const free = { key: 'free', name: 'Free' };

    expect(keepsInWords(free, kept())).toBe(
      'Free has no private or invitation-only community, no programs, and no live rooms. Your community can still use all of this, and what it has stays as it is. Before anything stops, the owner gets an email, at least 14 days before.',
    );
    expect(keepsInWords(free, kept({ private: false, features: ['programs'] }))).toMatch(
      /^Free has no programs\. Your community can still use this,/,
    );
  });

  it('names what is missing at the smallest plan that has it, and nothing that no plan has', () => {
    expect(moreInLargerPlans(planOf())).toEqual(['Standard also has a private or invitation-only community, programs, and live rooms.']);
    expect(moreInLargerPlans(givenPlanOf())).toEqual([]);
    const steps = PLANS.map((one) => ({ ...one, features: one.key === 'plus' ? ['programs' as const] : [] }));
    expect(moreInLargerPlans(planOf({ plans: steps }))).toEqual([
      'Standard also has a private or invitation-only community.',
      'Plus also has programs.',
    ]);
  });

  it('says what the team of this site did, and never that a plan has no end', () => {
    expect([
      actInWords(actOf()),
      actInWords(actOf({ ends_on: null })),
      actInWords(actOf({ kind: 'changed' })),
      actInWords(actOf({ kind: 'changed', ends_on: null })),
      actInWords(actOf({ kind: 'ended' })),
      actInWords(actOf({ kind: 'last_day' })),
      actInWords(actOf({ plan: { key: 'all', name: null } })),
    ]).toEqual([
      'Standard, until 30 June 2027',
      'Standard, without a last day',
      'The last day of Standard is now 30 June 2027',
      'Standard has no last day any more',
      'Standard ended',
      'Standard reached its last day',
      'Everything, until 30 June 2027',
    ]);
  });

  it('gives a name its own direction, and a plan that is gone its key', () => {
    expect(planName({ key: 'grove', name: 'חורש' })).toBe('\u2068חורש\u2069');
    expect(planName({ key: 'spring-2027', name: null })).toBe('spring-2027');
    expect(limitHelp(limitOf('spaces', 14, null, { of_the_plan: 10 }), planOf({ plan: { key: 'grove', name: 'חורש' } }))).toContain(
      '\u2068חורש\u2069 has 10.',
    );
  });

  it('writes a price and a day in full', () => {
    expect([money(5900, 'EUR'), money(149000, 'EUR'), money(750, 'USD')]).toEqual(['EUR 59', 'EUR 1,490', 'USD 7.50']);
    // The day of the server, whatever the time zone of the reader
    expect(dayInWords('2027-01-01')).toBe('1 January 2027');
  });
});
