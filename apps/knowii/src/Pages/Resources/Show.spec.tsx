import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, CommunityResource, Pagination, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import type { Readers } from '@/Components/Spaces/readers';
import ResourcePage from './Show';
import { MODERATION_RULES, SPAM_RULE } from '@/test-utils/moderation-rules';
import { sentenceText } from '@/test-utils/sentence-text';

vi.mock('@inertiajs/react', () => ({
  router: { reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'user-of-mo', username: 'mo' } } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));
vi.mock('@/Components/Resources/ResourceDetails', () => ({ ResourceDetails: () => null }));
vi.mock('@/Components/Resources/CapturedArticle', () => ({ CapturedArticle: () => null }));
vi.mock('@/Components/Comments/CommentSection', async () => {
  const { readersSentence } = await import('@/Components/Spaces/readers-words');
  return { CommentSection: ({ readers }: { readers: Readers | null }) => <p>{readers && readersSentence(readers)}</p> };
});

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

// jsdom has no scrollIntoView: the first field with an error scrolls into view
beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

function renderPage(curator: CommunityResource['curator'], visibility: Space['visibility'] = 'members') {
  render(
    <AppDataProvider>
      <ResourcePage
        community={{ cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private', moderation_rules: MODERATION_RULES } as Community}
        space={{ cuid: 's1', slug: 'links', name: 'Links', type: 'resources', emoji: null, visibility } as unknown as Space}
        spaceGroups={[]}
        resource={
          {
            cuid: 'r1',
            slug: 'a-page',
            name: 'A page',
            curator,
            resource: { name: 'A page', excerpt: null },
          } as unknown as CommunityResource
        }
        comments={[]}
        commentsPagination={{ totalCount: 0 } as Pagination}
        article={null}
        program={null}
        inProgram={null}
        permissions={{ canComment: true, canModerate: true, canCapture: false, canUpdate: false, canDelete: true }}
      />
    </AppDataProvider>,
  );
}

it('leaves room between the buttons and the line where the comments start', () => {
  renderPage(null, 'public');
  expect(screen.getByText('Anyone on the internet can read this, with your name.').parentElement).toHaveClass('mt-6');
  const remove = screen.getByRole('button', { name: 'Delete the resource' });
  expect(remove.parentElement).toHaveClass('mt-4');
  // At the right edge, a button that is too long goes out of the page at the left, where nobody can scroll
  expect(remove).toHaveClass('max-w-full', 'whitespace-normal');
});

async function openDialog() {
  await userEvent.click(screen.getByRole('button', { name: 'Delete the resource' }));
  return screen.findByRole('dialog', { name: 'Delete this resource?' });
}

it.each<[Space['visibility'], string]>([
  ['groups', 'Only members with access to this space can read this.'],
  ['public', 'Anyone on the internet can read this, with your name.'],
])('says at the comments who reads them: a space of kind "%s" (#1581)', (visibility, words) => {
  renderPage(null, visibility);
  expect(screen.getByText(words)).toBeInTheDocument();
});

describe('ResourcePage, the delete (#324, #1394)', () => {
  afterEach(() => {
    vi.clearAllMocks();
    vi.restoreAllMocks();
  });

  // The cuid of a curator is the one of their profile: the username names the person
  it.each([
    ["one's own resource", { cuid: 'profile-of-mo', name: 'Mo', username: 'mo' }],
    ['a resource without a curator', null],
  ])('%s: the short question', async (_case, curator) => {
    const remove = vi.spyOn(knowiiApiClient.resources, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderPage(curator);

    const dialog = await openDialog();
    expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'r1', {});
  });

  it('shows the error of the server next to the note, and stays on the page', async () => {
    vi.spyOn(knowiiApiClient.resources, 'delete').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { note: ['The note is not good.'] },
    });
    renderPage({ cuid: 'profile-of-bruno', name: 'Bruno', username: 'bruno' });

    const dialog = await openDialog();
    await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(await within(dialog).findByText('The note is not good.')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('the resource of another person: the rule goes with the delete', async () => {
    const remove = vi.spyOn(knowiiApiClient.resources, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderPage({ cuid: 'profile-of-bruno', name: 'Bruno', username: 'bruno' });

    const dialog = await openDialog();
    expect(dialog).toHaveTextContent('Bruno will read the rule and your note in their account.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Choose the rule that it breaks.');
    await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
    // What the author reads about the rule (#1480)
    expect(within(dialog).getByText(sentenceText(`What Bruno reads: ${SPAM_RULE}`))).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'r1', { ground: 'policy_spam', note: null });
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/spaces.show'));
  });
});
