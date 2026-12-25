import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, Page, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { PageList } from './PageList';

vi.mock('@inertiajs/react', () => ({
  // Nobody is signed in: the editors keep no text in the browser (#1622)
  usePage: () => ({ props: { auth: { user: null } } }),
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn() },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) =>
      `/community/${params['communitySlug']}/space/${params['spaceSlug']}/page/${params['pageSlug']}`,
    writable: true,
  });
});

const now = new Date();
const community = { cuid: 'c1', slug: 'tests', name: 'Tests' } as Community;
const space = { cuid: 's1', slug: 'start-here', name: 'Start here', type: 'pages' } as Space;
const page = (cuid: string, title: string, position: number): Page => ({
  cuid,
  kind: 'page',
  title,
  slug: cuid,
  position,
  created_at: now,
  updated_at: now,
});
const welcome = page('welcome', 'Welcome', 0);
const rules = page('rules', 'House rules', 1);
const intro = page('intro', 'Introduce yourself', 2);
const pages = [welcome, rules, intro];

function renderList(canManagePages: boolean) {
  render(
    <AppDataProvider>
      <PageList community={community} space={space} pages={pages} canManagePages={canManagePages} />
    </AppDataProvider>,
  );
}

describe('PageList', () => {
  it('lists the pages in order, with links, and no controls for members (#1179)', () => {
    renderList(false);

    const items = within(screen.getByRole('list')).getAllByRole('listitem');
    expect(items.map((item) => item.textContent)).toEqual(['1.Welcome', '2.House rules', '3.Introduce yourself']);
    expect(screen.getByRole('link', { name: 'House rules' })).toHaveAttribute('href', '/community/tests/space/start-here/page/rules');
    expect(screen.queryByRole('button', { name: 'Add a page' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Move/ })).toBeNull();
  });

  it('moves a page with the arrow buttons for the managers', async () => {
    const reorder = vi
      .spyOn(knowiiApiClient.communities.pages, 'reorder')
      .mockResolvedValue({ ok: true, message: '', data: [rules, welcome, intro] });
    renderList(true);

    // aria-disabled, not disabled: the buttons at the ends of the list can keep the focus (#1360)
    expect(screen.getByRole('button', { name: 'Move "Welcome" up' })).toHaveAttribute('aria-disabled', 'true');
    expect(screen.getByRole('button', { name: 'Move "Welcome" up' })).toBeEnabled();
    expect(screen.getByRole('button', { name: 'Move "Introduce yourself" down' })).toHaveAttribute('aria-disabled', 'true');

    await userEvent.click(screen.getByRole('button', { name: 'Move "House rules" up' }));

    expect(reorder).toHaveBeenCalledWith('c1', 's1', ['rules', 'welcome', 'intro']);
    await waitFor(() => expect(within(screen.getByRole('list')).getAllByRole('link')[0]).toHaveTextContent('House rules'));
  });

  it('keeps the focus on the move button when the page reaches the top, and does nothing more there (#1360)', async () => {
    const reorder = vi
      .spyOn(knowiiApiClient.communities.pages, 'reorder')
      .mockResolvedValue({ ok: true, message: '', data: [rules, welcome, intro] });
    renderList(true);

    const up = screen.getByRole('button', { name: 'Move "House rules" up' });
    up.focus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(within(screen.getByRole('list')).getAllByRole('link')[0]).toHaveTextContent('House rules'));
    const atTop = screen.getByRole('button', { name: 'Move "House rules" up' });
    expect(atTop).toHaveFocus();
    expect(atTop).toHaveAttribute('aria-disabled', 'true');

    // At the top, the button does nothing
    await userEvent.keyboard('{Enter}');
    expect(reorder).toHaveBeenCalledTimes(1);
    expect(atTop).toHaveFocus();
  });
});

describe('PageList: the question before the delete of a section (#1577)', () => {
  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
  });

  const basics: Page = { ...page('basics', 'The basics', 0), kind: 'section' };
  const askToDelete = async (list: Page[], of: Space = space) => {
    render(
      <AppDataProvider>
        <PageList community={community} space={of} pages={list} canManagePages />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete the section "The basics"' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete the section "The basics"?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    return dialog;
  };

  it('shows the refusal of the server in the question', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.pages, 'delete')
      .mockResolvedValue({ ok: false, status: 403, message: 'Not allowed', errors: {} });
    const dialog = await askToDelete([basics]);
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    remove.mockRestore();
  });

  it('gives the focus to the row after the section, or to the list when no row is left', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.pages, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    await askToDelete([basics, rules]);
    await waitFor(() => expect(screen.getByRole('link', { name: 'House rules' }).closest('li')).toHaveFocus());
    cleanup();

    await askToDelete([basics]);
    await waitFor(() => expect(screen.getByRole('region', { name: 'Pages of Start here' })).toHaveFocus());
    remove.mockRestore();
  });

  it('gives the focus to the next section of a course, which has no link', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.pages, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const advanced: Page = { ...page('advanced', 'Advanced', 1), kind: 'section' };
    await askToDelete([basics, advanced], { ...space, type: 'course' });

    const row = screen.getByRole('heading', { name: 'Advanced' }).closest('li');
    await waitFor(() => expect(row).toHaveFocus());
    // The focus of the row is visible, as the one of the other rows
    expect(row).toHaveClass('focus-visible:outline-2');
    remove.mockRestore();
  });

  it.each([
    ['pages', 'The heading is deleted. The pages under it stay, in the same order. This cannot be undone.'],
    ['course', 'The heading and its materials are deleted. The lessons under it stay, in the same order. This cannot be undone.'],
  ] as const)('names the section and says what goes in a space of the type "%s"', async (type, words) => {
    const remove = vi.spyOn(knowiiApiClient.communities.pages, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const section: Page = { ...page('basics', 'The basics', 0), kind: 'section' };
    render(
      <AppDataProvider>
        <PageList community={community} space={{ ...space, type }} pages={[section]} canManagePages />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Delete the section "The basics"' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete the section "The basics"?' });
    expect(dialog).toHaveAccessibleDescription(words);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('c1', 's1', 'basics');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.queryByText('The basics')).not.toBeInTheDocument();
    remove.mockRestore();
  });
});
