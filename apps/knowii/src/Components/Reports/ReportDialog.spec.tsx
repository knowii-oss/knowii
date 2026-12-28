import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community, Report } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, useAppData } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import type { ReportTarget } from './report-context';
import { ReportDialogProvider } from './ReportDialogProvider';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { ReportProfileButton } from './ReportProfileButton';

const page = vi.hoisted(() => ({
  user: { cuid: 'u1', username: 'mo' } as { cuid: string; username: string } | null,
}));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, preserveState: _state, ...props }: { children: React.ReactNode; href: string; preserveState?: boolean }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { on: () => () => undefined },
  usePage: () => ({
    props: { auth: { user: page.user }, instance: { operator: 'Example Ltd', contactEmail: 'help@example.com' } },
    url: '/',
  }),
}));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  Element.prototype.scrollIntoView = vi.fn();
});

afterEach(() => {
  vi.restoreAllMocks();
  page.user = { cuid: 'u1', username: 'mo' };
});

const bruno = { name: 'Bruno Author', username: 'bruno' };
const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas',
  visibility: 'private',
  is_member: true,
  owner: { cuid: 'u5', name: 'Olga Owner', username: 'olga', avatar_url: null },
  owner_runs_platform: false,
} as Community;
const post: ReportTarget = { kind: 'post', cuid: 'p1', author: bruno };

function OtherMessage() {
  const { showToast } = useAppData();
  return (
    <button
      type="button"
      onClick={() => showToast({ severity: 'success', summary: 'Space created', action: { label: 'Open the space', href: '/space' } })}
    >
      Other message
    </button>
  );
}

function tree(target: ReportTarget | null, of: Community, itemStays = true) {
  return (
    <AppDataProvider>
      <main>
        <ReportDialogProvider community={of}>
          <h1>General</h1>
          {itemStays && (
            <article id="item-1" tabIndex={-1}>
              {target && <ContentMenu report={target} />}
            </article>
          )}
          <OtherMessage />
        </ReportDialogProvider>
      </main>
      <Toaster />
    </AppDataProvider>
  );
}

const renderMenu = (target: ReportTarget = post, of: Community = community) => render(tree(target, of));

/**
 * Opens the dialog with the keyboard only
 */
async function openDialog(target: ReportTarget = post, of: Community = community) {
  const user = userEvent.setup();
  const view = renderMenu(target, of);
  await user.tab();
  expect(screen.getByRole('button', { name: 'More actions' })).toHaveFocus();
  await user.keyboard('{Enter}');
  await screen.findByRole('menuitem');
  await user.keyboard('{Enter}');
  const dialog = await screen.findByRole('dialog');
  return { user, dialog, view };
}

const answer = (message: string): ApiResult<Report> => ({ ok: true, message, data: {} as Report });
const refusal = (status: number, message: string, errors: Record<string, string[]> = {}): ApiResult<Report> => ({
  ok: false,
  status,
  message,
  errors,
});

describe('the menu "More actions" with "Report this <kind>" (#1394, design 6.1)', () => {
  it('shows to a member on the item of another person, also of a deleted account', () => {
    renderMenu();
    expect(screen.getByRole('button', { name: 'More actions' })).toBeInTheDocument();
  });

  it('shows on an item without an author', () => {
    renderMenu({ ...post, author: null });
    expect(screen.getByRole('button', { name: 'More actions' })).toBeInTheDocument();
  });

  it.each<[string, ReportTarget, Community]>([
    ['on their own item', { ...post, author: { name: 'Mo', username: 'mo' } }, community],
    ['to a person who is not a member', post, { ...community, is_member: false }],
    ['in a personal community', post, { ...community, visibility: 'personal' }],
  ])('does not show %s', (_case, target, of) => {
    renderMenu(target, of);
    expect(screen.queryByRole('button', { name: 'More actions' })).not.toBeInTheDocument();
  });

  it('does not show to a visitor', () => {
    page.user = null;
    renderMenu();
    expect(screen.queryByRole('button', { name: 'More actions' })).not.toBeInTheDocument();
  });

  it('does not show outside a community page', () => {
    render(<ContentMenu report={post} />);
    expect(screen.queryByRole('button', { name: 'More actions' })).not.toBeInTheDocument();
  });
});

