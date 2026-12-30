import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import type { ApiResult, CommunityMember, CommunityRole, Paginated } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { useMembersToChoose } from './use-members-to-choose';

type Answer = ApiResult<Paginated<CommunityMember>>;

const member = (cuid: string, role: CommunityRole = 'member'): CommunityMember => ({
  cuid,
  name: cuid,
  username: cuid,
  headline: '',
  role,
  member_since: '2026-11-01T10:00:00.000000Z',
  tags: [],
  in_member_list: true,
});

const page = (items: CommunityMember[], nextOffset: number | null = null): Answer => ({
  ok: true,
  message: '',
  data: { items, pagination: { nextOffset } as Paginated<CommunityMember>['pagination'] },
});

const refused: Answer = { ok: false, status: 500, message: 'We could not load the members.', errors: {} };

// The first page of a community with more people than one page holds
const LARGE = page([member('olivia', 'owner'), member('alan', 'admin'), member('ursula')], 100);

describe('useMembersToChoose', () => {
  const list = vi.spyOn(knowiiApiClient.communities.members, 'list');

  beforeEach(() => {
    vi.useFakeTimers();
    list
      .mockReset()
      .mockImplementation((_community, _limit, _offset, search) =>
        Promise.resolve(search === undefined ? LARGE : page([member('olivia', 'owner'), member(`found-${search}`)])),
      );
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  /**
   * The time goes on, and every answer that is there is read
   */
  const wait = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));

  const start = async (props: { open?: boolean; refreshKey?: number; query?: string } = {}) => {
    const all = { communityCuid: 'c1', open: true, refreshKey: 0, query: '', ...props };
    const view = renderHook((now: typeof all) => useMembersToChoose(now), { initialProps: all });
    await wait();
    const change = async (next: Partial<typeof all>, ms = 150) => {
      view.rerender(Object.assign(all, next));
      await wait(ms);
    };
    return { now: () => view.result.current, names: () => view.result.current.people?.map((person) => person.cuid), change };
  };

  it('asks for the most people of one page, and leaves the owner out, also of a search', async () => {
    const { names, change } = await start();
    expect(list).toHaveBeenCalledExactlyOnceWith('c1', 100, 0);
    expect(names()).toEqual(['alan', 'ursula']);

    await change({ query: 'zoe' });
    expect(names()).toEqual(['alan', 'ursula', 'found-zoe']);
  });

  it('asks nothing while it is not open', async () => {
    const { now } = await start({ open: false });
    expect(list).not.toHaveBeenCalled();
    expect(now().people).toBeNull();
  });

  it('asks the server one time when the typing stops, without the spaces around the words', async () => {
    const { now, change } = await start();
    list.mockClear();
    for (const query of ['z', 'zo', ' zoe ']) {
      await change({ query }, 100);
    }
    expect(list).not.toHaveBeenCalled();
    expect(now().isSearching).toBe(true);

    await wait(50);
    expect(list).toHaveBeenCalledExactlyOnceWith('c1', 100, 0, 'zoe');
    expect(now().isSearching).toBe(false);
    expect(now().isFound('found-zoe', ' zoe ')).toBe(true);
  });

  it('asks nothing when the words go again before the typing stops', async () => {
    const { change } = await start();
    list.mockClear();
    await change({ query: 'zoe' }, 100);
    await change({ query: '' }, 500);
    expect(list).not.toHaveBeenCalled();
  });

  it('reads the answer of the words of now only, whatever comes later', async () => {
    const answers: Record<string, (answer: Answer) => void> = {};
    list.mockImplementation((_community, _limit, _offset, search) =>
      search === undefined ? Promise.resolve(LARGE) : new Promise((resolve) => (answers[search] = resolve)),
    );
    const { now, names, change } = await start();
    await change({ query: 'old' });
    await change({ query: 'new' });
    answers['new']?.(page([member('nele')]));
    await wait();
    answers['old']?.(page([member('otto')]));
    await wait();

    expect(names()).toEqual(['alan', 'ursula', 'nele']);
    expect(now().isSearching).toBe(false);
    // Found for these words, and for no other ones
    expect([now().isFound('nele', 'new'), now().isFound('otto', 'new'), now().isFound('nele', 'old')]).toEqual([true, false, false]);
  });

  it('says that a search did not work, until the words change', async () => {
    const { now, names, change } = await start();
    list.mockResolvedValueOnce(refused);
    await change({ query: 'broken' });
    expect(now().searchError).toBe('We could not load the members.');
    expect(names()).toEqual(['alan', 'ursula']);

    await change({ query: 'zoe' }, 0);
    expect(now().searchError).toBeUndefined();
  });

  it('loads the first page again when the members change, and keeps the person that a search found', async () => {
    const { names, change } = await start();
    await change({ query: 'zoe' });
    list.mockClear().mockResolvedValueOnce(page([member('olivia', 'owner'), member('alan', 'admin'), member('new')], 100));
    await change({ refreshKey: 1 }, 0);

    expect(list).toHaveBeenCalledExactlyOnceWith('c1', 100, 0);
    expect(names()).toEqual(['alan', 'new', 'ursula', 'found-zoe']);
  });

  it('takes a person who left out of a small community, whose first page holds everybody', async () => {
    list.mockResolvedValueOnce(page([member('olivia', 'owner'), member('alan', 'admin'), member('ursula')]));
    const { now, names, change } = await start({ query: 'x' });
    await wait(500);
    // Nobody else to find
    expect(list).toHaveBeenCalledTimes(1);
    expect(now().isSearching).toBe(false);

    list.mockResolvedValueOnce(page([member('olivia', 'owner'), member('alan', 'admin')]));
    await change({ refreshKey: 1 }, 0);
    expect(names()).toEqual(['alan']);
  });

  it('keeps the list when it does not load again, and says it when it never loaded', async () => {
    const { now, names, change } = await start();
    list.mockResolvedValueOnce(refused);
    await change({ refreshKey: 1 }, 0);
    expect(names()).toEqual(['alan', 'ursula']);

    list.mockResolvedValueOnce(refused);
    const other = await start();
    expect([other.now().people, other.now().hasFailed, other.now().isRetry]).toEqual([null, true, false]);
    act(() => other.now().retry());
    expect([other.now().hasFailed, other.now().isRetry]).toEqual([false, true]);
    await wait();
    expect(other.names()).toEqual(['alan', 'ursula']);
    expect(now().hasFailed).toBe(true);
  });

  it('forgets one person, or everything', async () => {
    const { now, names, change } = await start();
    await change({ query: 'zoe' });
    act(() => now().forget('ursula'));
    expect(names()).toEqual(['alan', 'found-zoe']);

    act(() => now().retry());
    await wait();
    act(() => now().reset());
    expect([now().people, now().isRetry, now().hasFailed]).toEqual([null, false, false]);
    expect(now().isFound('found-zoe', 'zoe')).toBe(false);
  });

  it('has a person one time, also when the search finds somebody of the first page', async () => {
    const { names, change } = await start();
    list.mockResolvedValueOnce(page([member('ursula'), member('uma')]));
    await change({ query: 'u' });
    expect(names()).toEqual(['alan', 'ursula', 'uma']);
  });

  it('reads the last load only', async () => {
    const answers: ((answer: Answer) => void)[] = [];
    list.mockImplementation(() => new Promise((resolve) => answers.push(resolve)));
    const { names, change } = await start();
    await change({ refreshKey: 1 }, 0);
    answers[1]?.(page([member('alan', 'admin')]));
    await wait();
    answers[0]?.(LARGE);
    await wait();
    expect(names()).toEqual(['alan']);
  });
});
