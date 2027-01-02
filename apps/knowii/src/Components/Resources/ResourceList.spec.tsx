import { beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, CommunityResource, Paginated, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { VisitorProvider } from '@/Components/Reader/Reader';
import { dropAndReconnect, emitSocketEvent } from '@/test-utils/fake-echo';
import { ResourceList } from './ResourceList';

vi.mock('@inertiajs/react', () => ({
  Link: ({
    children,
    href,
    preserveState: _preserveState,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveState?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

const CHANNEL = 'community.c1.space.s1';

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string> = {}) =>
      `/community/${params['communitySlug']}/space/${params['spaceSlug']}/resource/${params['resourceSlug']}`,
    writable: true,
  });
});

const now = new Date();
const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'public',
  created_at: now,
  updated_at: now,
} as Community;
const space = { cuid: 's1', name: 'Cool links', slug: 'cool-links', type: 'resources' } as Space;

function resource(cuid: string, name: string, url = `https://example.com/${cuid}`): CommunityResource {
  return {
    cuid,
    name,
    slug: cuid,
    description: `${name} description`,
    is_featured: false,
    level: 'beginner',
    type: 'article',
    capture_status: 'captured',
    resource: { cuid: `r-${cuid}`, name, url, type: 'article', description: '' },
    curator: null,
    created_at: now,
    updated_at: now,
  } as unknown as CommunityResource;
}

// A live update names the resource only (ADR 0009)
const ids = (cuid: string) => ({ community_cuid: 'c1', space_cuid: 's1', resource_cuid: cuid });

// The API answers these resources, as the reader may read them now
function apiHolds(...items: CommunityResource[]) {
  return vi.spyOn(knowiiApiClient.resources, 'get').mockImplementation(async (_community, _space, cuid) => {
    const found = items.find((item) => item.cuid === cuid);
    return found ? { ok: true, message: '', data: found } : { ok: false, status: 404, message: 'Not found', errors: {} };
  });
}

// Adds a link, and the first try of it is saved with other words (#1981)
async function addAgain() {
  vi.spyOn(knowiiApiClient.resources, 'create').mockResolvedValue({
    ok: false,
    status: 409,
    message: 'Saved before',
    errors: {},
    savedCuid: 'r9',
  });
  await userEvent.click(screen.getByRole('button', { name: 'Add a resource' }));
  await userEvent.type(await screen.findByLabelText('Link'), 'https://example.com/a');
  await userEvent.click(screen.getByRole('button', { name: 'Add' }));
}

function page(items: CommunityResource[], nextOffset: number | null = null): Paginated<CommunityResource> {
  return {
    items,
    pagination: { limit: 24, offset: 0, previousOffset: null, nextOffset, currentPage: 1, pageCount: 1, totalCount: items.length },
  };
}

function renderList(items: CommunityResource[], canContribute = false, nextOffset: number | null = null) {
  return render(
    <AppDataProvider>
      <ResourceList community={community} space={space} initialResources={page(items, nextOffset)} canContribute={canContribute} />
    </AppDataProvider>,
  );
}

