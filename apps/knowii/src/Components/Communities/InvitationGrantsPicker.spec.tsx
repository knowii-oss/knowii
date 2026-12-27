import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { useState } from 'react';
import type { InvitationAccessGroup, MemberTag } from '@knowii/common';
import type { InvitationGrants, InvitationGrantsPickerProps } from './InvitationGrantsPicker';
import { InvitationGrantsPicker, NO_INVITATION_GRANTS } from './InvitationGrantsPicker';
import { NO_END } from './AccessEnd';
import { INVITATION_WORDS } from './invitation-words';

const tag = (cuid: string, name: string, visibility: MemberTag['visibility'] = 'members'): MemberTag => ({
  cuid,
  name,
  color: 'teal',
  visibility,
  members_count: null,
  created_at: '2026-11-22T10:00:00.000000Z',
});

const groups: InvitationAccessGroup[] = [
  { cuid: 'g2', name: 'paid' },
  { cuid: 'g1', name: 'Alumni' },
];
const tags: MemberTag[] = [tag('t2', 'Onboarded', 'managers'), tag('t1', 'Founder')];

/**
 * The picker with its state, as a form holds it
 */
function Harness(
  props: Partial<InvitationGrantsPickerProps> & { initial?: InvitationGrants; onValue?: (value: InvitationGrants) => void },
) {
  const { initial = NO_INVITATION_GRANTS, onValue, ...rest } = props;
  const [value, setValue] = useState<InvitationGrants>(initial);
  return (
    <InvitationGrantsPicker
      accessGroups={groups}
      memberTags={tags}
      canGiveAccessGroups
      canGiveMemberTags
      canChooseLength
      value={value}
      onChange={(next) => {
        setValue(next);
        onValue?.(next);
      }}
      {...rest}
    />
  );
}

