import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community, Page, Space } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient, REFUSAL_WORDS } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { LessonMenu } from './LessonMenu';

const shared = vi.hoisted(() => ({ features: ['programs'] }));
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: shared }) }));

/*
 * "More" of a lesson: the free preview and the delete (#1881, free-preview.md 9.6)
 */
beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) => `https://knowii.example/${Object.values(params).join('/')}`,
    writable: true,
  });
});

const community = { cuid: 'c1', slug: 'writers', name: 'Writers Club', visibility: 'private' } as Community;
const course = { cuid: 's1', slug: 'writing', name: 'Writing course', type: 'course', visibility: 'groups', show_locked: true } as Space;
const lesson = { cuid: 'p1', slug: 'first', title: 'What a note is for', free_preview: false } as Page;

const write = vi.spyOn(knowiiApiClient.communities.pages, 'setFreePreview');
const writeComments = vi.spyOn(knowiiApiClient.communities.pages, 'setCommentsClosed');
const onDelete = vi.fn();
const onChanged = vi.fn();
const good: ApiResult<Page> = { ok: true, message: '', data: lesson };
const refused = (status: number, message: string): ApiResult<Page> => ({ ok: false, status, message, errors: {} });

beforeEach(() => {
  shared.features = ['programs'];
  write.mockReset().mockResolvedValue(good);
  writeComments.mockReset().mockResolvedValue(good);
  onDelete.mockReset();
  onChanged.mockReset();
});
afterEach(() => vi.unstubAllGlobals());

type Props = React.ComponentProps<typeof LessonMenu>;
const menuOf = (props: Partial<Props> = {}) => (
  <AppDataProvider>
    <main>
      <LessonMenu {...{ community, space: course, page: lesson, onDelete, onChanged }} canManageFreePreview {...props} />
    </main>
    <Toaster />
  </AppDataProvider>
);
const free = { ...lesson, free_preview: true };
const more = () => screen.getByRole('button', { name: `More for: ${isolate('What a note is for')}` });
const entries = async () => {
  await userEvent.click(more());
  return (await screen.findAllByRole('menuitem')).map((item) => item.textContent);
};
const pick = async (name: string) => {
  await userEvent.click(more());
  await userEvent.click(await screen.findByRole('menuitem', { name }));
};
const makeFree = async () => {
  await pick('Make it a free preview');
  await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Make it free' }));
};

describe('the entries', () => {
  it.each<[string, Partial<Props>, string[]]>([
    ['a person who sets the mark', {}, ['Make it a free preview', 'Delete']],
    ['the same person, on a free lesson', { page: free }, ['Take the free preview away', 'Copy the link', 'Delete']],
    ['a person who writes the lessons only', { canManageFreePreview: false }, ['Delete']],
    ['the same person, on a free lesson', { canManageFreePreview: false, page: free }, ['Copy the link', 'Delete']],
    ['a space that every member reads', { space: { ...course, visibility: 'members' } }, ['Delete']],
    ['a public space', { space: { ...course, visibility: 'public' } }, ['Delete']],
    ['a public community', { community: { ...community, visibility: 'public' } }, ['Make it a free preview', 'Delete']],
    ['a community of a kind that this page does not know', { community: { ...community, visibility: 'new' as never } }, ['Delete']],
    ['a personal community', { community: { ...community, visibility: 'personal' } }, ['Delete']],
  ])('of %s', async (_who, props, wanted) => {
    render(menuOf(props));
    expect(await entries()).toEqual(wanted);
  });

  it('are 44 px high on a phone', async () => {
    render(menuOf({ page: free }));
    await entries();
    for (const entry of screen.getAllByRole('menuitem')) {
      expect(entry).toHaveClass('max-md:min-h-11');
    }
  });

  it('asks the page to delete', async () => {
    render(menuOf());
    await pick('Delete');
    expect(onDelete).toHaveBeenCalledOnce();
  });
});

