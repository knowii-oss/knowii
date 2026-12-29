import type { CommunityPlan, PlanAct, PlanLimit, PlanLimitName, PlanOfInstance } from '@knowii/common';

const GB = 1024 * 1024 * 1024;

export const PLANS: PlanOfInstance[] = [
  { key: 'free', name: 'Free', private: false, features: [], limits: { members: 500, team: 3, spaces: 10, storage: 2 * GB }, prices: null },
  {
    key: 'standard',
    name: 'Standard',
    private: true,
    features: ['programs', 'rooms'],
    limits: { members: null, team: 10, spaces: 30, storage: 200 * GB },
    prices: { currency: 'EUR', month: 5900, year: 59000 },
  },
  {
    key: 'plus',
    name: 'Plus',
    private: true,
    features: ['programs', 'rooms'],
    limits: { members: null, team: 50, spaces: 100, storage: 500 * GB },
    prices: { currency: 'EUR', month: 14900, year: 149000 },
  },
];

export const limitOf = (limit: PlanLimitName, used: number, most: number | null, changes: Partial<PlanLimit> = {}): PlanLimit => ({
  limit,
  used,
  most,
  of_the_plan: most,
  state: most === null ? null : 'room',
  ...changes,
});

export const actOf = (changes: Partial<PlanAct> = {}): PlanAct => ({
  kind: 'given',
  plan: { key: 'standard', name: 'Standard' },
  on: '2026-12-02',
  ends_on: '2027-06-30',
  reason: 'Pilot of the writing course',
  ...changes,
});

/**
 * A community on the first plan, with room for everything
 */
export const planOf = (changes: Partial<CommunityPlan> = {}): CommunityPlan => ({
  plan: { key: 'free', name: 'Free' },
  source: 'first',
  reason: null,
  ends_on: null,
  kept_plan: null,
  can_be_private: false,
  features: [
    { feature: 'programs', allowed: false },
    { feature: 'rooms', allowed: false },
  ],
  limits: [limitOf('members', 212, 500), limitOf('team', 1, 3), limitOf('spaces', 5, 10), limitOf('storage', 0.7 * GB, 2 * GB)],
  plans: PLANS,
  acts: [],
  ...changes,
});

/**
 * Standard, given by hand until a last day
 */
export const givenPlanOf = (changes: Partial<CommunityPlan> = {}): CommunityPlan =>
  planOf({
    plan: { key: 'standard', name: 'Standard' },
    source: 'given',
    reason: 'Pilot of the writing course',
    ends_on: '2027-06-30',
    can_be_private: true,
    features: [
      { feature: 'programs', allowed: true },
      { feature: 'rooms', allowed: true },
    ],
    limits: [limitOf('members', 842, null), limitOf('team', 4, 10), limitOf('spaces', 18, 30), limitOf('storage', 61.4 * GB, 200 * GB)],
    acts: [actOf()],
    ...changes,
  });
