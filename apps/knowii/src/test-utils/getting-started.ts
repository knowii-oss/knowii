import type { GettingStarted, GettingStartedStep, SpaceType } from '@knowii/common';

const landing = (type: SpaceType = 'discussion', can_contribute = true): NonNullable<GettingStartedStep['space']> => ({
  cuid: 's1',
  name: 'Welcome',
  slug: 'welcome',
  type,
  can_contribute,
});

/**
 * A "Getting started" card as the server gives it: three steps with a landing space, else two. `postSpace`: the space of the
 * first post, without a word the landing space, and null when no space takes a post of the member
 */
export function gettingStartedFixture(
  done: { profile?: boolean; landing_space?: boolean; first_post?: boolean } = {},
  options: {
    space?: { type?: SpaceType; can_contribute?: boolean } | null;
    postSpace?: Partial<NonNullable<GettingStartedStep['space']>> | null;
    card?: Partial<GettingStarted>;
  } = {},
): GettingStarted {
  const steps: GettingStartedStep[] = [{ key: 'profile', done: done.profile ?? false }];
  if (options.space !== null) {
    steps.push({
      key: 'landing_space',
      done: done.landing_space ?? false,
      space: landing(options.space?.type, options.space?.can_contribute),
    });
  }
  steps.push({
    key: 'first_post',
    done: done.first_post ?? false,
    ...(options.postSpace === null ? {} : { space: { ...landing(), ...options.postSpace } }),
  });
  const doneCount = steps.filter((step) => step.done).length;

  return { state: 'open', steps, done_count: doneCount, total: steps.length, all_done: doneCount === steps.length, ...options.card };
}
