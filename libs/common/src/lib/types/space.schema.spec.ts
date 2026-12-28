import { accessChangeOnMove, openingAccessGroups, spaceGroupHasAccessGroups } from './access-group.schema';
import type { AccessGroup } from './access-group.schema';
import {
  createSpaceFormWithGroupsSchema,
  isLockedSpace,
  lockedSpaceEmoji,
  lockedSpaceSchema,
  moveItem,
  navigationSpaceGroupSchema,
  navigationSpaceSchema,
  SPACE_TYPE_LABELS,
  spaceFormSchema,
  spaceFormWithGroupsSchema,
  spaceSchema,
} from './space.schema';

describe('moveItem', () => {
  it('moves an item one step up or down', () => {
    expect(moveItem(['a', 'b', 'c'], 0, 1)).toEqual(['b', 'a', 'c']);
    expect(moveItem(['a', 'b', 'c'], 2, -1)).toEqual(['a', 'c', 'b']);
  });

  it('keeps the list when the move goes out of bounds', () => {
    const items = ['a', 'b'];
    expect(moveItem(items, 0, -1)).toEqual(['a', 'b']);
    expect(moveItem(items, 1, 1)).toEqual(['a', 'b']);
    expect(moveItem(items, 1, 1)).not.toBe(items);
  });
});

describe('spaceFormSchema', () => {
  const valid = {
    name: 'Announcements',
    description: '',
    emoji: '📣',
    type: 'discussion',
    visibility: 'public',
    posting_policy: 'moderators',
    space_group_cuid: 'abc',
    access_groups: [] as string[],
    url: '',
    comments_enabled: false,
  };

  it('accepts a valid space', () => {
    expect(spaceFormSchema.safeParse(valid).success).toBe(true);
    expect(spaceFormSchema.safeParse({ ...valid, emoji: '' }).success).toBe(true);
  });

  it('rejects text as an emoji, an unknown type and a missing group', () => {
    expect(spaceFormSchema.safeParse({ ...valid, emoji: 'hi' }).success).toBe(false);
    expect(spaceFormSchema.safeParse({ ...valid, type: 'forum' }).success).toBe(false);
    expect(spaceFormSchema.safeParse({ ...valid, space_group_cuid: '' }).success).toBe(false);
  });

  it('needs an access group for a groups space (#1241)', () => {
    expect(spaceFormWithGroupsSchema.safeParse({ ...valid, visibility: 'groups' }).success).toBe(false);
    expect(spaceFormWithGroupsSchema.safeParse({ ...valid, visibility: 'groups', access_groups: ['g1'] }).success).toBe(true);
    expect(spaceFormWithGroupsSchema.safeParse({ ...valid, visibility: 'members' }).success).toBe(true);
  });

  it('accepts a groups space without a group of its own when its space group has one (#1422)', () => {
    const schema = createSpaceFormWithGroupsSchema((cuid) => cuid === 'sg1');
    const groups = { ...valid, visibility: 'groups' };
    expect(schema.safeParse({ ...groups, space_group_cuid: 'sg1' }).success).toBe(true);
    expect(schema.safeParse({ ...groups, space_group_cuid: 'sg2' }).success).toBe(false);
    expect(schema.safeParse({ ...groups, space_group_cuid: 'sg2', access_groups: ['g1'] }).success).toBe(true);
  });

  it('needs an http or https URL for a link space (#1294)', () => {
    const link = { ...valid, type: 'link' };
    expect(spaceFormWithGroupsSchema.safeParse(link).success).toBe(false);
    expect(spaceFormWithGroupsSchema.safeParse({ ...link, url: 'ftp://example.com' }).success).toBe(false);
    expect(spaceFormWithGroupsSchema.safeParse({ ...link, url: 'https://shop.example.com' }).success).toBe(true);
    // The other types ignore the field
    expect(spaceFormWithGroupsSchema.safeParse(valid).success).toBe(true);
  });
});

describe('access groups and space groups (#1422)', () => {
  const group = (cuid: string, name: string, spaceGroups: string[]): AccessGroup => ({
    cuid,
    name,
    description: '',
    for_new_members: false,
    created_at: '',
    space_groups: spaceGroups.map((spaceGroup) => ({ cuid: spaceGroup, name: spaceGroup })),
  });
  const groups = [group('g1', 'Alumni', ['sg1']), group('g2', 'Paid members', ['sg1', 'sg2']), group('g3', 'Team', [])];

  it('tells where each opening group comes from', () => {
    expect(openingAccessGroups(groups, ['g2', 'g3'], 'sg1')).toEqual([
      { cuid: 'g1', name: 'Alumni', sources: ['space_group'] },
      { cuid: 'g2', name: 'Paid members', sources: ['space', 'space_group'] },
      { cuid: 'g3', name: 'Team', sources: ['space'] },
    ]);
    expect(openingAccessGroups(groups, [], 'sg3')).toEqual([]);
    expect(spaceGroupHasAccessGroups(groups, 'sg2')).toBe(true);
    expect(spaceGroupHasAccessGroups(groups, 'sg3')).toBe(false);
  });

  it('names the groups that gain and lose a space when it moves', () => {
    const change = accessChangeOnMove(groups, { directCuids: [], spaceGroupCuid: 'sg1' }, { directCuids: [], spaceGroupCuid: 'sg2' });
    expect(change.gain).toEqual([]);
    expect(change.lose.map((item) => item.name)).toEqual(['Alumni']);

    // A group of the space itself stays, whatever the space group
    const kept = accessChangeOnMove(groups, { directCuids: ['g1'], spaceGroupCuid: 'sg1' }, { directCuids: ['g1'], spaceGroupCuid: 'sg3' });
    expect(kept.lose.map((item) => item.name)).toEqual(['Paid members']);
    expect(kept.gain).toEqual([]);

    const gained = accessChangeOnMove(groups, { directCuids: [], spaceGroupCuid: 'sg3' }, { directCuids: [], spaceGroupCuid: 'sg2' });
    expect(gained.gain.map((item) => item.name)).toEqual(['Paid members']);
  });
});