describe('the question', () => {
  it('names the community and the space, and "Cancel" changes nothing', async () => {
    render(menuOf());
    await pick('Make it a free preview');
    const dialog = await screen.findByRole('dialog', { name: 'Make this lesson a free preview?' });

    expect(dialog).toHaveAccessibleDescription(
      'Every member of Writers Club can open this lesson, also in the programs that have it. They see the name of its space: Writing course.',
    );
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(more()).toHaveFocus());
    expect(write).not.toHaveBeenCalled();
    expect(screen.getByRole('status')).toBeEmptyDOMElement();
  });

  it('says where members find a page of a hidden space', async () => {
    render(menuOf({ space: { ...course, type: 'pages', name: 'Editors desk', show_locked: false } }));
    await pick('Make it a free preview');
    expect(await screen.findByRole('dialog', { name: 'Make this page a free preview?' })).toHaveAccessibleDescription(
      'Every member of Writers Club can open this page, also in the programs that have it. They see the name of its space: Editors desk. This space is hidden, so members find the page only by its link or in a program.',
    );
  });

  it.each([
    ['lesson', 'course'],
    ['page', 'pages'],
  ] as const)('names no program on an instance without programs (#1908): a %s', async (kind, type) => {
    shared.features = [];
    render(menuOf({ space: { ...course, type, show_locked: false } }));
    await pick('Make it a free preview');
    expect(await screen.findByRole('dialog', { name: `Make this ${kind} a free preview?` })).toHaveAccessibleDescription(
      `Every member of Writers Club can open this ${kind}. They see the name of its space: Writing course. This space is hidden, so members find the ${kind} only by its link.`,
    );
  });

  it('stays open with the reason of the server for a rule, and with one text for each other failure', async () => {
    const limit = 'A space has at most 20 free previews. Take one away first.';
    write.mockResolvedValueOnce(refused(422, limit)).mockResolvedValueOnce(refused(0, 'We could not change the free preview. Try again.'));
    render(menuOf());
    await makeFree();
    const dialog = screen.getByRole('dialog');
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(limit);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Make it free' }));
    await waitFor(() => expect(within(dialog).getByRole('alert')).toHaveTextContent('We could not change the free preview. Try again.'));
    expect(onChanged).not.toHaveBeenCalled();
  });
});

