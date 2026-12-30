import type { CommunityPlan, PlanAct, PlanFeature, PlanLimit, PlanLimitName, PlanName, PlanOfInstance } from '@knowii/common';
import { bytesInWords, EVERYTHING_PLAN_KEY, isolate, limitInWords } from '@knowii/common';
import { STORAGE_WORDS } from './storage-words';

/**
 * The words of the plan of a community (#1910), for its owner and its admins only. The operator is "the team of this site": the team
 * alone is the team of the community
 */
export const FEATURE_NAMES: Record<PlanFeature, string> = {
  programs: 'Programs',
  cohorts: 'Cohorts of a program',
  payments: 'Offers and sales',
  rooms: 'Live rooms',
  recordings: 'Recordings and films',
  custom_domain: 'Your own web address',
  branding: 'Your own logo and colors',
};
export const PRIVATE_NAME = 'A private community, or by invitation only';

type Has = PlanFeature | 'private';

/**
 * In a sentence, after "has" and after "no"
 */
const IN_A_SENTENCE: Record<Has, [string, string]> = {
  private: ['a private or invitation-only community', 'no private or invitation-only community'],
  programs: ['programs', 'no programs'],
  cohorts: ['cohorts', 'no cohorts'],
  payments: ['sales', 'no sales'],
  rooms: ['live rooms', 'no live rooms'],
  recordings: ['recordings', 'no recordings'],
  custom_domain: ['your own web address', 'no web address of your own'],
  branding: ['your own logo and colors', 'no logo and colors of your own'],
};
const list = (words: string[]) => new Intl.ListFormat('en').format(words);

export const LIMIT_NAMES: Record<PlanLimitName, string> = { members: 'Members', team: 'Team', spaces: 'Spaces', storage: 'Storage' };

const count = (value: number) => value.toLocaleString('en');
export const usedInWords = (limit: PlanLimitName, used: number): string => (limit === 'storage' ? bytesInWords(used) : count(used));
export const mostInWords = (limit: PlanLimitName, most: number): string => (limit === 'storage' ? limitInWords(most) : count(most));
/**
 * After the number that is used: "of 10 in use"
 */
export const inUse = (limit: PlanLimitName, most: number | null): string =>
  most === null ? 'in use' : `of ${mostInWords(limit, most)} in use`;

/**
 * One line of a plan: "10 spaces", "No limit on members"
 */
export function limitLine(limit: PlanLimitName, most: number | null): string {
  if (most === null) {
    return { members: 'No limit on members', team: 'No limit on the team', spaces: 'No limit on spaces', storage: 'No limit on storage' }[
      limit
    ];
  }
  const [one, more] = {
    members: ['member', 'members'],
    team: ['admin or moderator', 'admins and moderators'],
    spaces: ['space', 'spaces'],
    storage: ['of storage', 'of storage'],
  }[limit] as [string, string];
  return `${mostInWords(limit, most)} ${most === 1 ? one : more}`;
}

const day = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
/**
 * A day of a plan, in UTC as the server counts it: "30 June 2027"
 */
export const dayInWords = (date: string): string => day.format(new Date(date));

/**
 * The name of a plan, for a sentence. A plan that the site does not have any more has its key
 */
export const planName = ({ key, name }: PlanName): string => (key === EVERYTHING_PLAN_KEY ? 'Everything' : isolate(name ?? key));

const HELP: Record<PlanLimitName, string> = {
  members: 'The owner and everybody who joined.',
  team: 'The admins and the moderators, without the owner.',
  spaces: 'Every space, of every kind.',
  storage: STORAGE_WORDS.notCounted,
};
const NEARLY_FULL: Record<PlanLimitName, string> = {
  members: 'Nothing changes until the last place is taken.',
  team: 'Nothing changes until the last place is taken.',
  spaces: 'Nothing changes until all of them are in use.',
  storage: 'Nothing changes until it is full.',
};
const FULL: Record<PlanLimitName, string> = {
  members: 'Nobody new can join. Everybody who is in stays.',
  team: 'Everybody keeps the role.',
  spaces: 'They stay as they are.',
  storage: `${STORAGE_WORDS.full}. Nothing is deleted, and everything else goes on.`,
};

/**
 * The two things of which a plan can have none. A community always has its owner, and a plan always has some storage
 */
const NO_PLACE: Partial<Record<PlanLimitName, { elsewhere: string; nowhere: string; stays: string }>> = {
  spaces: {
    elsewhere: 'New spaces are in the plan ',
    nowhere: 'No plan of this site has a place for one more space. ',
    stays: 'Every space that you have stays as it is.',
  },
  team: {
    elsewhere: 'New admins and moderators are in the plan ',
    nowhere: 'No plan of this site has a place for one more admin or moderator. ',
    stays: 'Everybody who has a role keeps it.',
  },
};

/**
 * The sentence under a limit: what it counts, or what happens near it and at it, with one thing to do. For the storage this is the
 * link to its files. Only the owner writes to the team of this site
 */