describe('the markers of the navigation (#1476)', () => {
  const base = {
    cuid: 's1',
    name: 'News',
    slug: 'news',
    description: '',
    emoji: '',
    type: 'discussion',
    visibility: 'members',
    posting_policy: 'members',
    position: 0,
    space_group_cuid: 'g1',
    created_at: '2026-11-01T10:00:00Z',
    updated_at: '2026-11-01T10:00:00Z',
  };

  it('holds has_new and the level for a member, and neither for a visitor', () => {
    expect(spaceSchema.parse({ ...base, has_new: true, notification_level: 'all' })).toMatchObject({
      has_new: true,
      notification_level: 'all',
    });
    const visitor = spaceSchema.parse(base);
    expect(visitor.has_new).toBeUndefined();
    expect(visitor.notification_level).toBeUndefined();
  });

  it('refuses an unknown level', () => {
    expect(spaceSchema.safeParse({ ...base, notification_level: 'loud' }).success).toBe(false);
  });
});

describe('the entries of the navigation (#1421, ADR 0082)', () => {
  const readable = {
    cuid: 's1',
    name: 'News',
    slug: 'news',
    description: '',
    emoji: '',
    type: 'discussion',
    visibility: 'members',
    posting_policy: 'members',
    position: 0,
    space_group_cuid: 'g1',
    locked: false,
    created_at: '2026-11-01T10:00:00Z',
    updated_at: '2026-11-01T10:00:00Z',
  };
  const locked = {
    cuid: 's2',
    name: 'Advanced course',
    slug: 'advanced-course',
    emoji: '🎓',
    type: 'course',
    space_group_cuid: 'g1',
    locked: true,
  };

  it('reads a space that the reader reads and the locked shape of a space, and tells them apart', () => {
    const group = navigationSpaceGroupSchema.parse({
      cuid: 'g1',
      name: 'Learn',
      position: 0,
      created_at: '2026-11-01T10:00:00Z',
      updated_at: '2026-11-01T10:00:00Z',
      spaces: [readable, locked],
    });

    const [first, second] = group.spaces ?? [];
    expect(first && isLockedSpace(first)).toBe(false);
    expect(second && isLockedSpace(second)).toBe(true);
    expect(second).toEqual(locked);
  });

  it('refuses a locked entry with a field of a space that the reader reads', () => {
    expect(lockedSpaceSchema.safeParse({ ...locked, description: 'Only for the buyers' }).success).toBe(false);
    expect(navigationSpaceSchema.safeParse({ ...locked, description: 'Only for the buyers' }).success).toBe(false);
  });

  it('keeps a space without the field locked valid', () => {
    const withoutLocked: Record<string, unknown> = { ...readable };
    delete withoutLocked['locked'];
    expect(spaceSchema.safeParse(withoutLocked).success).toBe(true);
    expect(spaceSchema.safeParse({ ...readable, locked: true }).success).toBe(false);
  });
});

describe('lockedSpaceEmoji (#1421, design 6.1)', () => {
  it('gives the emoji of the space, else the emoji of its type', () => {
    expect(lockedSpaceEmoji({ emoji: '🧭', type: 'course' })).toBe('🧭');
    expect(lockedSpaceEmoji({ emoji: '', type: 'course' })).toBe('🎓');
    expect(lockedSpaceEmoji({ emoji: '', type: 'chat' })).toBe('⚡');
  });

  it('gives no emoji to a link space without one: a locked entry never says that it opens a page outside Knowii', () => {
    expect(lockedSpaceEmoji({ emoji: '', type: 'link' })).toBe('');
    expect(lockedSpaceEmoji({ emoji: '🛒', type: 'link' })).toBe('🛒');
  });
});

describe('SPACE_TYPE_LABELS', () => {
  it('says that a resources space holds links of any kind (#1592)', () => {
    expect(SPACE_TYPE_LABELS.resources.description).toBe('Useful links: articles, videos, books, tools');
  });
});
