import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ModerationCase } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { ModerationDecisionForm } from './ModerationDecisionForm';
import { WithModerationRules } from '@/test-utils/moderation-rules';

vi.mock('@inertiajs/react', () => ({
  router: { on: () => () => undefined, visit: vi.fn(), reload: vi.fn() },
}));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

const current = { is_marker: false, title: 'A loud post', copy: 'Buy now', changed: false, url: '/post', replies_count: 3 };

const openCase: ModerationCase = {
  cuid: 'm1',
  item_kind: 'post',
  item_cuid: 'p1',
  source: 'report',
  status: 'open',
  space: { cuid: 's1', slug: 'general', name: 'General' },
  author: { cuid: 'u9', name: 'Bruno Author', username: 'bruno', avatar_url: null },
  content_title: 'A loud post',
  excerpt: 'Buy now',
  reports_count: 1,
  reasons: ['spam'],
  result: 'Open',
  content_action: null,
  member_removed: false,
  ground: null,
  note: null,
  decided_by: null,
  decided_at: null,
  closed_at: null,
  created_at: new Date('2026-12-20T09:00:00Z'),
  content_copy: 'Buy now',
  content_copied_at: new Date('2026-12-20T09:00:00Z'),
  current,
  reports: [],
  earlier_decisions: [],
  held: false,
  can_remove_member: false,
  next_case_cuid: null,
};

const decided: ModerationCase = { ...openCase, status: 'decided', result: 'Kept', content_action: 'kept' };

function renderForm(changes: Partial<ModerationCase> = {}, contactEmail = 'help@example.com') {
  const onDecided = vi.fn();
  const onStale = vi.fn();
  const view = render(
    <ModerationDecisionForm
      moderationCase={{ ...openCase, ...changes }}
      communityCuid="c1"
      communityName="Atlas Garden"
      contactEmail={contactEmail}
      onDecided={onDecided}
      onStale={onStale}
    />,
    { wrapper: WithModerationRules },
  );
  return { ...view, onDecided, onStale };
}

function decideReturns(result: Awaited<ReturnType<typeof knowiiApiClient.communities.moderationCases.decide>>) {
  return vi.spyOn(knowiiApiClient.communities.moderationCases, 'decide').mockResolvedValue(result);
}

// The whole page: a dialog renders in a portal on the body
async function expectNoAxeViolations() {
  expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
}

async function chooseRule(label: string) {
  await userEvent.click(screen.getByRole('button', { name: /Which rule does it break\? \(required\)/ }));
  await userEvent.click(await screen.findByRole('option', { name: label }));
}