describe('ResourceList', () => {
  it('links each resource to its page and to the article', () => {
    renderList([resource('a', 'Smart notes')]);

    const list = screen.getByRole('list');
    expect(within(list).getByRole('link', { name: /^Smart notes Smart notes description Beginner · Article$/ })).toHaveAttribute(
      'href',
      '/community/tests/space/cool-links/resource/a',
    );
    expect(within(list).getByRole('link', { name: 'Open "Smart notes" in a new tab' })).toHaveAttribute('href', 'https://example.com/a');
  });

  it('has the names of the resources right under the title of the page: no level of the headings is left out (#1598)', () => {
    renderList([resource('a', 'Smart notes')]);

    expect(screen.getByRole('heading', { level: 2, name: /Smart notes/ })).toBeInTheDocument();
  });

  it('says who reads the text of a new resource, and follows the space (#1581)', async () => {
    const list = (visibility: Space['visibility']) => (
      <AppDataProvider>
        <ResourceList community={community} space={{ ...space, visibility }} initialResources={page([])} canContribute />
      </AppDataProvider>
    );
    const { rerender } = render(list('groups'));
    await userEvent.click(screen.getByRole('button', { name: 'Add a resource' }));
    const text = await screen.findByRole('textbox', { name: /^Why it is useful/ });
    expect(text).toHaveAccessibleDescription('Only members with access to this space can read this.');
    rerender(list('public'));
    expect(text).toHaveAccessibleDescription('Anyone on the internet can read this, with your name.');
  });

  it('shows the resource that an earlier try saved, once, behind the form that stays open (#1981)', async () => {
    const get = apiHolds(resource('r9', 'The first one'));
    renderList([resource('a', 'Smart notes')], true);

    await addAgain();

    expect(await screen.findByRole('link', { name: /^The first one/, hidden: true })).toBeInTheDocument();
    expect(get).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'r9');
    expect(screen.getByText('2 resources')).toBeInTheDocument();
    expect(screen.getByLabelText('Link')).toHaveValue('https://example.com/a');
    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('r9')));
    await waitFor(() => expect(get).toHaveBeenCalledTimes(2));
    expect(screen.getAllByRole('link', { name: /^The first one/, hidden: true })).toHaveLength(1);
    expect(screen.getByText('2 resources')).toBeInTheDocument();
    vi.restoreAllMocks();
  });

  it('never links to a URL that is not http or https', () => {
    renderList([resource('a', 'Bad link', 'ftp://example.com/file')]);

    expect(screen.queryByRole('link', { name: /in a new tab/ })).not.toBeInTheDocument();
  });

  it('shows an empty state, and the add button only to contributors', () => {
    const { unmount } = renderList([]);
    expect(screen.getByText('No resources yet')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add a resource' })).not.toBeInTheDocument();
    unmount();

    renderList([], true);
    expect(screen.getByRole('button', { name: 'Add a resource' })).toBeInTheDocument();
  });

  it('says that the space holds links of any kind (#1592)', () => {
    const { unmount } = renderList([]);
    expect(screen.getByText('Useful links will show here.')).toBeInTheDocument();
    unmount();

    renderList([], true);
    expect(screen.getByText('Share the first useful link with the community.')).toBeInTheDocument();
  });

  it('asks a visitor to sign in only where a member can add a resource (#1592)', () => {
    const asVisitor = (postingPolicy: Space['posting_policy']) =>
      render(
        <AppDataProvider>
          <VisitorProvider value={true}>
            <ResourceList
              community={community}
              space={{ ...space, posting_policy: postingPolicy }}
              initialResources={page([])}
              canContribute={false}
            />
          </VisitorProvider>
        </AppDataProvider>,
      );

    const { unmount } = asVisitor('members');
    expect(screen.getByRole('link', { name: 'Sign in to add a resource' })).toBeInTheDocument();
    unmount();

    asVisitor('moderators');
    expect(screen.queryByRole('link', { name: /Sign in/ })).toBeNull();
  });

  it('opens the dialog to add a resource with the keyboard', async () => {
    renderList([], true);

    await userEvent.tab();
    expect(screen.getByRole('button', { name: 'Add a resource' })).toHaveFocus();
    await userEvent.keyboard('{Enter}');

    expect(await screen.findByRole('dialog')).toHaveTextContent('Share a link in Cool links.');
  });

  it('keeps the form of a new resource with its words when the right to add one goes', async () => {
    const list = (canContribute: boolean) => (
      <AppDataProvider>
        <ResourceList community={community} space={space} initialResources={page([])} canContribute={canContribute} />
      </AppDataProvider>
    );
    const { rerender } = render(list(true));
    await userEvent.click(screen.getByRole('button', { name: 'Add a resource' }));
    await userEvent.type(await screen.findByRole('textbox', { name: /^(Name|Title)/ }), 'Compost');

    rerender(list(false));

    expect(screen.getByRole('textbox', { name: /^(Name|Title)/ })).toHaveValue('Compost');
  });

  it('follows the resource events of the space: it reads each resource through the API', async () => {
    const get = apiHolds(resource('b', 'Second'));
    renderList([resource('a', 'First')]);

    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('b')));
    await waitFor(() =>
      expect(screen.getAllByRole('listitem').map((item) => item.textContent)).toEqual([
        expect.stringContaining('Second'),
        expect.stringContaining('First'),
      ]),
    );
    expect(get).toHaveBeenCalledWith('c1', 's1', 'b');

    act(() => emitSocketEvent(CHANNEL, 'community.resource.deleted', ids('a')));
    expect(screen.queryByText('First')).not.toBeInTheDocument();
  });

  it('shows no resource that the API does not give to the reader', async () => {
    const get = apiHolds();
    renderList([resource('a', 'First')]);

    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('b')));
    await waitFor(() => expect(get).toHaveBeenCalledWith('c1', 's1', 'b'));
    expect(screen.getAllByRole('listitem')).toHaveLength(1);
    expect(screen.getByText('1 resource')).toBeInTheDocument();
  });

  it('follows the capture of a resource: status, then the title of the page (ADR 0018)', async () => {
    apiHolds({ ...resource('a', 'How to take smart notes'), capture_status: 'captured' } as CommunityResource);
    renderList([{ ...resource('a', 'Smart Notes Guide'), capture_status: 'pending' } as CommunityResource]);
    expect(screen.getByText('Saving a copy of the page…')).toBeInTheDocument();

    act(() => emitSocketEvent(CHANNEL, 'community.resource.updated', ids('a')));

    expect(await screen.findByRole('heading', { name: /How to take smart notes/ })).toBeInTheDocument();
    expect(screen.queryByText('Saving a copy of the page…')).not.toBeInTheDocument();
  });

  it('loads the next page and skips the resources already shown (#877)', async () => {
    const list = vi
      .spyOn(knowiiApiClient.resources, 'list')
      .mockResolvedValue({ ok: true, message: '', data: page([resource('a', 'First'), resource('b', 'Second')]) });
    renderList([resource('a', 'First')], false, 1);

    await userEvent.click(screen.getByRole('button', { name: 'Load more resources' }));

    expect(list).toHaveBeenCalledWith('c1', 's1', 24, 1);
    expect(screen.getAllByRole('listitem')).toHaveLength(2);
    expect(screen.queryByRole('button', { name: 'Load more resources' })).not.toBeInTheDocument();
    // The button is gone: the focus is on the first new resource
    await waitFor(() => expect(screen.getByRole('link', { name: /^Second Second/ })).toHaveFocus());
  });

  it('shows the number of resources and keeps it current (#1137)', async () => {
    apiHolds(resource('b', 'Second'));
    renderList([resource('a', 'First')]);
    expect(screen.getByText('1 resource')).toBeInTheDocument();

    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('b')));
    // The same resource announced twice (dialog and event) counts once
    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('b')));
    expect(await screen.findByText('2 resources')).toBeInTheDocument();

    act(() => emitSocketEvent(CHANNEL, 'community.resource.deleted', ids('a')));
    expect(screen.getByText('1 resource')).toBeInTheDocument();
  });

  it('loads what changed after a lost connection: the cards, their number and the pages of "Load more"', async () => {
    const list = vi.spyOn(knowiiApiClient.resources, 'list');
    const answer = (items: CommunityResource[], next: number | null = null) =>
      list.mockResolvedValueOnce({
        ok: true,
        message: '',
        data: { items, pagination: { ...page(items, next).pagination, totalCount: 4 } },
      });
    renderList([resource('a', 'First'), resource('b', 'Second')], true, 2);
    answer([resource('c', 'Third')], 3);
    await userEvent.click(screen.getByRole('button', { name: 'Load more resources' }));
    const third = await screen.findByRole('heading', { name: 'Third' });
    // A text that is being written
    await userEvent.click(screen.getByRole('button', { name: 'Add a resource' }));
    await userEvent.type(await screen.findByRole('textbox', { name: /Address|Link|URL/ }), 'https://example.com/new');

    answer([resource('d', 'New one'), resource('a', 'First, edited'), resource('c', 'Third'), resource('e', 'Not loaded')], 24);
    // One of them is gone: the next page does not have it
    answer([], 48);
    act(() => dropAndReconnect(CHANNEL));

    expect(await screen.findByText('4 resources')).toBeInTheDocument();
    expect(list).toHaveBeenNthCalledWith(2, 'c1', 's1', 24, 0);
    // The new one first, and the page of "Load more" is still there
    const titles = screen.getAllByRole('heading', { level: 2, hidden: true }).map((title) => title.textContent?.replace(/\s/g, ' '));
    expect(titles.slice(0, 3)).toEqual(['Article, New one', 'Article, First, edited', 'Article, Third']);
    expect(screen.queryByText('Second')).toBeNull();
    // The same element: the reader keeps the place
    expect(third).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: /Address|Link|URL/ })).toHaveValue('https://example.com/new');

    // Its event comes late: the total has it already
    apiHolds(resource('d', 'New one'));
    await act(async () => emitSocketEvent(CHANNEL, 'community.resource.created', ids('d')));
    expect(screen.getByText('4 resources')).toBeInTheDocument();

    // It goes on after what the page shows now
    answer([]);
    await act(async () => screen.getByRole('button', { name: 'Load more resources', hidden: true }).click());
    expect(list).toHaveBeenLastCalledWith('c1', 's1', 24, 48);
  });
});

