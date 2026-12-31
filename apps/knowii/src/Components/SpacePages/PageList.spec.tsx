import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, Page, Program, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { currentItemClasses, Toaster } from '@/Components/ui';
import { badgeWith } from '@/test-utils/badges';
import { PageList } from './PageList';
import { PageRows } from './PageRows';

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

  it('marks the free previews, in text beside the link, and the outline beside a lesson does not (#1881)', () => {
    const list = [{ ...welcome, free_preview: true }, { ...rules, free_preview: false }, intro];
    const { rerender } = render(<PageRows pages={list} href={() => '#'} />);

    expect(screen.getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      '1.WelcomeFree preview',
      '2.House rules',
      '3.Introduce yourself',
    ]);
    expect(screen.getByRole('link', { name: 'Welcome' })).not.toHaveTextContent('Free preview');
    expect(badgeWith('Free preview')).toHaveClass('border-border-strong');

    // A row without the label is a link up to its end, as wide as before
    expect(screen.getByRole('link', { name: 'House rules' })).toHaveClass('grow');

    rerender(<PageRows pages={list} href={() => '#'} currentCuid="welcome" />);
    expect(screen.getByRole('link', { name: 'Welcome' })).toHaveClass('grow');
    // One row has the bar of the open lesson: a transparent border of the others would show in a contrast theme (#1602)
    const [open, ...others] = screen.getAllByRole('listitem');
    expect(open).toHaveClass('relative', ...currentItemClasses.split(' '));
    expect(others.length).toBeGreaterThan(0);
    others.forEach((row) => expect(row.className).not.toMatch(/border-l|before:/));
    expect(screen.queryByText('Free preview')).toBeNull();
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

describe('"Make a program from this course" (#1865)', () => {
  const course = { ...space, type: 'course' } as Space;
  const fromCourse = vi.spyOn(knowiiApiClient.communities.programs, 'fromCourse');
  const listOf = (props: Partial<React.ComponentProps<typeof PageList>> = {}) => (
    <AppDataProvider>
      <PageList community={community} space={course} pages={pages} canManagePages canMakeProgram {...props} />
      <Toaster />
    </AppDataProvider>
  );
  const make = () => screen.queryByRole('button', { name: 'Make a program from this course' });
  beforeEach(() => vi.clearAllMocks());

  it('is there for the people who write the programs, in a course with a lesson', () => {
    const { rerender } = render(listOf());
    expect(make()).toBeInTheDocument();
    // Its words take two lines on a page of 320 px
    expect(make()).toHaveClass('max-w-full', 'whitespace-normal', 'h-auto');
    expect(make()?.querySelector('svg')).toHaveClass('shrink-0');
    expect(
      screen.getByText('A draft with a stage for each section and a step for each lesson. The course stays as it is.'),
    ).toBeInTheDocument();
    // A moderator who writes the lessons does not write the programs by that right
    rerender(listOf({ canMakeProgram: false }));
    expect(make()).toBeNull();
    rerender(listOf({ space }));
    expect(make()).toBeNull();
    rerender(listOf({ pages: [{ ...welcome, kind: 'section' }] }));
    expect(make()).toBeNull();
  });

  it('makes a draft once and opens it in the editor, which says what was made', async () => {
    let answer: (result: Awaited<ReturnType<typeof fromCourse>>) => void = () => undefined;
    fromCourse.mockImplementation(() => new Promise((resolve) => (answer = resolve)));
    const made = vi.fn((_name: string, params: Record<string, string>) => `/edit/${params['programSlug']}?made=${params['made']}`);
    const before = (globalThis as { route?: unknown }).route;
    (globalThis as { route?: unknown }).route = made;
    render(listOf());
    await userEvent.click(make() as HTMLElement);
    await userEvent.click(make() as HTMLElement);
    expect(fromCourse).toHaveBeenCalledExactlyOnceWith('c1', 's1');
    answer({ ok: true, message: '', data: { slug: 'start-here' } as Program });
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/edit/start-here?made=from-course', expect.anything()));
    (globalThis as { route?: unknown }).route = before;
  });

  it('goes when the plan has no programs any more, and the focus stays in the list', async () => {
    fromCourse.mockResolvedValue({ ok: false, status: 403, message: 'Programs are in the plan Oak.', errors: {}, isRule: true });
    const { rerender } = render(listOf());
    await userEvent.click(make() as HTMLElement);
    expect(await screen.findByText('Programs are in the plan Oak.')).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['closed_gates'] }));
    make()?.focus();
    rerender(listOf({ canMakeProgram: false }));
    expect(make()).toBeNull();
    expect(screen.getByRole('region', { name: /^Lessons of/ })).toHaveFocus();
  });

  it('says why it did not work, and the button is there again', async () => {
    fromCourse.mockResolvedValue({ ok: false, status: 422, message: 'This course has more than 100 lessons', errors: {} });
    render(listOf());
    await userEvent.click(make() as HTMLElement);
    expect(await screen.findByText(/This course has more than 100 lessons/)).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    expect(router.reload).not.toHaveBeenCalled();
    expect(make()).toBeEnabled();
  });
});

