import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { AddressedPage } from './same-page';
import { addressOfNewItem, isLockedMeanwhile, isSamePage, keepsShell, PAGES_THAT_KEEP_THE_SHELL } from './same-page';

const COMMUNITY = { cuid: 'harbour', name: 'Harbour' };
const PLANS = { cuid: 'plans', name: 'Plans' };
const TALK = { cuid: 'talk', name: 'Talk' };

const pageOf = (component: string, url: string, props: Record<string, unknown>): AddressedPage => ({
  component,
  url,
  props: { auth: { user: { cuid: 'ada' } }, errors: {}, community: COMMUNITY, ...props },
});

describe('isSamePage', () => {
  it.each([
    ['a space', 'Spaces/Show', { space: PLANS }, { space: TALK }],
    ['a post', 'Posts/Show', { space: PLANS, post: { cuid: 'one' } }, { space: PLANS, post: { cuid: 'two' } }],
    ['a resource', 'Resources/Show', { space: PLANS, resource: { cuid: 'one' } }, { space: PLANS, resource: { cuid: 'two' } }],
    ['an event', 'Events/Show', { space: PLANS, event: { cuid: 'one' } }, { space: PLANS, event: { cuid: 'two' } }],
    [
      'the form of an event, after the one of a new event',
      'Events/Form',
      { space: PLANS, event: null },
      { space: PLANS, event: { cuid: 'one' } },
    ],
    ['a lesson', 'SpacePages/Show', { space: PLANS, page: { cuid: 'one' } }, { space: PLANS, page: { cuid: 'two' } }],
    ['a program', 'Programs/Show', { program: { cuid: 'one' } }, { program: { cuid: 'two' } }],
    ['a member', 'Members/Show', { member: { cuid: 'one' } }, { member: { cuid: 'two' } }],
    ['a case', 'Moderation/Show', { moderationCase: { cuid: 'one' } }, { moderationCase: { cuid: 'two' } }],
    ['a community', 'Communities/Show', {}, { community: { cuid: 'library' } }],
  ])('is false for another address that shows another item: %s', (_what, component, before, after) => {
    expect(isSamePage(pageOf(component, '/one', before), pageOf(component, '/two', after))).toBe(false);
  });

  it('is false for another legal text, which has no subject, and true for another list without one', () => {
    expect(isSamePage(pageOf('Legal/Show', '/terms', {}), pageOf('Legal/Show', '/privacy', {}))).toBe(false);
    expect(isSamePage(pageOf('Legal/Show', '/terms', {}), pageOf('Legal/Show', '/terms#limits', {}))).toBe(true);
    expect(isSamePage(pageOf('Events/Index', '/events', {}), pageOf('Events/Index', '/events/past', {}))).toBe(true);
  });

  it('is false for another component', () => {
    expect(isSamePage(pageOf('Spaces/Locked', '/plans', { space: PLANS }), pageOf('Spaces/Show', '/plans', { space: PLANS }))).toBe(false);
  });

  it('is true for the same path, whatever a reload brings', () => {
    const before = pageOf('SpacePages/Show', '/plans/page/one', { space: PLANS, page: { cuid: 'one' }, next: { cuid: 'two' }, quiz: null });
    const after = pageOf('SpacePages/Show', '/plans/page/one#comments', {
      space: { ...PLANS, name: 'Plans of 2027' },
      page: { cuid: 'one' },
      next: { cuid: 'three' },
      quiz: { cuid: 'quiz' },
    });
    expect(isSamePage(before, after)).toBe(true);
    // Another tab, another search
    expect(
      isSamePage(pageOf('Spaces/Show', '/plans', { space: PLANS }), pageOf('Spaces/Show', '/plans?scope=past', { space: PLANS })),
    ).toBe(true);
  });

  it('is true for a new address of the same item', () => {
    const before = pageOf('Posts/Show', '/plans/post/hello', { space: PLANS, post: { cuid: 'one', title: 'Hello' } });
    const after = pageOf('Posts/Show', `${window.location.origin}/plans/post/deleted-one`, {
      space: PLANS,
      post: { cuid: 'one', title: '' },
    });
    expect(isSamePage(before, after)).toBe(true);
  });

  it('is true for the address that a new item got at its first save, and for no other item', () => {
    const fresh = pageOf('Programs/Edit', '/programs/new', { program: null });
    const saved = pageOf('Programs/Edit', '/program/one/edit', { program: { cuid: 'one' } });
    expect(isSamePage(fresh, saved)).toBe(false);

    addressOfNewItem('/programs/new', `${window.location.origin}/program/one/edit`);
    expect(isSamePage(fresh, saved)).toBe(true);
    expect(isSamePage(fresh, pageOf('Programs/Edit', '/program/two/edit', { program: { cuid: 'two' } }))).toBe(false);
    expect(isSamePage(fresh, { ...saved, component: 'Programs/Show' })).toBe(false);
  });
});

describe('isLockedMeanwhile', () => {
  it('is true for the lock page at the address of the page that was open, whatever its search', () => {
    const lesson = pageOf('SpacePages/Preview', '/plans/page/one?program=notes', { page: { cuid: 'one' } });
    const locked = pageOf('Spaces/Locked', '/plans/page/one', { space: PLANS });
    expect(isLockedMeanwhile(lesson, locked)).toBe(true);
    // The person went there: the router chooses the place
    expect(isLockedMeanwhile(lesson, { ...locked, url: '/plans' })).toBe(false);
    // It was there already, or the access came
    expect(isLockedMeanwhile(locked, locked)).toBe(false);
    expect(isLockedMeanwhile(locked, lesson)).toBe(false);
    expect(isLockedMeanwhile(lesson, { ...lesson, component: 'SpacePages/Show' })).toBe(false);
  });
});

describe('keepsShell', () => {
  it('is true between two spaces of one community, and false for another community or another kind of page', () => {
    const plans = pageOf('Spaces/Show', '/plans', { space: PLANS });
    const talk = pageOf('Spaces/Show', '/talk', { space: TALK });
    expect(keepsShell(plans, talk)).toBe(true);
    expect(keepsShell(plans, { ...talk, props: { ...talk.props, community: { cuid: 'library' } } })).toBe(false);
    expect(keepsShell(plans, pageOf('Spaces/Locked', '/talk', { space: TALK }))).toBe(false);
    expect(keepsShell(pageOf('Posts/Show', '/one', { post: PLANS }), pageOf('Posts/Show', '/two', { post: TALK }))).toBe(false);
  });

  // What the component of such a page holds itself would stay between two spaces: its state is in the content of the shell
  it.each([...PAGES_THAT_KEEP_THE_SHELL])('%s holds no state above the shell', (name) => {
    const source = readFileSync(`${import.meta.dirname}/Pages/${name}.tsx`, 'utf8');

    expect(source).toContain('<CommunityShell');
    expect(source).not.toMatch(/\buse(State|Ref|Reducer)\b/);
  });
});