export function limitHelp({ limit, used, most, of_the_plan: ofThePlan, state }: PlanLimit, plan: CommunityPlan, isOwner: boolean): string {
  // A plan that has no place for one more does not help. WARNING: aligned with planWithMore() of PlanRefusals, and the words with its whatHelps() (PlanGateFilesTest)
  const larger = plan.plans.find(({ limits }) => limits[limit] === null || limits[limit] > used);
  const sentences: string[] = [];
  const none = NO_PLACE[limit];
  if (none !== undefined && most === 0) {
    // Nothing to be in use: the words of a refusal
    sentences.push(
      larger
        ? `${none.elsewhere}${planName(larger)}.`
        : `${none.nowhere}${isOwner ? 'Write' : 'The owner can write'} to the team of this site.`,
      ...(used === 0 ? [] : [none.stays]),
    );
  } else if (state === 'full') {
    sentences.push(limit === 'spaces' && used === 1 ? 'It stays as it is.' : FULL[limit]);
    if (limit !== 'storage') {
      sentences.push(
        larger
          ? 'For one more, you need a larger plan.'
          : `For one more, ${isOwner ? '' : 'the owner can '}write to the team of this site.`,
      );
    }
  } else {
    sentences.push(state === 'nearly_full' ? NEARLY_FULL[limit] : HELP[limit]);
  }
  // The community keeps the number of a larger plan
  if (plan.plan !== null && ofThePlan !== null && ofThePlan !== most) {
    sentences.push(`${planName(plan.plan)} has ${mostInWords(limit, ofThePlan)}.`);
  }
  return sentences.join(' ');
}

/**
 * "EUR 59", "EUR 7.50", from hundredths
 */
export const money = (hundredths: number, currency: string): string =>
  `${currency} ${(hundredths / 100).toLocaleString('en', { minimumFractionDigits: hundredths % 100 === 0 ? 0 : 2 })}`;

export const PLAN_WORDS = {
  title: 'Plan',
  yours: 'Your plan',
  see: 'See the plan',
  everything: 'Everything',
  noPlan: 'No plan now',
  source: {
    none: 'This community can use everything until it gets a plan.',
    first: 'Every community here starts with this plan. It has no last day.',
    given: 'The team of this site gave this plan to your community.',
    exemption: 'This community has everything that this site has, without a plan.',
  },
  noLastDay: 'It has no last day.',
  lastDay: (date: string) => `Its last day is ${dayInWords(date)}.`,
  keepsTitle: 'You keep what you had before',
  everySpace: 'Every kind of space',
  everybody: 'Everybody with an account can join the community',
  costsNothing: 'It costs nothing',
  noPrice: 'The team of this site gives it',
  change: 'To change your plan, write to the team of this site.',
  askTheOwner: 'The owner of this community can ask for another plan.',
  write: 'Write to the team of this site',
};

/**
 * Everything that the community keeps and that its plan does not have
 */
export function keepsInWords(plan: PlanName, { private: isPrivate, features }: NonNullable<CommunityPlan['kept_plan']>): string {
  const missing = [...(isPrivate ? (['private'] as const) : []), ...features].map((one) => IN_A_SENTENCE[one][1]);
  return `${planName(plan)} has ${list(missing)}. Your community can still use ${missing.length === 1 ? 'this' : 'all of this'}, and what it has stays as it is. Before anything stops, the owner gets an email, at least 14 days before.`;
}

/**
 * What the community can use, by its names
 */
export const allowedNames = ({ can_be_private: canBePrivate, features }: CommunityPlan): string[] => [
  PLAN_WORDS.everySpace,
  ...(canBePrivate ? [PRIVATE_NAME] : []),
  ...features.filter(({ allowed }) => allowed).map(({ feature }) => FEATURE_NAMES[feature]),
];

/**
 * What the community cannot use, each thing at the smallest plan that has it: "Standard also has programs and live rooms."
 */
export function moreInLargerPlans({ can_be_private: canBePrivate, features, plans }: CommunityPlan): string[] {
  const missing: Has[] = [
    ...(canBePrivate ? [] : (['private'] as const)),
    ...features.filter(({ allowed }) => !allowed).map((one) => one.feature),
  ];
  const smallestWith = (one: Has) => plans.find((plan) => (one === 'private' ? plan.private : plan.features.includes(one)));
  return plans
    .map((plan) => ({ plan, words: missing.filter((one) => smallestWith(one)?.key === plan.key).map((one) => IN_A_SENTENCE[one][0]) }))
    .filter(({ words }) => words.length > 0)
    .map(({ plan, words }) => `${isolate(plan.name)} also has ${list(words)}.`);
}

/**
 * What a plan has on top of the one before it, by its names
 */
export const onTopOf = (plan: PlanOfInstance, before: PlanOfInstance | undefined): string[] => [
  ...(plan.private && before?.private !== true ? [PRIVATE_NAME] : []),
  ...plan.features.filter((one) => before?.features.includes(one) !== true).map((one) => FEATURE_NAMES[one]),
];

/**
 * What the team of this site did: "Standard, until 30 June 2027". An exemption ends by its own name, because the community keeps
 * everything that it had
 */
export function actInWords({ kind, plan, ends_on: endsOn }: PlanAct): string {
  const isExemption = plan.key === EVERYTHING_PLAN_KEY;
  // planName() gives a name its own direction
  const what = planName(plan);
  const [subject, object] = isExemption ? ['The exemption', 'the exemption'] : [what, what];
  switch (kind) {
    case 'given':
      return endsOn === null ? `${what}, without a last day` : `${what}, until ${dayInWords(endsOn)}`;
    case 'changed':
      return endsOn === null ? `${subject} has no last day any more` : `The last day of ${object} is now ${dayInWords(endsOn)}`;
    case 'ended':
      return `${subject} ended`;
    case 'last_day':
      return `${subject} reached its last day`;
  }
}