describe('the report dialog (#1394, design 6.2)', () => {
  it('says who sees the report, and offers the reasons with their help; no accessibility violation', async () => {
    const { dialog } = await openDialog();

    expect(dialog).toHaveAccessibleName('Report this post');
    expect(dialog).toHaveAccessibleDescription(
      'Only the team of Atlas Garden sees your report, with your name. Bruno Author is not told who reported.',
    );
    const reasons = within(dialog).getByRole('group', { name: 'Why are you reporting this?' });
    const radios = within(reasons).getAllByRole('radio');
    expect(radios.map((radio) => radio.closest('label')?.textContent)).toEqual([
      'Spam',
      'Harassment or hate',
      'Against the rules of this community',
      'Against the law',
      'Something else',
    ]);
    expect(radios[0]).toHaveAccessibleDescription('Advertising, repeated messages, links nobody asked for');
    expect(radios[0]).toHaveFocus();
    expect(within(dialog).getByRole('textbox', { name: 'What should the team know?' })).toBeInTheDocument();
    // Only for a direct message
    expect(dialog).not.toHaveTextContent('earlier messages');
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('sends with the keyboard, says the words of the server with a link, and gives the focus back to the menu button', async () => {
    const send = vi
      .spyOn(knowiiApiClient.communities.reports, 'send')
      .mockResolvedValue(answer('Thanks. The team of Atlas Garden will look at it. You can follow it in Your reports.'));
    const { user } = await openDialog();

    await user.keyboard(' ');
    await user.tab();
    await user.keyboard('The same link');
    await user.tab();
    await user.tab();
    expect(screen.getByRole('button', { name: 'Send report' })).toHaveFocus();
    await user.keyboard('{Enter}');

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(send).toHaveBeenCalledExactlyOnceWith('c1', { item_kind: 'post', item_cuid: 'p1', reason: 'spam', text: 'The same link' });
    expect(screen.getByText('Thanks. The team of Atlas Garden will look at it. You can follow it in Your reports.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Your reports' })).toHaveAttribute('href', '/user-reports.index');
    await waitFor(() => expect(screen.getByRole('button', { name: 'More actions' })).toHaveFocus());
  });

  it('asks a text and the good faith for "Against the law", next to the fields, and says that the operator gets it too', async () => {
    const send = vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(answer('Thanks.'));
    const { user, dialog } = await openDialog();

    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Choose a reason.');
    await waitFor(() => expect(within(dialog).getAllByRole('radio')[0]).toHaveFocus());

    await user.click(within(dialog).getByRole('radio', { name: 'Against the law' }));
    expect(dialog).toHaveTextContent('Example Ltd, who runs this platform, also gets your report, without your name.');
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));
    const text = within(dialog).getByRole('textbox', { name: 'What is wrong? (required)' });
    const goodFaith = within(dialog).getByRole('checkbox', { name: 'I believe that this report is correct and complete.' });
    await waitFor(() => expect(text).toHaveAccessibleDescription(expect.stringContaining('Say what is wrong.')));
    expect(goodFaith).toHaveAccessibleDescription('Confirm that your report is correct and complete.');
    await waitFor(() => expect(text).toHaveFocus());
    expect(send).not.toHaveBeenCalled();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await user.type(text, 'It names a home address');
    await user.click(goodFaith);
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));
    await waitFor(() =>
      expect(send).toHaveBeenCalledExactlyOnceWith('c1', {
        item_kind: 'post',
        item_cuid: 'p1',
        reason: 'illegal',
        text: 'It names a home address',
        good_faith: true,
      }),
    );
  });

  it('shows a limit and a refusal in the words of the server, and keeps the text', async () => {
    const limit = 'You sent many reports today. You can send more tomorrow, or write to help@example.com.';
    vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(refusal(429, limit));
    const { user, dialog } = await openDialog();

    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.type(within(dialog).getByRole('textbox'), 'A text');
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(limit);
    expect(within(dialog).getByRole('textbox')).toHaveValue('A text');
  });

  it('puts an error of the server next to its field', async () => {
    vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(refusal(400, 'Invalid', { text: ['The text is too long.'] }));
    const { user, dialog } = await openDialog();

    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The text is too long.');
    expect(within(dialog).getByRole('textbox')).toHaveAccessibleDescription(expect.stringContaining('The text is too long.'));
    await waitFor(() => expect(within(dialog).getByRole('textbox')).toHaveFocus());
  });

  it('says that an item is gone, and then only closes', async () => {
    vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(refusal(404, 'Resource not found'));
    const { user, dialog } = await openDialog();

    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.type(within(dialog).getByRole('textbox'), 'A text');
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('This post is no longer there.');
    expect(within(dialog).queryByRole('button', { name: 'Send report' })).not.toBeInTheDocument();
    // The button that had the focus is gone. The cross of the dialog is also named "Close"
    expect(within(dialog).getByText('Close', { selector: 'button' })).toHaveFocus();

    // The text cannot be sent any more: no question before the close
    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('takes away the message of the last report when it opens again, so that the message does not cover its buttons', async () => {
    vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(answer('Thanks.'));
    const { user, dialog } = await openDialog();
    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByText('Thanks.')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Other message' }));

    await user.click(screen.getByRole('button', { name: 'More actions' }));
    await user.click(await screen.findByRole('menuitem'));
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText('Thanks.')).not.toBeInTheDocument());
    expect(screen.getByText('Space created')).toBeInTheDocument();
  });

  it('asks before it drops a text', async () => {
    const { user, dialog } = await openDialog();

    await user.type(within(dialog).getByRole('textbox'), 'A text');
    await user.keyboard('{Escape}');

    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
  });

  it('stays open when the item goes meanwhile, and the focus then goes to what stays of it', async () => {
    vi.spyOn(knowiiApiClient.communities.reports, 'send').mockResolvedValue(answer('Thanks.'));
    const { user, dialog, view } = await openDialog();

    view.rerender(tree(null, community));
    expect(dialog).toBeInTheDocument();
    await user.click(within(dialog).getByRole('radio', { name: 'Spam' }));
    await user.click(within(dialog).getByRole('button', { name: 'Send report' }));

    await waitFor(() => expect(document.getElementById('item-1')).toHaveFocus());
  });

  it('gives the focus to the title of the page when the button and the item are both gone', async () => {
    const { user, view } = await openDialog();

    view.rerender(tree(null, community, false));
    await user.keyboard('{Escape}');

    await waitFor(() => expect(screen.getByRole('heading', { level: 1, name: 'General' })).toHaveFocus());
  });
});