describe('the decision of the team on a report (#1394, design 6.4 point 6)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('keeps the item: one radio group, the threat line, and a body without a rule, a note or the replies', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    const { container, onDecided } = renderForm();

    const group = screen.getByRole('group', { name: 'What do you do?' });
    expect(
      within(group)
        .getAllByRole('radio')
        .map((radio) => radio.closest('label')?.textContent),
    ).toEqual(['Keep it', 'Remove the post']);
    expect(screen.getByRole('radio', { name: 'Keep it' })).toBeChecked();
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    expect(screen.getByText('A threat to the life or safety of a person: write to help@example.com at once.')).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    await waitFor(() => expect(onDecided).toHaveBeenCalledWith(decided));
    expect(decide).toHaveBeenCalledWith('c1', 'm1', { content_action: 'kept' });
  });

  it('removes a post with its comments, a rule and the note that the rule asks for', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    const { container } = renderForm();

    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    const replies = screen.getByRole('checkbox', { name: 'Also delete the comments (3)' });
    await userEvent.click(replies);
    await chooseRule('Illegal content');
    expect(screen.getByRole('textbox', { name: 'Note to Bruno Author (they see it) (required)' })).toHaveAccessibleDescription(
      /Name the law or the rule, and say why/,
    );

    // The note is required with this rule: the form says it next to the field, and gives it the focus
    const save = screen.getByRole('button', { name: 'Save decision' });
    await userEvent.click(save);
    expect(await screen.findByText('Name the law or the rule, and say why.')).toHaveAttribute('role', 'alert');
    await waitFor(() => expect(screen.getByRole('textbox', { name: /Note to Bruno Author/ })).toHaveFocus());
    expect(decide).not.toHaveBeenCalled();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);

    await userEvent.type(screen.getByRole('textbox', { name: /Note to Bruno Author/ }), 'Article 5 of the law on fraud: it sells a scam.');
    await userEvent.click(save);

    await waitFor(() =>
      expect(decide).toHaveBeenCalledWith('c1', 'm1', {
        content_action: 'removed',
        delete_replies: true,
        ground: 'policy_illegal',
        note: 'Article 5 of the law on fraud: it sells a scam.',
      }),
    );
  });

  it('asks for a rule with a removal, and sends no replies once the choice goes back to "Keep it"', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    renderForm();

    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    await userEvent.click(screen.getByRole('checkbox', { name: 'Also delete the comments (3)' }));
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    expect(await screen.findByText('Choose the rule that it breaks.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('radio', { name: 'Keep it' }));
    expect(screen.queryByRole('checkbox', { name: /Also delete/ })).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    await waitFor(() => expect(decide).toHaveBeenCalledWith('c1', 'm1', { content_action: 'kept' }));
  });

  it('names the replies of a comment, and offers no box when nothing answers the item, nor for a resource or an event', async () => {
    const { unmount } = renderForm({ item_kind: 'comment' });
    await userEvent.click(screen.getByRole('radio', { name: 'Remove the comment' }));
    expect(screen.getByRole('checkbox', { name: 'Also delete the replies (3)' })).toBeInTheDocument();
    unmount();

    const second = renderForm({ current: { ...current, replies_count: 0 } });
    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    expect(screen.queryByRole('checkbox', { name: /Also delete/ })).not.toBeInTheDocument();
    second.unmount();

    for (const kind of ['resource', 'event'] as const) {
      const form = renderForm({ item_kind: kind, current: { ...current, replies_count: null } });
      await userEvent.click(screen.getByRole('radio', { name: `Remove the ${kind}` }));
      expect(screen.queryByRole('checkbox', { name: /Also delete/ })).not.toBeInTheDocument();
      form.unmount();
    }
  });

  it('removes the member with a keep after a question, which "Cancel" closes without a send', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    renderForm({ can_remove_member: true });

    await userEvent.click(screen.getByRole('checkbox', { name: 'Also remove Bruno Author from the community' }));
    await chooseRule('Harassment and hate');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    const dialog = await screen.findByRole('dialog', { name: 'Remove Bruno Author from Atlas Garden?' });
    expect(dialog).toHaveTextContent('They lose access to it and cannot join again by themselves. What they wrote stays.');
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus());
    await expectNoAxeViolations();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    expect(decide).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove Bruno Author' }));

    await waitFor(() =>
      expect(decide).toHaveBeenCalledWith('c1', 'm1', {
        content_action: 'kept',
        remove_member: true,
        ground: 'policy_harassment',
        note: null,
      }),
    );
  });

  it('sends the decision once when the person presses the button again while the question fades out (#1577)', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    renderForm({ can_remove_member: true });
    await userEvent.click(screen.getByRole('checkbox', { name: 'Also remove Bruno Author from the community' }));
    await chooseRule('Harassment and hate');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    const button = within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove Bruno Author' });

    fireEvent.click(button);
    // The action is over, and the question still fades out
    await act(async () => Promise.resolve());
    expect(button).toBeInTheDocument();
    expect(button).not.toHaveAttribute('aria-busy', 'true');
    fireEvent.click(button);

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(decide).toHaveBeenCalledOnce();
  });

  it('keeps a profile, or removes its member when the person may; never removes it as content', async () => {
    const decide = decideReturns({ ok: true, message: '', data: decided });
    const { unmount } = renderForm({ item_kind: 'profile', space: null, can_remove_member: false });
    expect(screen.getAllByRole('radio').map((radio) => radio.closest('label')?.textContent)).toEqual(['Keep it']);
    await expectNoAxeViolations();
    unmount();

    renderForm({ item_kind: 'profile', space: null, can_remove_member: true });
    await userEvent.click(screen.getByRole('radio', { name: 'Remove Bruno Author from the community' }));
    await chooseRule('Impersonation');
    await expectNoAxeViolations();
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove Bruno Author' }));

    await waitFor(() =>
      expect(decide).toHaveBeenCalledWith('c1', 'm1', {
        content_action: 'kept',
        remove_member: true,
        ground: 'policy_impersonation',
        note: null,
      }),
    );
  });

  it('keeps the profile of a person who left, and says that they left', async () => {
    renderForm({ item_kind: 'profile', space: null, current: null, can_remove_member: false });

    expect(screen.getByText('Bruno Author is no longer a member of this community.')).toBeInTheDocument();
    expect(screen.getAllByRole('radio').map((radio) => radio.closest('label')?.textContent)).toEqual(['Keep it']);
    await expectNoAxeViolations();
  });

  it('shows the refusal of a field next to it, and "You can no longer decide" when the right is gone', async () => {
    const decide = decideReturns({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is too long.'] } });
    renderForm();

    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    await chooseRule('Spam');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    expect(await screen.findByText('The note is too long.')).toHaveAttribute('role', 'alert');
    await waitFor(() => expect(screen.getByRole('textbox', { name: /Note to Bruno Author/ })).toHaveFocus());

    for (const status of [403, 404]) {
      decide.mockResolvedValue({ ok: false, status, message: 'Refused', errors: {} });
      await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
      await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('You can no longer decide on this report.'));
      expect(screen.getByRole('alert')).not.toHaveTextContent('Refused');
      expect(screen.getByRole('button', { name: 'Save decision' })).toHaveFocus();
      decide.mockResolvedValue({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is too long.'] } });
      await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
      await waitFor(() => expect(screen.queryByText('You can no longer decide on this report.')).not.toBeInTheDocument());
    }
    // The server can refuse a part of the decision only, and says which one
    decide.mockResolvedValue({ ok: false, status: 403, message: 'You cannot remove this member', errors: {}, isRule: true });
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('You cannot remove this member'));
    await expectNoAxeViolations();
  });

  it.each<[string, () => HTMLElement]>([
    ['content_action', () => screen.getByRole('radio', { name: 'Remove the post' })],
    ['remove_member', () => screen.getByRole('checkbox', { name: 'Also remove Bruno Author from the community' })],
    ['delete_replies', () => screen.getByRole('checkbox', { name: /^Also delete / })],
  ])('gives the focus to the control of "%s" when the server refuses it', async (field, control) => {
    decideReturns({ ok: false, status: 400, message: 'Invalid', errors: { [field]: ['This choice is not possible.'] } });
    renderForm({ can_remove_member: true });
    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    await chooseRule('Spam');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    expect(await screen.findByText('This choice is not possible.')).toHaveAttribute('role', 'alert');
    await waitFor(() => expect(control()).toHaveFocus());
  });

  it.each([
    ['before the question closes', false],
    ['after the question closed', true],
  ])('gives the focus to the refused field after the question about the member: an answer that comes %s', async (_name, late) => {
    let refuse: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.moderationCases, 'decide').mockReturnValue(
      new Promise((resolve) => {
        refuse = () => resolve({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is too long.'] } });
      }),
    );
    renderForm({ can_remove_member: true });
    await userEvent.click(screen.getByRole('checkbox', { name: 'Also remove Bruno Author from the community' }));
    await chooseRule('Harassment and hate');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove Bruno Author' }));
    const closed = () => waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    if (late) {
      await closed();
    }
    await act(async () => refuse());
    expect(screen.queryByRole('dialog') === null).toBe(late);
    await closed();

    const note = screen.getByRole('textbox', { name: /Note to Bruno Author/ });
    await waitFor(() => expect(note).toHaveFocus());
    // The question gives the focus back once it is closed: that is over too
    await act(() => new Promise((resolve) => setTimeout(resolve, 50)));
    expect(note).toHaveFocus();
  });

  it('asks before the words of a decision are lost, and not once it is saved (#1580)', async () => {
    const reload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    decideReturns({ ok: true, message: '', data: decided });
    const { onDecided } = renderForm();
    expect(reload()).toBe(false);

    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    await chooseRule('Spam');
    await userEvent.type(screen.getByRole('textbox', { name: /Note to Bruno Author/ }), 'Please read the rules');
    expect(reload()).toBe(true);

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    await waitFor(() => expect(onDecided).toHaveBeenCalled());
    expect(reload()).toBe(false);
  });

  it('gives the page the message of a refusal, and shows it next to "Save decision", in view, with the fields as they were', async () => {
    const inView = vi.fn();
    Element.prototype.scrollIntoView = inView;
    const decide = decideReturns({ ok: false, status: 409, message: 'Ana Admin decided already: Kept.', errors: {} });
    const { onStale, onDecided } = renderForm();

    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    await waitFor(() => expect(onStale).toHaveBeenCalledWith('Ana Admin decided already: Kept.'));

    decide.mockResolvedValue({ ok: false, status: 422, message: 'This post is no longer there.', errors: {} });
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));

    await waitFor(() => expect(onStale).toHaveBeenCalledWith('This post is no longer there.'));
    expect(onDecided).not.toHaveBeenCalled();
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent('This post is no longer there.');
    expect(screen.getByRole('button', { name: 'Save decision' }).parentElement?.parentElement).toContainElement(alert);
    expect(inView.mock.contexts.at(-1)).toBe(alert);
    expect(inView).toHaveBeenLastCalledWith({ block: 'nearest' });
    expect(screen.getByRole('button', { name: 'Save decision' })).toHaveFocus();
  });

  it('keeps "Save decision" busy and in the tab order while it sends', async () => {
    let finish: (value: Awaited<ReturnType<typeof knowiiApiClient.communities.moderationCases.decide>>) => void = () => undefined;
    const decide = vi
      .spyOn(knowiiApiClient.communities.moderationCases, 'decide')
      .mockImplementation(() => new Promise((resolve) => (finish = resolve)));
    renderForm();

    const save = screen.getByRole('button', { name: 'Save decision' });
    await userEvent.click(save);
    await waitFor(() => expect(save).toHaveAttribute('aria-busy', 'true'));
    expect(save).toHaveFocus();
    await expectNoAxeViolations();
    await userEvent.click(save);
    expect(decide).toHaveBeenCalledTimes(1);

    finish({ ok: true, message: '', data: decided });
    await waitFor(() => expect(save).not.toHaveAttribute('aria-busy', 'true'));
  });

  it('has no threat line without a contact address', () => {
    renderForm({}, '');

    expect(screen.queryByText(/A threat to the life or safety/)).not.toBeInTheDocument();
  });

  it('wraps a long name without a space: in the form, in its groups and in the question (#1817)', async () => {
    const name = 'B'.repeat(105);
    const { container } = renderForm({
      author: { cuid: 'u9', name, username: 'bruno', avatar_url: null },
      can_remove_member: true,
    });
    await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
    await userEvent.click(screen.getByRole('checkbox', { name: `Also remove ${name} from the community` }));

    // The form breaks a word that is too long, and its groups are never wider than the form
    expect(container.querySelector('form')).toHaveClass('wrap-anywhere');
    const groups = container.querySelectorAll('fieldset');
    expect(groups).toHaveLength(3);
    groups.forEach((group) => expect(group).toHaveClass('min-w-0'));

    await chooseRule('Spam');
    await userEvent.click(screen.getByRole('button', { name: 'Save decision' }));
    const dialog = await screen.findByRole('dialog', { name: `Remove ${name} from Atlas Garden?` });
    expect(within(dialog).getByRole('heading', { name: `Remove ${name} from Atlas Garden?` })).toHaveClass('wrap-anywhere');
    const confirm = within(dialog).getByRole('button', { name: `Remove ${name}` });
    expect(confirm).toHaveClass('whitespace-normal', 'wrap-anywhere', 'h-auto', 'min-h-10');
    expect(confirm).not.toHaveClass('whitespace-nowrap', 'h-10');
  });
});
