import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { MAIL_STOP_WORDS } from './mail-stop-words';
import { MailStopActions } from './MailStopActions';

const settings: NotificationEmailSettings = {
  rhythm: 'soon',
  quiet_hours: { from: '22:00', until: '08:00' },
  groups: { replies_and_mentions: true, direct_messages: true },
  paused_until: '2027-01-08T10:00:00.000000Z',
  stopped_communities: [],
  time_zone: 'Europe/Brussels',
};

const api = knowiiApiClient.notifications;
const saved = { ok: true as const, message: '', data: settings };
const refused = (status: number) => ({ ok: false as const, status, message: 'Failed', errors: {} });
const button = (name: string) => screen.getByRole('button', { name });

describe('the actions of the stop page for the reader of the account (#1393)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it.each([
    [MAIL_STOP_WORDS.pauseTwoWeeks, 'two_weeks'],
    [MAIL_STOP_WORDS.pauseOneMonth, 'one_month'],
  ] as const)('"%s" starts the pause, says its end in the zone of the account, and keeps the focus', async (name, duration) => {
    const pause = vi.spyOn(api, 'pauseEmail').mockResolvedValue(saved);
    const user = userEvent.setup();
    render(<MailStopActions communityCuid="c1" />);
    expect(screen.getByRole('status')).toBeEmptyDOMElement();

    await user.click(button(name));

    expect(pause).toHaveBeenCalledExactlyOnceWith(duration);
    expect(screen.getByRole('status')).toHaveTextContent(
      /^All notification email is paused until Friday 8 January 2027, 11:00 Central European (Standard )?Time\. You can change this in your notification settings\.$/,
    );
    expect(button(name)).toHaveFocus();
  });

  it('"Stop all email from this community" stops the community of the email, and names it nowhere', async () => {
    const stop = vi.spyOn(api, 'stopCommunityEmail').mockResolvedValue({
      ...saved,
      data: { ...settings, stopped_communities: [{ cuid: 'c1', name: 'Garden people', slug: 'garden' }] },
    });
    const user = userEvent.setup();
    const { container } = render(<MailStopActions communityCuid="c1" />);

    await user.click(button('Stop all email from this community'));

    expect(stop).toHaveBeenCalledExactlyOnceWith('c1');
    expect(screen.getByRole('status')).toHaveTextContent(
      'You will not get notification emails from this community any more. You can change this in your notification settings.',
    );
    expect(container).not.toHaveTextContent('Garden people');
    expect(button('Stop all email from this community')).toHaveFocus();
  });

  it('an email about several communities has no button for a community', () => {
    render(<MailStopActions communityCuid={null} />);

    expect(screen.getAllByRole('button').map((item) => item.textContent)).toEqual([
      MAIL_STOP_WORDS.pauseTwoWeeks,
      MAIL_STOP_WORDS.pauseOneMonth,
    ]);
  });

  it('a refusal is an alert, says no result and keeps the focus; the next action clears it', async () => {
    vi.spyOn(api, 'pauseEmail').mockResolvedValueOnce(saved).mockResolvedValueOnce(refused(500)).mockResolvedValue(saved);
    const user = userEvent.setup();
    render(<MailStopActions communityCuid="c1" />);
    await user.click(button(MAIL_STOP_WORDS.pauseTwoWeeks));

    await user.click(button(MAIL_STOP_WORDS.pauseOneMonth));

    expect(screen.getByRole('alert')).toHaveTextContent(MAIL_STOP_WORDS.failed);
    expect(screen.getByRole('status')).toBeEmptyDOMElement();
    expect(button(MAIL_STOP_WORDS.pauseOneMonth)).toHaveFocus();

    await user.click(button(MAIL_STOP_WORDS.pauseOneMonth));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it.each([403, 404])('a member who left the community reads why (%i)', async (status) => {
    vi.spyOn(api, 'stopCommunityEmail').mockResolvedValue(refused(status));
    const user = userEvent.setup();
    render(<MailStopActions communityCuid="c1" />);

    await user.click(button(MAIL_STOP_WORDS.stopCommunity));

    expect(screen.getByRole('alert')).toHaveTextContent('You are not in this community any more, so it sends you no email.');
  });

  it.each([403, 404])('a refused pause says nothing about the community (%i)', async (status) => {
    vi.spyOn(api, 'pauseEmail').mockResolvedValue(refused(status));
    render(<MailStopActions communityCuid="c1" />);

    await userEvent.click(button(MAIL_STOP_WORDS.pauseTwoWeeks));

    expect(screen.getByRole('alert')).toHaveTextContent(MAIL_STOP_WORDS.failed);
  });

  it('one call at a time: a second press, on any button, does nothing while the first one runs', async () => {
    const pause = vi.spyOn(api, 'pauseEmail').mockReturnValue(new Promise(() => undefined));
    const stop = vi.spyOn(api, 'stopCommunityEmail').mockResolvedValue(saved);
    render(<MailStopActions communityCuid="c1" />);

    const first = button(MAIL_STOP_WORDS.pauseTwoWeeks);
    first.focus();
    await userEvent.keyboard('{Enter}{Enter}');
    expect(first).toHaveAttribute('aria-busy', 'true');
    expect(first).toHaveFocus();
    await userEvent.click(button(MAIL_STOP_WORDS.stopCommunity));

    expect(pause).toHaveBeenCalledOnce();
    expect(stop).not.toHaveBeenCalled();
  });

  it('has no automated violation (axe), with a result and with an error', async () => {
    vi.spyOn(api, 'pauseEmail').mockResolvedValueOnce(saved).mockResolvedValue(refused(500));
    const { container } = render(<MailStopActions communityCuid="c1" />);

    for (const role of ['status', 'alert']) {
      await userEvent.click(button(MAIL_STOP_WORDS.pauseTwoWeeks));
      expect(screen.getByRole(role)).not.toBeEmptyDOMElement();
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    }
  });
});