describe('a direct message (design 5.3 and 6.2 point 5)', () => {
  const message: ReportTarget = { kind: 'direct_message', cuid: 'd1', author: bruno };
  const window =
    /The team will see this message and up to 5 earlier messages that Bruno Author, you or another person who reported it wrote/;
  const twoPeople = /You and Bruno Author are the only people in this conversation\..* so they can tell that you sent it\./;

  it('says before the send what the team reads', async () => {
    const { dialog } = await openDialog({ ...message, onlyTwoPeople: false });

    expect(dialog).toHaveAccessibleName('Report this direct message');
    expect(dialog).toHaveTextContent(window);
    expect(dialog).not.toHaveTextContent(twoPeople);
  });

  it('also says, in a conversation of two people, that the other person can tell who reported', async () => {
    const { dialog } = await openDialog({ ...message, onlyTwoPeople: true });

    expect(dialog).toHaveTextContent(window);
    expect(dialog).toHaveTextContent(twoPeople);
  });
});

describe('the content of the owner of the community (design 6.2 point 7)', () => {
  const ownerPost: ReportTarget = { ...post, author: { name: 'Olga Owner', username: 'olga' } };

  it('holds no form, and gives the address of the operator', async () => {
    const { user, dialog } = await openDialog(ownerPost);

    expect(dialog).toHaveAccessibleDescription(
      'Olga Owner runs this community, so its team cannot decide on what they write. To report it, write to Example Ltd, who runs this platform: help@example.com.',
    );
    expect(within(dialog).queryByRole('radio')).not.toBeInTheDocument();
    expect(dialog).not.toHaveTextContent('also runs this platform');
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await user.keyboard('{Escape}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'More actions' })).toHaveFocus());
  });

  it('says when the owner also runs the platform', async () => {
    const { dialog } = await openDialog(ownerPost, { ...community, owner_runs_platform: true });

    expect(dialog).toHaveTextContent('The owner of this community also runs this platform. Your email goes to them.');
  });
});

describe('"Report" on the page of a member', () => {
  it('opens the same dialog for the profile, and gets the focus back', async () => {
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <ReportDialogProvider community={community}>
          <ReportProfileButton member={{ cuid: 'u2', ...bruno }} />
        </ReportDialogProvider>
      </AppDataProvider>,
    );

    await user.click(screen.getByRole('button', { name: 'Report' }));
    expect(await screen.findByRole('dialog', { name: 'Report this profile' })).toBeInTheDocument();
    await user.keyboard('{Escape}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Report' })).toHaveFocus());
  });
});