describe('the first resource (#1575, #1589)', () => {
  const emptyList = (props: Partial<React.ComponentProps<typeof ResourceList>> = {}, visitor = false) => (
    <AppDataProvider>
      <VisitorProvider value={visitor}>
        <ResourceList community={community} space={space} initialResources={page([])} canContribute={false} {...props} />
      </VisitorProvider>
    </AppDataProvider>
  );

  it('has its button in the box, once, without a count of nothing', async () => {
    render(emptyList({ canContribute: true }));

    expect(screen.getByRole('heading', { level: 2, name: 'No resources yet' })).toBeInTheDocument();
    expect(screen.queryByText('0 resources')).toBeNull();
    expect(screen.getAllByRole('button').map((button) => button.textContent)).toEqual(['Add a resource']);
    await userEvent.click(screen.getByRole('button', { name: 'Add a resource' }));
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });

  it('says who sees it in a personal community', () => {
    render(emptyList({ canContribute: true, community: { ...community, visibility: 'personal' } }));
    expect(screen.getByText('Add the first useful link. Only you see it.')).toBeInTheDocument();
  });

  it('has the way to sign in once for a visitor, in the box', () => {
    render(emptyList({ space: { ...space, posting_policy: 'members' } }, true));
    expect(screen.getAllByRole('link', { name: 'Sign in to add a resource' })).toHaveLength(1);
  });

  it('says the number when the first one arrives, and the list keeps the focus of the box', async () => {
    apiHolds(resource('b', 'First of all'));
    const { container } = render(emptyList({ canContribute: true }));
    // The live region is there before its text: a screen reader hears the change
    const count = container.querySelector('[aria-live="polite"]');
    expect(count).toBeEmptyDOMElement();
    screen.getByRole('button', { name: 'Add a resource' }).focus();

    act(() => emitSocketEvent(CHANNEL, 'community.resource.created', ids('b')));

    expect(await screen.findByText('1 resource')).toBe(count);
    expect(screen.getByRole('region', { name: 'Resources in Cool links' })).toHaveFocus();
    expect(screen.getAllByRole('button', { name: 'Add a resource' })).toHaveLength(1);
    expect(screen.getByRole('region', { name: 'Resources in Cool links' }).querySelector('[data-list-item] a[href]')).not.toBeNull();
    expect(screen.getByRole('region', { name: 'Resources in Cool links' })).toHaveAttribute('data-focus-place');
  });
});