describe('after the press', () => {
  it('says it, with the focus on the menu, then "Copy the link" and "Undo" at the next two stops', async () => {
    const user = userEvent.setup();
    const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
    const { rerender } = render(menuOf());
    await makeFree();

    expect(write).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'p1', true);
    expect(onChanged).toHaveBeenCalledOnce();
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('This lesson is free now.'));
    await waitFor(() => expect(more()).toHaveFocus());
    rerender(menuOf({ page: free }));

    await user.tab();
    expect(screen.getByRole('button', { name: 'Copy the link' })).toHaveFocus();
    expect(screen.getByRole('button', { name: 'Copy the link' })).toHaveClass('touch-target');
    expect(screen.getByRole('button', { name: 'Undo' })).toHaveClass('touch-target');
    await user.keyboard('{Enter}');
    // The address of the lesson, without the program of the page
    expect(writeText).toHaveBeenCalledExactlyOnceWith('https://knowii.example/writers/writing/first');
    expect(await screen.findByText('Link copied')).toBeInTheDocument();

    await user.tab();
    const undo = screen.getByRole('button', { name: 'Undo' });
    expect(undo).toHaveFocus();
    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('This lesson is not free any more.'));
    expect(write).toHaveBeenLastCalledWith('c1', 's1', 'p1', false);
    expect(screen.queryByRole('button', { name: 'Copy the link' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Undo' })).toBe(undo);
    expect(undo).toHaveFocus();
  });

  it('takes the mark away at once, and "Undo" gives it back', async () => {
    render(menuOf({ page: free }));
    await pick('Take the free preview away');
    expect(write).toHaveBeenLastCalledWith('c1', 's1', 'p1', false);
    expect(await screen.findByText('This lesson is not free any more.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    expect(write).toHaveBeenLastCalledWith('c1', 's1', 'p1', true);
    expect(await screen.findByText('This lesson is free now.')).toBeInTheDocument();
  });

  it('says that nothing changed when the server refuses, and sends one request for two presses', async () => {
    render(menuOf({ page: free }));
    await pick('Take the free preview away');
    const undo = await screen.findByRole('button', { name: 'Undo' });

    let answer: (result: ApiResult<Page>) => void = () => undefined;
    write.mockReset().mockReturnValue(
      new Promise((resolve) => {
        answer = resolve;
      }),
    );
    await userEvent.click(undo);
    await userEvent.click(undo);
    expect(undo).toHaveAttribute('aria-busy', 'true');
    expect(write).toHaveBeenCalledOnce();
    answer(refused(500, 'We could not change the free preview. Try again.'));

    expect(await screen.findByText('We could not change the free preview. Try again.')).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('This lesson is not free any more.');
    expect(undo).toHaveFocus();
  });
});

describe('the comments (#1440)', () => {
  const withComments = { ...course, comments_enabled: true };

  it('have an entry while the ones of the space are on, for every person who writes the lessons', async () => {
    const { unmount } = render(menuOf({ space: withComments, canManageFreePreview: false }));
    expect(await entries()).toEqual(['Turn the comments off', 'Delete']);
    unmount();

    render(menuOf({ space: withComments, page: { ...lesson, comments_closed: true } }));
    expect(await entries()).toEqual(['Make it a free preview', 'Turn the comments on', 'Delete']);
  });

  it('have none while the ones of the whole space are off', async () => {
    render(menuOf({ space: { ...course, comments_enabled: false } }));
    expect(await entries()).toEqual(['Make it a free preview', 'Delete']);
  });

  it('go off at once, with a line and "Undo", which keeps the focus in the two directions', async () => {
    render(menuOf({ space: withComments }));
    await pick('Turn the comments off');

    await waitFor(() => expect(screen.getByText('The comments of this lesson are off.')).toBeInTheDocument());
    expect(writeComments).toHaveBeenLastCalledWith('c1', 's1', 'p1', true);
    expect(onChanged).toHaveBeenCalledOnce();
    expect(screen.queryByRole('button', { name: 'Copy the link' })).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    await waitFor(() => expect(screen.getByText('The comments of this lesson are on.')).toBeInTheDocument());
    expect(writeComments).toHaveBeenLastCalledWith('c1', 's1', 'p1', false);
    expect(screen.getByRole('button', { name: 'Undo' })).toHaveFocus();
    expect(write).not.toHaveBeenCalled();
  });

  it('come on again from another place, and the line says so', async () => {
    const { rerender } = render(menuOf({ space: withComments }));
    await pick('Turn the comments off');
    expect(await screen.findByText('The comments of this lesson are off.')).toBeInTheDocument();
    rerender(menuOf({ space: withComments, page: { ...lesson, comments_closed: true } }));
    expect(screen.getByText('The comments of this lesson are off.')).toBeInTheDocument();

    rerender(menuOf({ space: withComments }));
    expect(screen.getByText('The comments of this lesson are on.')).toBeInTheDocument();
    expect(screen.queryByText('The comments of this lesson are off.')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    expect(writeComments).toHaveBeenLastCalledWith('c1', 's1', 'p1', true);
  });

  it('of a page say "page", and a refusal changes nothing', async () => {
    writeComments.mockResolvedValue(refused(403, REFUSAL_WORDS.notAllowed));
    render(menuOf({ space: { ...withComments, type: 'pages' } }));
    await pick('Turn the comments off');

    expect(await screen.findByText(REFUSAL_WORDS.notAllowed)).toBeInTheDocument();
    expect(onChanged).not.toHaveBeenCalled();

    writeComments.mockResolvedValue(good);
    await pick('Turn the comments off');
    expect(await screen.findByText('The comments of this page are off.')).toBeInTheDocument();
  });
});