describe('the first page and the first lesson (#1575, #1589)', () => {
  const course = { ...space, type: 'course' } as Space;
  const section: Page = { ...page('basics', 'The basics', 0), kind: 'section' };
  const listOf = (props: Partial<React.ComponentProps<typeof PageList>> = {}) => (
    <AppDataProvider>
      <PageList community={community} space={space} pages={[]} canManagePages {...props} />
    </AppDataProvider>
  );
  const buttons = () => screen.getAllByRole('button').map((button) => button.textContent);

  it('has one button in the box of a pages space, and no count of nothing', async () => {
    render(listOf());
    expect(screen.getByRole('heading', { level: 2, name: 'No pages yet' })).toBeInTheDocument();
    expect(buttons()).toEqual(['Add a page']);
    expect(screen.queryByText('0 pages')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Add a page' }));
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });

  it('has the two ways to start a course, the lesson first', () => {
    render(listOf({ space: course }));
    expect(buttons()).toEqual(['Add a lesson', 'Add a section']);
    expect(screen.queryByText('0 lessons')).toBeNull();
  });

  it('has the buttons over the list once a section is there, and still no count of nothing', () => {
    render(listOf({ space: course, pages: [section] }));
    expect(screen.queryByText('No lessons yet')).toBeNull();
    expect(screen.queryByText('0 lessons')).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Add a lesson' })).toHaveLength(1);
    expect(screen.getAllByRole('button', { name: 'Add a section' })).toHaveLength(1);
  });

  it('keeps the form of a new page with its words when the right to write goes, until the person closes it', async () => {
    const members = {
      community: { ...community, visibility: 'private' as const, join_policy: 'invitation' as const },
      space: { ...space, visibility: 'groups' as const },
    };
    const { rerender } = render(listOf(members));
    await userEvent.click(screen.getByRole('button', { name: 'Add a page' }));
    await userEvent.type(await screen.findByRole('textbox', { name: 'Title' }), 'Compost');

    expect(screen.getByText(/can read this/)).toBeInTheDocument();
    rerender(listOf({ ...members, canManagePages: false }));

    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveValue('Compost');
    // Nobody reads a page that cannot be sent
    expect(screen.queryByText(/can read this/)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: /^Discard/ }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(screen.getByRole('region', { name: 'Pages of Start here' })).toHaveFocus());
  });

  it('gives the focus back to its button when a person who can write closes the form', async () => {
    render(listOf());
    const button = screen.getByRole('button', { name: 'Add a page' });
    await userEvent.click(button);
    await screen.findByRole('textbox', { name: 'Title' });

    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    // Longer than the wait of the return of the focus
    await new Promise((done) => setTimeout(done, 300));
    expect(button).toHaveFocus();
  });

  it('has no button for a person who cannot write', () => {
    render(listOf({ canManagePages: false }));
    expect(screen.getByText('The pages of this space will show here.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it.each([
    [space, 'Write the first page: a note, a plan, a list. Only you see it.'],
    [course, 'Add lessons, and sections to group them. Only you see them.'],
  ])('says who sees them in a personal community', (shown, words) => {
    render(listOf({ space: shown, community: { ...community, visibility: 'personal' } }));
    expect(screen.getByText(words)).toBeInTheDocument();
  });

  it('gives the focus to the list when the first page of another person takes the box away', () => {
    const { rerender } = render(listOf());
    screen.getByRole('button', { name: 'Add a page' }).focus();
    rerender(listOf({ pages: [welcome] }));
    expect(screen.getByRole('region', { name: 'Pages of Start here' })).toHaveFocus();
    expect(screen.getByRole('region', { name: 'Pages of Start here' })).toHaveAttribute('data-focus-place');
    // After the dialog of the own first page, the focus goes to the page
    expect(document.querySelector('[data-list-item] a[href]')).toHaveTextContent(welcome.title);
  });
});