describe('InvitationGrantsPicker (#1390)', () => {
  it('opens a dialog with both fieldsets, by name; a tag of the managers says so to screen readers', async () => {
    render(<Harness />);

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = await screen.findByRole('dialog', { name: INVITATION_WORDS.pickerTitle });

    const groupSet = within(dialog).getByRole('group', { name: INVITATION_WORDS.pickerAccessGroups });
    expect(
      within(groupSet)
        .getAllByRole('checkbox')
        .map((box) => box.closest('label')?.textContent),
    ).toEqual(['Alumni', 'paid']);
    const tagSet = within(dialog).getByRole('group', { name: INVITATION_WORDS.pickerMemberTags });
    expect(within(tagSet).getByRole('checkbox', { name: 'Founder' })).toBeInTheDocument();
    expect(within(tagSet).getByRole('checkbox', { name: /^Onboarded ?\(managers only\)$/ })).toBeInTheDocument();

    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });

  it('counts the choice on its button, and Done puts the focus back on the button', async () => {
    let last: InvitationGrants = NO_INVITATION_GRANTS;
    render(<Harness onValue={(value) => (last = value)} />);

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Alumni' }));
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Founder' }));
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Alumni' }));
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'paid' }));
    await userEvent.click(within(dialog).getByRole('button', { name: INVITATION_WORDS.pickerDone }));

    expect(last).toEqual({ accessGroups: ['g2'], memberTags: ['t1'], length: NO_END });
    const button = await screen.findByRole('button', { name: INVITATION_WORDS.pickerButtonWithCount(2) });
    await waitFor(() => expect(button).toHaveFocus());
  });

  it('asks for how long only when a group is chosen, and keeps the dialog open for a wrong number of days (#1452)', async () => {
    let last: InvitationGrants = NO_INVITATION_GRANTS;
    render(<Harness onValue={(value) => (last = value)} />);
    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Founder' }));
    expect(within(dialog).queryByRole('group', { name: 'For how long' })).toBeNull();

    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'paid' }));
    const length = within(within(dialog).getByRole('group', { name: 'For how long' }));
    expect(length.getByRole('radio', { name: 'Without an end' })).toBeChecked();
    await userEvent.click(length.getByRole('radio', { name: 'For a number of days' }));
    const days = length.getByLabelText('Number of days');
    expect(days).toHaveValue('30');
    await userEvent.clear(days);
    await userEvent.type(days, '366');
    await userEvent.click(within(dialog).getByRole('button', { name: INVITATION_WORDS.pickerDone }));
    expect(length.getByRole('alert')).toHaveTextContent('Enter a number of days from 1 to 365');
    await waitFor(() => expect(days).toHaveFocus());

    await userEvent.clear(days);
    await userEvent.type(days, '14');
    await userEvent.click(within(dialog).getByRole('button', { name: INVITATION_WORDS.pickerDone }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(last).toEqual({ accessGroups: ['g2'], memberTags: ['t1'], length: { hasEnd: true, value: '14' } });
  });

  it('does the same as "Done" for Enter in the number of days, and the form around it does not go', async () => {
    const send = vi.fn((event: React.SubmitEvent) => event.preventDefault());
    let last: InvitationGrants = NO_INVITATION_GRANTS;
    render(
      <form aria-label="Invite" onSubmit={send}>
        <Harness onValue={(value) => (last = value)} />
        <button type="submit">Invite</button>
      </form>,
    );
    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = within(await screen.findByRole('dialog'));
    await userEvent.click(dialog.getByRole('checkbox', { name: 'paid' }));
    await userEvent.click(dialog.getByRole('radio', { name: 'For a number of days' }));
    const days = dialog.getByLabelText('Number of days');

    await userEvent.clear(days);
    await userEvent.type(days, '0{Enter}');
    expect(dialog.getByRole('alert')).toHaveTextContent('Enter a number of days from 1 to 365');
    await waitFor(() => expect(days).toHaveFocus());

    await userEvent.clear(days);
    await userEvent.type(days, '14{Enter}');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(last.length).toEqual({ hasEnd: true, value: '14' });
    expect(send).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('button', { name: INVITATION_WORDS.pickerButtonWithCount(1) })).toHaveFocus());
  });

  it('asks no length where a group cannot come for a number of days, as in an import from a file (#1452)', async () => {
    render(<Harness canChooseLength={false} />);
    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'paid' }));

    expect(within(dialog).queryByRole('group', { name: 'For how long' })).toBeNull();
    await userEvent.click(within(dialog).getByRole('button', { name: INVITATION_WORDS.pickerDone }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('shows one fieldset alone when the reader may give only that', async () => {
    render(<Harness canGiveAccessGroups={false} />);

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButton }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByRole('group', { name: INVITATION_WORDS.pickerAccessGroups })).not.toBeInTheDocument();
    expect(within(dialog).getByRole('group', { name: INVITATION_WORDS.pickerMemberTags })).toBeInTheDocument();
  });

  it('shows nothing when there is nothing that the reader may give', () => {
    const { container } = render(<Harness canGiveMemberTags={false} accessGroups={[]} />);

    expect(container).toBeEmptyDOMElement();
  });

  it('holds at most 20 tags: the 21st cannot be checked, and a polite status says why', async () => {
    const many = Array.from({ length: 21 }, (_, index) => tag(`m${index}`, `Tag ${String(index).padStart(2, '0')}`));
    render(
      <Harness memberTags={many} initial={{ accessGroups: [], memberTags: many.slice(0, 19).map((item) => item.cuid), length: NO_END }} />,
    );

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButtonWithCount(19) }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('status')).toHaveTextContent('');

    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Tag 19' }));
    expect(within(dialog).getByRole('status')).toHaveTextContent(INVITATION_WORDS.tagLimit(20));

    const last = within(dialog).getByRole('checkbox', { name: 'Tag 20' });
    expect(last).toHaveAttribute('aria-disabled', 'true');
    await userEvent.click(last);
    expect(last).not.toBeChecked();

    // A box that is checked can still be cleared, and the 21st can then be checked
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Tag 00' }));
    await userEvent.click(last);
    expect(last).toBeChecked();
  });

  it('gives the reason next to a group that cannot be chosen (#1391), and the box is off', async () => {
    render(
      <Harness
        initial={{ accessGroups: ['g2'], memberTags: [], length: NO_END }}
        accessGroupNote={(group) => (group.cuid === 'g2' ? { text: 'A rule gives this group', canCheck: false } : null)}
      />,
    );

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButtonWithCount(1) }));
    const dialog = await screen.findByRole('dialog');
    const box = within(dialog).getByRole('checkbox', { name: 'paid' });
    expect(box).toBeDisabled();
    expect(box).not.toBeChecked();
    expect(box).toHaveAccessibleDescription('A rule gives this group');
  });

  it('shows a note that does not block next to a group that can stay: the box is checked, and can be cleared and checked again (#1798)', async () => {
    let last: InvitationGrants | null = null;
    render(
      <Harness
        initial={{ accessGroups: ['g2'], memberTags: [], length: NO_END }}
        onValue={(value) => (last = value)}
        accessGroupNote={(group) => (group.cuid === 'g2' ? { text: 'An entitlement gives this group', canCheck: true } : null)}
      />,
    );

    await userEvent.click(screen.getByRole('button', { name: INVITATION_WORDS.pickerButtonWithCount(1) }));
    const dialog = await screen.findByRole('dialog');
    const box = within(dialog).getByRole('checkbox', { name: 'paid' });
    expect(box).toBeEnabled();
    expect(box).toBeChecked();
    expect(box).toHaveAccessibleDescription('An entitlement gives this group');

    await userEvent.click(box);
    expect(box).not.toBeChecked();
    expect(last).toEqual({ accessGroups: [], memberTags: [], length: NO_END });
    await userEvent.click(box);
    expect(box).toBeChecked();
  });
});

describe('InvitationGrantsPicker for an invite link (#1391)', () => {
  it('takes the words of the holder and a description of its button', async () => {
    render(
      <>
        <Harness
          description="A person gets them when they join through the link."
          tagLimitText={(limit) => `A link holds ${limit}`}
          aria-describedby="warning"
        />
        <p id="warning">Anyone who has this link can join.</p>
      </>,
    );

    const button = screen.getByRole('button', { name: INVITATION_WORDS.pickerButton });
    expect(button).toHaveAccessibleDescription('Anyone who has this link can join.');
    await userEvent.click(button);
    expect(await screen.findByText('A person gets them when they join through the link.')).toBeInTheDocument();
    expect(screen.queryByText(INVITATION_WORDS.pickerDescription)).toBeNull();
  });
});
