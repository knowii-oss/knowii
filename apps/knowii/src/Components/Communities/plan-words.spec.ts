import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CommunityPlan, PlanLimit, PlanOfInstance } from '@knowii/common';
import { PLAN_FEATURES } from '@knowii/common';
import { actOf, givenPlanOf, limitOf, planOf, PLANS } from './plan-fixtures';
import {
  actInWords,
  allowedNames,
  dayInWords,
  keepsInWords,
  limitHelp,
  limitLine,
  money,
  moreInLargerPlans,
  onTopOf,
  planName,
} from './plan-words';

const GB = 1024 * 1024 * 1024;
const forest = { key: 'forest', name: 'Forest' };
const kept = (changes: Partial<NonNullable<CommunityPlan['kept_plan']>> = {}) => ({
  key: 'all',
  name: null,
  since: '2027-03-12',
  private: true,
  features: ['programs' as const, 'rooms' as const],
  ...changes,
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.resetModules();
});

describe('the words of the plan of a community (#1910)', () => {
  it.each<[string, PlanLimit, CommunityPlan, string]>([
    ['what it counts', limitOf('team', 1, 3), planOf(), 'The admins and the moderators, without the owner.'],
    ['near it', limitOf('spaces', 8, 10, { state: 'nearly_full' }), planOf(), 'Nothing changes until all of them are in use.'],
    [
      'members, near it',
      limitOf('members', 461, 500, { state: 'nearly_full' }),
      planOf(),
      'Nothing changes until the last place is taken.',
    ],
    ['the team, near it', limitOf('team', 8, 10, { state: 'nearly_full' }), planOf(), 'Nothing changes until the last place is taken.'],
    ['the storage, near it', limitOf('storage', 1.7 * GB, 2 * GB, { state: 'nearly_full' }), planOf(), 'Nothing changes until it is full.'],
    ['at it', limitOf('spaces', 10, 10, { state: 'full' }), planOf(), 'They stay as they are. For one more, you need a larger plan.'],
    [
      'at it, with the owner alone',
      limitOf('members', 1, 1, { state: 'full' }),
      planOf(),
      'Nobody new can join. Everybody who is in stays. For one more, you need a larger plan.',
    ],
    ['at it, with one', limitOf('spaces', 1, 1, { state: 'full' }), planOf(), 'It stays as it is. For one more, you need a larger plan.'],
    // Nobody can follow the advice "a larger plan" on the largest one, or on a site with one plan
    [
      'at the largest number',
      limitOf('spaces', 100, 100, { state: 'full' }),
      planOf({ plan: forest }),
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
      planOf({ plans: PLANS.slice(0, 2).map((one) => ({ ...one, limits: { ...one.limits, team: one.key === 'acorn' ? 3 : null } })) }),
      'Everybody keeps the role. For one more, you need a larger plan.',
    ],
    [
      'nobody new',
      limitOf('members', 500, 500, { state: 'full' }),
      planOf(),
      'Nobody new can join. Everybody who is in stays. For one more, you need a larger plan.',
    ],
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
      'Every space, of every kind. Acorn has 10.',
    ],
    [
      'another number than the plan',
      limitOf('spaces', 29, 30, { of_the_plan: 10, state: 'nearly_full' }),
      planOf(),
      'Nothing changes until all of them are in use. Acorn has 10.',
    ],
    [
      'another number, at it',
      limitOf('storage', 200 * GB, 200 * GB, { of_the_plan: 2 * GB, state: 'full' }),
      planOf(),
      'There is almost no room for new files. Nothing is deleted, and everything else goes on. Acorn has 2 GB.',
    ],
  ])('says about a limit: %s', (_, limit, plan, words) => {
    expect(limitHelp(limit, plan, true)).toBe(words);
  });

  it('tells an admin that the owner writes to the team of this site', () => {
    const full = limitOf('spaces', 100, 100, { state: 'full' });

    expect(limitHelp(full, planOf({ plan: forest }), false)).toBe(
      'They stay as they are. For one more, the owner can write to the team of this site.',
    );
    // A larger plan is the same news for both
    expect(limitHelp(limitOf('spaces', 10, 10, { state: 'full' }), planOf(), false)).toBe(
      'They stay as they are. For one more, you need a larger plan.',
    );
  });

  it('says where new spaces are when the plan has none, as the settings do', () => {
    const none = (used: number) => limitOf('spaces', used, 0, { state: 'full' });
    const plans = PLANS.map((one) => ({ ...one, limits: { ...one.limits, spaces: one.key === 'acorn' ? 0 : one.limits.spaces } }));

    expect(limitHelp(none(0), planOf({ plans }), true)).toBe('New spaces are in the plan Oak.');
    expect(limitHelp(none(2), planOf({ plans }), false)).toBe('New spaces are in the plan Oak. Every space that you have stays as it is.');
    // No plan has a place for one more
    const nowhere = plans.map((one) => ({ ...one, limits: { ...one.limits, spaces: 0 } }));
    expect(limitHelp(none(0), planOf({ plans: nowhere }), true)).toBe(
      'No plan of this site has a place for one more space. Write to the team of this site.',
    );
    expect(limitHelp(none(2), planOf({ plans: nowhere }), false)).toBe(
      'No plan of this site has a place for one more space. The owner can write to the team of this site. Every space that you have stays as it is.',
    );
  });

  it('says where a new admin or moderator is when the plan has no team, as the settings do', () => {
    const none = (used: number) => limitOf('team', used, 0, { state: 'full' });
    const plans = PLANS.map((one) => ({ ...one, limits: { ...one.limits, team: one.key === 'acorn' ? 0 : one.limits.team } }));

    expect(limitHelp(none(0), planOf({ plans }), true)).toBe('New admins and moderators are in the plan Oak.');
    expect(limitHelp(none(2), planOf({ plans }), false)).toBe(
      'New admins and moderators are in the plan Oak. Everybody who has a role keeps it.',
    );
    const nowhere = plans.map((one) => ({ ...one, limits: { ...one.limits, team: 0 } }));
    expect(limitHelp(none(2), planOf({ plans: nowhere }), true)).toBe(
      'No plan of this site has a place for one more admin or moderator. Write to the team of this site. Everybody who has a role keeps it.',
    );
    expect(limitHelp(none(0), planOf({ plans: nowhere }), false)).toBe(
      'No plan of this site has a place for one more admin or moderator. The owner can write to the team of this site.',
    );
  });

  it('names a larger plan only when it has a place for one more', () => {
    const plans = PLANS.map((one) => ({ ...one, limits: { ...one.limits, spaces: 12 } }));
    const over = (used: number) => limitHelp(limitOf('spaces', used, 10, { state: 'full' }), planOf({ plans }), true);

    expect(over(11)).toBe('They stay as they are. For one more, you need a larger plan.');
    expect(over(12)).toBe('They stay as they are. For one more, write to the team of this site.');
  });

  it('names each limit of a plan', () => {
    expect([limitLine('members', 1500), limitLine('team', 1), limitLine('spaces', 1), limitLine('storage', 200 * GB)]).toEqual([
      '1,500 members',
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
    const acorn = { key: 'acorn', name: 'Acorn' };

    expect(keepsInWords(acorn, kept())).toBe(
      'Acorn has no private or invitation-only community, no programs, and no live rooms. Your community can still use all of this, and what it has stays as it is. Before anything stops, the owner gets an email, at least 14 days before.',
    );
    expect(keepsInWords(acorn, kept({ private: false, features: ['programs'] }))).toMatch(
      /^Acorn has no programs\. Your community can still use this,/,
    );
  });

  it('names what is missing at the smallest plan that has it, and nothing that no plan has', () => {
    expect(moreInLargerPlans(planOf())).toEqual(['Oak also has a private or invitation-only community, programs, and live rooms.']);
    expect(moreInLargerPlans(givenPlanOf())).toEqual([]);
    const steps = PLANS.map((one) => ({ ...one, features: one.key === 'forest' ? ['programs' as const] : [] }));
    expect(moreInLargerPlans(planOf({ plans: steps }))).toEqual([
      'Oak also has a private or invitation-only community.',
      'Forest also has programs.',
    ]);
  });

  it('has the right words for each feature, on its own and in a sentence', () => {
    const features = [...PLAN_FEATURES];
    const none = planOf({ features: features.map((feature) => ({ feature, allowed: false })) });
    const [first, , larger] = PLANS as [PlanOfInstance, PlanOfInstance, PlanOfInstance];
    const everything = { ...larger, features };

    expect(onTopOf(everything, first)).toEqual([
      'A private community, or by invitation only',
      'Programs',
      'Cohorts of a program',
      'Offers and sales',
      'Live rooms',
      'Recordings and films',
      'Your own web address',
      'Your own logo and colors',
    ]);
    expect(allowedNames({ ...none, can_be_private: true, features: features.map((feature) => ({ feature, allowed: true })) })).toEqual([
      'Every kind of space',
      ...onTopOf(everything, undefined),
    ]);
    expect(moreInLargerPlans({ ...none, plans: [first, everything] })).toEqual([
      'Forest also has a private or invitation-only community, programs, cohorts, sales, live rooms, recordings, your own web address, and your own logo and colors.',
    ]);
    expect(keepsInWords(forest, kept({ features }))).toContain(
      ' has no private or invitation-only community, no programs, no cohorts, no sales, no live rooms, no recordings, no web address of your own, and no logo and colors of your own. ',
    );
  });

  it('says what the team of this site did, and never that a plan has no end', () => {
    expect([
      actInWords(actOf()),
      actInWords(actOf({ ends_on: null })),
      actInWords(actOf({ kind: 'changed' })),
      actInWords(actOf({ kind: 'changed', ends_on: null })),
      actInWords(actOf({ kind: 'ended' })),
      actInWords(actOf({ kind: 'last_day' })),
    ]).toEqual([
      'Oak, until 30 June 2027',
      'Oak, without a last day',
      'The last day of Oak is now 30 June 2027',
      'Oak has no last day any more',
      'Oak ended',
      'Oak reached its last day',
    ]);
  });

  it('never says that everything ended: an exemption did', () => {
    const plan = { key: 'all', name: null };

    expect([
      actInWords(actOf({ plan })),
      actInWords(actOf({ plan, ends_on: null })),
      actInWords(actOf({ plan, kind: 'changed' })),
      actInWords(actOf({ plan, kind: 'changed', ends_on: null })),
      actInWords(actOf({ plan, kind: 'ended' })),
      actInWords(actOf({ plan, kind: 'last_day' })),
    ]).toEqual([
      'Everything, until 30 June 2027',
      'Everything, without a last day',
      'The last day of the exemption is now 30 June 2027',
      'The exemption has no last day any more',
      'The exemption ended',
      'The exemption reached its last day',
    ]);
  });

  it('gives a name its own direction, and a plan that is gone its key', () => {
    expect(planName({ key: 'grove', name: 'חורש' })).toBe('\u2068חורש\u2069');
    expect(planName({ key: 'spring-2027', name: null })).toBe('spring-2027');
    expect(limitHelp(limitOf('spaces', 14, null, { of_the_plan: 10 }), planOf({ plan: { key: 'grove', name: 'חורש' } }), true)).toContain(
      '\u2068חורש\u2069 has 10.',
    );
    expect(moreInLargerPlans(planOf({ plans: PLANS.map((one) => ({ ...one, name: 'חורש' })) }))[0]).toMatch(/^\u2068חורש\u2069 also has /);
  });

  it('writes a price and a day in full', () => {
    expect([money(5900, 'EUR'), money(149000, 'EUR'), money(750, 'USD')]).toEqual(['EUR 59', 'EUR 1,490', 'USD 7.50']);
    expect(dayInWords('2027-01-01')).toBe('1 January 2027');
  });

  it('says the day of the server to a reader in each time zone', async () => {
    for (const zone of ['America/New_York', 'Pacific/Auckland']) {
      vi.stubEnv('TZ', zone);
      vi.resetModules();
      // The time zone of this test is really another one
      expect(new Date('2027-01-01T00:00:00Z').getHours(), zone).not.toBe(0);
      expect((await import('./plan-words')).dayInWords('2027-01-01'), zone).toBe('1 January 2027');
    }
  });
});
