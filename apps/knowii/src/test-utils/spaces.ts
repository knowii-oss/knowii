import type { LockedSpace, NavigationSpace, NavigationSpaceGroup, Space } from '@knowii/common';

const now = new Date('2026-12-01T09:00:00Z');

export function spaceFixture(cuid: string, overrides: Partial<Space> = {}): Space {
  return {
    cuid,
    name: cuid,
    slug: cuid,
    description: '',
    emoji: '',
    type: 'discussion',
    visibility: 'members',
    posting_policy: 'members',
    position: 0,
    space_group_cuid: 'group',
    created_at: now,
    updated_at: now,
    ...overrides,
  };
}

export function lockedSpaceFixture(cuid: string, overrides: Partial<LockedSpace> = {}): LockedSpace {
  return { cuid, name: cuid, slug: cuid, emoji: '', type: 'discussion', space_group_cuid: 'group', locked: true, ...overrides };
}

export function spaceGroupFixture(spaces: NavigationSpace[]): NavigationSpaceGroup {
  return { cuid: 'group', name: 'Spaces', position: 0, created_at: now, updated_at: now, spaces };
}
