import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS as WORDS } from '@/Components/Notifications/email-settings-words';
import { EmailSettingsForm } from './EmailSettingsForm';

const api = knowiiApiClient.notifications;

const stored: NotificationEmailSettings = {
  rhythm: 'soon',
  quiet_hours: { from: '22:00', until: '08:00' },
  groups: { replies_and_mentions: true, direct_messages: true },
  paused_until: null,
  stopped_communities: [],
  time_zone: 'UTC',
};

type Answer = ApiResult<NotificationEmailSettings>;
const accepts = (changes: Partial<NotificationEmailSettings> = {}): Answer => ({ ok: true, message: '', data: { ...stored, ...changes } });
const refused: Answer = { ok: false, status: 422, message: 'Failed', errors: {} };
// No clear answer: the server can have taken the value
const lost: Answer = { ok: false, status: 0, message: 'Failed', errors: {} };

// An answer that the test gives when it wants
function later() {
  let answer: (value: Answer) => void = () => undefined;
  const promise = new Promise<Answer>((resolve) => {
    answer = resolve;
  });
  return { promise, answer: (value: Answer) => act(async () => answer(value)) };
}

const community = (cuid: string, name: string) => ({ cuid, name, slug: cuid });
const onStatus = vi.fn<(text: string) => void>();

interface Options {
  timeZone?: string | null;
  verified?: boolean;
  suppressed?: boolean;
}

const form = ({ timeZone = 'Europe/Paris', verified = true, suppressed = false }: Options = {}) => (
  <EmailSettingsForm timeZone={timeZone} verified={verified} suppressed={suppressed} onStatus={onStatus} />
);

async function renderForm(changes: Partial<NotificationEmailSettings> = {}, options: Options = {}) {
  vi.spyOn(api, 'emailSettings').mockResolvedValue(accepts(changes));
  const view = render(form(options));
  await screen.findByRole('group', { name: WORDS.rhythmLegend });
  return view;
}

const radio = (name: string) => screen.getByRole('radio', { name });
const toggle = (name: string) => screen.getByRole('switch', { name });
const button = (name: string) => screen.getByRole('button', { name });
const time = (name: string) => screen.getByLabelText<HTMLInputElement>(name);
const setTime = (name: string, value: string) => fireEvent.change(time(name), { target: { value } });

describe('the email settings of a member (#1393)', () => {
  beforeEach(() => {
    onStatus.mockClear();
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-25T10:00:00Z') });
    // jsdom has no scrollIntoView
    Element.prototype.scrollIntoView = vi.fn();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('says that it loads, then shows the stored values', async () => {
    const read = later();
    vi.spyOn(api, 'emailSettings').mockReturnValue(read.promise);
    render(form());
    expect(screen.getByText(WORDS.loading)).toHaveAttribute('aria-busy', 'true');

    await read.answer(accepts({ rhythm: 'twice_a_day', groups: { replies_and_mentions: true, direct_messages: false } }));

    expect(radio('Twice a day')).toBeChecked();
    expect(toggle('Replies and mentions')).toBeChecked();
    expect(toggle('Direct messages')).not.toBeChecked();
    expect(time('Quiet hours start')).toHaveValue('22:00');
    expect(time('Quiet hours end')).toHaveValue('08:00');
    expect(screen.queryByText(WORDS.loading)).not.toBeInTheDocument();
  });

  it('says so when the settings do not load', async () => {
    vi.spyOn(api, 'emailSettings').mockResolvedValue(refused);
    render(form());

    expect(await screen.findByRole('alert')).toHaveTextContent(WORDS.loadFailed);
  });

  it('the emails about the account are a text with the reason, not a control', async () => {
    await renderForm();

    const region = screen.getByRole('region', { name: 'Emails about your account' });
    expect(region).toHaveTextContent(
      'You cannot turn off sign-in links, password resets, the emails about your account, the emails about a decision on your content or your membership, and the emails about the result of your reports.',
    );
    expect(within(region).queryByRole('switch')).not.toBeInTheDocument();
  });

  it('says that a person gets an email about new reports or the end of an access, without a switch', async () => {
    await renderForm();

    const group = screen.getByRole('group', { name: 'What the emails are about' });
    expect(
      within(group).getByText('If you decide on reports in a community, you also get an email about new reports.'),
    ).toBeInTheDocument();
    expect(within(group).getByText('If your access to a group has an end, you also get an email some days before it.')).toBeInTheDocument();
    expect(within(group).getAllByRole('switch')).toHaveLength(2);
  });

  describe('the rhythm', () => {
    it('three radios in a fieldset, each one with its description', async () => {
      await renderForm();

      const group = screen.getByRole('group', { name: 'Email me when I am away' });
      expect(within(group).getAllByRole('radio')).toHaveLength(3);
      expect(radio('Soon, then together')).toHaveAccessibleDescription(WORDS.rhythms.soon.description);
      expect(radio('Twice a day')).toHaveAccessibleDescription(WORDS.rhythms.twice_a_day.description);
      expect(radio('Never')).toHaveAccessibleDescription(WORDS.rhythms.never.description);
    });

    it('saves a choice at once and says "Saved"', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ rhythm: 'never' }));
      await renderForm();

      await userEvent.click(radio('Never'));

      expect(save).toHaveBeenCalledExactlyOnceWith({ rhythm: 'never' });
      expect(radio('Never')).toBeChecked();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
    });

    it('a second choice during a save wins, with one request at a time', async () => {
      const first = later();
      const save = vi
        .spyOn(api, 'updateEmailSettings')
        .mockReturnValueOnce(first.promise)
        .mockResolvedValue(accepts({ rhythm: 'never' }));
      await renderForm();

      await userEvent.click(radio('Twice a day'));
      await userEvent.click(radio('Never'));
      expect(save).toHaveBeenCalledOnce();
      expect(radio('Never')).toBeChecked();
      await first.answer(accepts({ rhythm: 'twice_a_day' }));

      expect(save.mock.calls).toEqual([[{ rhythm: 'twice_a_day' }], [{ rhythm: 'never' }]]);
      expect(radio('Never')).toBeChecked();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
    });

    it('a refused first choice does not take the second one away', async () => {
      const first = later();
      const save = vi
        .spyOn(api, 'updateEmailSettings')
        .mockReturnValueOnce(first.promise)
        .mockResolvedValue(accepts({ rhythm: 'never' }));
      await renderForm();

      await userEvent.click(radio('Twice a day'));
      await userEvent.click(radio('Never'));
      await first.answer(refused);

      expect(save.mock.calls).toEqual([[{ rhythm: 'twice_a_day' }], [{ rhythm: 'never' }]]);
      expect(radio('Never')).toBeChecked();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('a choice after a save is sent too', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts());
      await renderForm();

      await userEvent.click(radio('Twice a day'));
      await userEvent.click(radio('Never'));

      expect(save.mock.calls).toEqual([[{ rhythm: 'twice_a_day' }], [{ rhythm: 'never' }]]);
    });

    it.each([
      ['a refusal: the server has the first value, and nothing more is sent', refused, 1],
      ['a lost answer: nobody knows what the server has, so the first value is sent', lost, 2],
      ['an error of the server: the same', { ...lost, status: 502 }, 2],
    ] as const)('back to the first value after %s', async (_name, answer, calls) => {
      const first = later();
      const save = vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(first.promise).mockResolvedValue(accepts());
      await renderForm();

      await userEvent.click(radio('Never'));
      await userEvent.click(radio('Soon, then together'));
      await first.answer(answer);

      expect(save.mock.calls).toEqual([[{ rhythm: 'never' }], [{ rhythm: 'soon' }]].slice(0, calls));
      expect(radio('Soon, then together')).toBeChecked();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
    });

    it('a refused choice goes back to the old one, with an alert and the focus on the radio; the next choice clears it', async () => {
      vi.spyOn(api, 'updateEmailSettings')
        .mockResolvedValueOnce(refused)
        .mockResolvedValue(accepts({ rhythm: 'never' }));
      await renderForm();

      await userEvent.click(radio('Never'));

      expect(within(screen.getByRole('group', { name: WORDS.rhythmLegend })).getByRole('alert')).toHaveTextContent('Not saved. Retry.');
      expect(radio('Soon, then together')).toBeChecked();
      expect(radio('Never')).toHaveFocus();
      expect(onStatus).not.toHaveBeenCalled();

      await userEvent.click(radio('Never'));
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
      expect(radio('Never')).toBeChecked();
    });
  });

  describe('what the emails are about', () => {
    it('has the switch about cohorts only when the settings hold it (#2064)', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ groups: { ...stored.groups, cohorts: false } }));
      const { unmount } = await renderForm();
      expect(screen.queryByText('Cohorts')).not.toBeInTheDocument();
      unmount();

      await renderForm({ groups: { ...stored.groups, cohorts: true } });
      await userEvent.click(toggle('Cohorts'));
      expect(save).toHaveBeenCalledExactlyOnceWith({ groups: { cohorts: false } });
      expect(toggle('Cohorts')).not.toBeChecked();
    });

    it('has the switch about the places for members only when the settings hold it (#1910)', async () => {
      const { unmount } = await renderForm();
      expect(screen.getAllByRole('switch')).toHaveLength(2);
      expect(screen.queryByText('Places for members')).not.toBeInTheDocument();
      unmount();

      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ groups: { ...stored.groups, member_places: false } }));
      await renderForm({ groups: { ...stored.groups, member_places: true } });
      expect(toggle('Places for members')).toBeChecked();
      expect(screen.getByText('A community that you manage has few places left for new members, or none.')).toBeInTheDocument();

      await userEvent.click(toggle('Places for members'));

      expect(save).toHaveBeenCalledExactlyOnceWith({ groups: { member_places: false } });
      expect(toggle('Places for members')).not.toBeChecked();

      // The person manages no community any more when the answer comes: the switch stays under their hand
      save.mockResolvedValue(accepts({ groups: stored.groups }));
      await userEvent.click(toggle('Places for members'));
      await waitFor(() => expect(save).toHaveBeenCalledTimes(2));
      expect(toggle('Places for members')).toBeChecked();
    });

    it.each([
      ['Replies and mentions', 'replies_and_mentions'],
      ['Direct messages', 'direct_messages'],
    ] as const)('"%s" saves its own group at once', async (name, group) => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ groups: { ...stored.groups, [group]: false } }));
      await renderForm();

      await userEvent.click(toggle(name));

      expect(save).toHaveBeenCalledExactlyOnceWith({ groups: { [group]: false } });
      expect(toggle(name)).not.toBeChecked();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
    });

    it('a refused change puts the switch back, with an alert and the focus on the switch', async () => {
      vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(refused);
      await renderForm();

      await userEvent.click(toggle('Direct messages'));

      expect(screen.getByRole('alert')).toHaveTextContent('Not saved. Retry.');
      expect(toggle('Direct messages')).toBeChecked();
      expect(toggle('Direct messages')).toHaveFocus();
      expect(onStatus).not.toHaveBeenCalled();
    });

    it('two changes at the same time: the answer of one does not write the value of the other', async () => {
      const [first, second] = [later(), later()];
      vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
      await renderForm();
      await userEvent.click(toggle('Replies and mentions'));
      await userEvent.click(toggle('Direct messages'));

      // The server took both; the answer of the first call is older and comes last
      await second.answer(accepts({ groups: { replies_and_mentions: false, direct_messages: false } }));
      await first.answer(accepts({ groups: { replies_and_mentions: false, direct_messages: true } }));

      expect(toggle('Replies and mentions')).not.toBeChecked();
      expect(toggle('Direct messages')).not.toBeChecked();
    });
  });

  describe('the quiet hours', () => {
    const group = () => screen.getByRole('group', { name: 'Quiet hours' });

    it('says the result with the zone of the account, else the zone of the instance', async () => {
      const { rerender } = await renderForm();
      expect(group()).toHaveTextContent('No email from 22:00 to 08:00, Paris time.');
      expect(time('Quiet hours start')).toHaveAccessibleDescription('No email from 22:00 to 08:00, Paris time.');

      rerender(form({ timeZone: null }));
      expect(group()).toHaveTextContent('No email from 22:00 to 08:00, UTC');
    });

    it('saves when the member leaves the field, not while the member types', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ quiet_hours: { from: '21:00', until: '08:00' } }));
      await renderForm();

      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '21:00');
      expect(save).not.toHaveBeenCalled();
      await userEvent.click(time('Quiet hours end'));

      // Only the time that changed
      expect(save).toHaveBeenCalledExactlyOnceWith({ quiet_hours: { from: '21:00' } });
      expect(group()).toHaveTextContent('No email from 21:00 to 08:00, Paris time.');
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('Saved');
    });

    it('Enter saves too, once, and keeps the focus', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ quiet_hours: { from: '22:00', until: '07:00' } }));
      await renderForm();

      await userEvent.click(time('Quiet hours end'));
      setTime('Quiet hours end', '07:00');
      await userEvent.keyboard('{Enter}');
      expect(time('Quiet hours end')).toHaveFocus();
      await userEvent.tab();

      expect(save).toHaveBeenCalledExactlyOnceWith({ quiet_hours: { until: '07:00' } });
    });

    it('shows the other time as the answer gives it, and never writes the old one back', async () => {
      // Another tab changed the end
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ quiet_hours: { from: '21:00', until: '06:00' } }));
      await renderForm();

      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '21:00');
      await userEvent.click(time('Quiet hours end'));
      await waitFor(() => expect(time('Quiet hours end')).toHaveValue('06:00'));
      expect(group()).toHaveTextContent('No email from 21:00 to 06:00, Paris time.');

      await userEvent.tab();
      expect(save).toHaveBeenCalledOnce();
      // An empty field goes back to the time of the answer
      setTime('Quiet hours end', '');
      fireEvent.blur(time('Quiet hours end'));
      expect(time('Quiet hours end')).toHaveValue('06:00');
      // The time of before is a change now, so it is sent
      setTime('Quiet hours end', '08:00');
      fireEvent.blur(time('Quiet hours end'));
      expect(save).toHaveBeenLastCalledWith({ quiet_hours: { until: '08:00' } });
    });

    it('a time that the member types stays when the answer of the other one brings another value', async () => {
      const first = later();
      vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(first.promise);
      await renderForm();
      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '21:00');
      await userEvent.click(time('Quiet hours end'));
      setTime('Quiet hours end', '05:00');

      await first.answer(accepts({ quiet_hours: { from: '21:00', until: '06:00' } }));

      expect(time('Quiet hours end')).toHaveValue('05:00');
    });

    it('a time that changes again during its save stays, and is sent after it', async () => {
      const first = later();
      const second = later();
      const save = vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
      await renderForm();
      for (const start of ['21:00', '20:00']) {
        setTime('Quiet hours start', start);
        fireEvent.blur(time('Quiet hours start'));
      }

      await first.answer(accepts({ quiet_hours: { from: '21:00', until: '08:00' } }));
      expect(time('Quiet hours start')).toHaveValue('20:00');
      expect(save).toHaveBeenLastCalledWith({ quiet_hours: { from: '20:00' } });

      await second.answer(accepts({ quiet_hours: { from: '20:00', until: '08:00' } }));
      expect(time('Quiet hours start')).toHaveValue('20:00');
      expect(group()).toHaveTextContent('No email from 20:00 to 08:00, Paris time.');
    });

    it.each([
      ['the answer of the start comes last', ['until', 'from']],
      ['the answer of the end comes last', ['from', 'until']],
    ] as const)('two saves at the same time: %s, and both new times show', async (_name, order) => {
      const answers = { from: later(), until: later() };
      vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(answers.from.promise).mockReturnValueOnce(answers.until.promise);
      await renderForm();
      setTime('Quiet hours start', '21:00');
      fireEvent.blur(time('Quiet hours start'));
      setTime('Quiet hours end', '07:00');
      fireEvent.blur(time('Quiet hours end'));

      // Each answer has the other time as it was before the save of that time
      const values = { from: { from: '21:00', until: '08:00' }, until: { from: '22:00', until: '07:00' } };
      for (const name of order) {
        await answers[name].answer(accepts({ quiet_hours: values[name] }));
      }

      expect(time('Quiet hours start')).toHaveValue('21:00');
      expect(time('Quiet hours end')).toHaveValue('07:00');
      expect(group()).toHaveTextContent('No email from 21:00 to 07:00, Paris time.');
    });

    it('shows the time of the other tab when the save of this one fails: the field and the text say the same', async () => {
      const until = later();
      vi.spyOn(api, 'updateEmailSettings')
        .mockReturnValueOnce(until.promise)
        .mockResolvedValueOnce(accepts({ quiet_hours: { from: '21:00', until: '06:00' } }));
      await renderForm();
      setTime('Quiet hours end', '07:00');
      fireEvent.blur(time('Quiet hours end'));
      setTime('Quiet hours start', '21:00');
      fireEvent.blur(time('Quiet hours start'));
      await waitFor(() => expect(group()).toHaveTextContent('No email from 21:00 to 06:00, Paris time.'));
      expect(time('Quiet hours end')).toHaveValue('07:00');

      await until.answer(refused);

      expect(time('Quiet hours end')).toHaveValue('06:00');
    });

    it.each(['Quiet hours start', 'Quiet hours end'])('is busy while "%s" is saved', async (name) => {
      const answer = later();
      vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(answer.promise);
      await renderForm();
      setTime(name, '21:00');
      fireEvent.blur(time(name));

      expect(group()).toHaveAttribute('aria-busy', 'true');
      await answer.answer(refused);
      expect(group()).not.toHaveAttribute('aria-busy');
    });

    it('a field that did not change, or that has its old time again, saves nothing and says nothing', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings');
      await renderForm();

      await userEvent.click(time('Quiet hours start'));
      await userEvent.tab();
      setTime('Quiet hours start', '21:00');
      setTime('Quiet hours start', '22:00');
      await act(async () => fireEvent.blur(time('Quiet hours start')));

      expect(save).not.toHaveBeenCalled();
      expect(onStatus).not.toHaveBeenCalled();
    });

    it('the same time twice means no quiet hours, and the text says so', async () => {
      await renderForm({ quiet_hours: { from: '08:00', until: '08:00' } });

      expect(group()).toHaveTextContent('No quiet hours: an email can come at any time.');
    });

    it('an empty field is not saved: the saved time comes back, with an alert', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings');
      await renderForm();

      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '');
      await userEvent.tab();

      expect(save).not.toHaveBeenCalled();
      expect(within(group()).getByRole('alert')).toHaveTextContent('Not saved. Choose a time.');
      expect(time('Quiet hours start')).toHaveValue('22:00');
    });

    it('a refused time goes back to the saved one, with an alert', async () => {
      vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(refused);
      await renderForm();

      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '20:00');
      await userEvent.keyboard('{Enter}');

      expect(await within(group()).findByRole('alert')).toHaveTextContent('Not saved. Retry.');
      expect(time('Quiet hours start')).toHaveValue('22:00');
      expect(time('Quiet hours start')).toHaveFocus();
      expect(group()).toHaveTextContent('No email from 22:00 to 08:00, Paris time.');
      expect(onStatus).not.toHaveBeenCalled();
    });
  });

  describe('the quiet hours after a refusal', () => {
    it('a refused start goes back alone: the end that the member types stays, and is saved', async () => {
      const first = later();
      const save = vi
        .spyOn(api, 'updateEmailSettings')
        .mockReturnValueOnce(first.promise)
        .mockResolvedValue(accepts({ quiet_hours: { from: '22:00', until: '06:30' } }));
      await renderForm();
      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '21:00');
      await userEvent.click(time('Quiet hours end'));
      setTime('Quiet hours end', '06:30');

      await first.answer(refused);
      expect(time('Quiet hours start')).toHaveValue('22:00');
      expect(time('Quiet hours end')).toHaveValue('06:30');

      await userEvent.tab();
      expect(save).toHaveBeenLastCalledWith({ quiet_hours: { until: '06:30' } });
    });

    it('a refused end goes back alone too', async () => {
      const first = later();
      vi.spyOn(api, 'updateEmailSettings').mockReturnValueOnce(first.promise);
      await renderForm();
      await userEvent.click(time('Quiet hours end'));
      setTime('Quiet hours end', '07:00');
      await userEvent.click(time('Quiet hours start'));
      setTime('Quiet hours start', '21:30');

      await first.answer(refused);

      expect(time('Quiet hours start')).toHaveValue('21:30');
      expect(time('Quiet hours end')).toHaveValue('08:00');
    });

    it('the alert goes at the next try', async () => {
      vi.spyOn(api, 'updateEmailSettings').mockResolvedValueOnce(refused).mockReturnValue(later().promise);
      await renderForm();
      const tryStart = async () => {
        await userEvent.click(time('Quiet hours start'));
        setTime('Quiet hours start', '20:00');
        await userEvent.keyboard('{Enter}');
      };

      await tryStart();
      expect(screen.getByRole('alert')).toBeInTheDocument();
      await tryStart();
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
  });

  describe('the pause', () => {
    const until = '2027-01-08T10:00:00.000000Z';
    const paused = /^All notification email is paused until Friday 8 January 2027, 11:00 Central European (Standard )?Time\.$/;

    it.each([
      ['Pause for 2 weeks', 'two_weeks'],
      ['Pause for 1 month', 'one_month'],
    ] as const)('"%s": the end shows and is said, and the focus goes to "End the pause"', async (name, duration) => {
      const pause = vi.spyOn(api, 'pauseEmail').mockResolvedValue(accepts({ paused_until: until }));
      await renderForm();
      // 44 px on a phone, and inside the card with large text
      expect(button(name)).toHaveClass('max-w-full', 'whitespace-normal', 'max-md:min-h-11');

      await userEvent.click(button(name));

      expect(pause).toHaveBeenCalledExactlyOnceWith(duration);
      expect(screen.getByText(paused)).toBeInTheDocument();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(paused));
      expect(screen.queryByRole('button', { name })).not.toBeInTheDocument();
      expect(button('End the pause')).toHaveFocus();
    });

    it('"End the pause" ends it, and the focus goes to the first pause', async () => {
      const end = vi.spyOn(api, 'endEmailPause').mockResolvedValue(accepts());
      await renderForm({ paused_until: until });

      expect(button('End the pause')).toHaveClass('max-w-full', 'whitespace-normal', 'max-md:min-h-11');
      await userEvent.click(button('End the pause'));

      expect(end).toHaveBeenCalledOnce();
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('The pause is over');
      expect(button('Pause for 2 weeks')).toHaveFocus();
    });

    it('a refusal keeps the state, with an alert and the focus on the button', async () => {
      vi.spyOn(api, 'endEmailPause').mockResolvedValue(refused);
      await renderForm({ paused_until: until });

      await userEvent.click(button('End the pause'));

      expect(screen.getByRole('alert')).toHaveTextContent('Not saved. Retry.');
      expect(screen.getByText(paused)).toBeInTheDocument();
      expect(button('End the pause')).toHaveFocus();
    });

    it('a pause works after a refusal, and the alert goes at the next try', async () => {
      const second = later();
      const pause = vi.spyOn(api, 'pauseEmail').mockResolvedValueOnce(refused).mockReturnValue(second.promise);
      await renderForm();

      await userEvent.click(button('Pause for 2 weeks'));
      expect(screen.getByRole('alert')).toBeInTheDocument();
      await userEvent.click(button('Pause for 2 weeks'));
      expect(pause).toHaveBeenCalledTimes(2);
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();

      await second.answer(accepts({ paused_until: until }));
      expect(screen.getByText(paused)).toBeInTheDocument();
    });

    it('does not take the focus from a member who moved on', async () => {
      const answer = later();
      vi.spyOn(api, 'pauseEmail').mockReturnValue(answer.promise);
      await renderForm();

      await userEvent.click(button('Pause for 2 weeks'));
      await userEvent.click(time('Quiet hours start'));
      await answer.answer(accepts({ paused_until: until }));

      expect(button('End the pause')).toBeInTheDocument();
      expect(time('Quiet hours start')).toHaveFocus();
    });

    it('a pause that ends while the page is open gives the pauses back, and keeps the focus in place', async () => {
      vi.useFakeTimers({ now: new Date('2027-01-08T09:58:30Z') });
      vi.spyOn(api, 'emailSettings').mockResolvedValue(accepts({ paused_until: until }));
      render(form());
      await act(async () => vi.advanceTimersByTimeAsync(60_000));
      expect(screen.getByText(paused)).toBeInTheDocument();
      act(() => button('End the pause').focus());

      await act(async () => vi.advanceTimersByTimeAsync(60_000));

      expect(screen.queryByText(paused)).not.toBeInTheDocument();
      expect(button('Pause for 2 weeks')).toHaveFocus();
    });

    it('one call at a time', async () => {
      const pause = vi.spyOn(api, 'pauseEmail').mockReturnValue(later().promise);
      await renderForm();

      await userEvent.click(button('Pause for 2 weeks'));
      await userEvent.click(button('Pause for 1 month'));

      expect(pause).toHaveBeenCalledOnce();
    });
  });

  describe('the communities without email', () => {
    const three = [community('a', 'Apples'), community('b', 'Birds'), community('c', 'Cats')];
    const names = () =>
      within(screen.getByRole('region', { name: WORDS.communitiesTitle }))
        .queryAllByRole('button')
        .map((item) => item.textContent);

    it('says so when there is none', async () => {
      await renderForm();

      expect(screen.getByText(WORDS.communitiesNone)).toBeInTheDocument();
    });

    it('"Turn on again" names its community, takes the row away and gives the focus to the next one, then to the title', async () => {
      const turnOn = vi.spyOn(api, 'turnOnCommunityEmail').mockResolvedValue(accepts());
      await renderForm({ stopped_communities: three });
      expect(names()).toEqual(['Turn on again: Apples', 'Turn on again: Birds', 'Turn on again: Cats']);

      await userEvent.click(button('Turn on again: Birds'));
      expect(turnOn).toHaveBeenCalledExactlyOnceWith('b');
      expect(onStatus).toHaveBeenLastCalledWith('The email from Birds is on again');
      expect(names()).toEqual(['Turn on again: Apples', 'Turn on again: Cats']);
      expect(button('Turn on again: Cats')).toHaveFocus();

      await userEvent.click(button('Turn on again: Cats'));
      expect(button('Turn on again: Apples')).toHaveFocus();

      await userEvent.click(button('Turn on again: Apples'));
      expect(screen.getByRole('heading', { name: WORDS.communitiesTitle })).toHaveFocus();
      expect(screen.getByText(WORDS.communitiesNone)).toBeInTheDocument();
    });

    it('does not take the focus from a member who moved on', async () => {
      const answer = later();
      vi.spyOn(api, 'turnOnCommunityEmail').mockReturnValue(answer.promise);
      await renderForm({ stopped_communities: three });

      await userEvent.click(button('Turn on again: Birds'));
      act(() => radio('Soon, then together').focus());
      await answer.answer(accepts());

      expect(names()).toHaveLength(2);
      expect(radio('Soon, then together')).toHaveFocus();
    });

    it.each([403, 404])('a member who is not in the community any more (%i): the row goes, and the status says why', async (status) => {
      vi.spyOn(api, 'turnOnCommunityEmail').mockResolvedValue({ ...refused, status });
      await renderForm({ stopped_communities: three });

      await userEvent.click(button('Turn on again: Birds'));

      expect(names()).toEqual(['Turn on again: Apples', 'Turn on again: Cats']);
      expect(onStatus).toHaveBeenCalledExactlyOnceWith('You are not in this community any more, so it sends you no email.');
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
      expect(button('Turn on again: Cats')).toHaveFocus();
    });

    it('the alert goes at the next try', async () => {
      vi.spyOn(api, 'turnOnCommunityEmail').mockResolvedValueOnce(refused).mockReturnValue(later().promise);
      await renderForm({ stopped_communities: three });

      await userEvent.click(button('Turn on again: Birds'));
      expect(screen.getByRole('alert')).toBeInTheDocument();
      await userEvent.click(button('Turn on again: Birds'));

      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('a refusal keeps the row, with an alert in it and the focus on the button', async () => {
      vi.spyOn(api, 'turnOnCommunityEmail').mockResolvedValue(refused);
      await renderForm({ stopped_communities: three });

      await userEvent.click(button('Turn on again: Birds'));

      const row = screen.getByText('Birds', { selector: 'li > span' }).closest('li') as HTMLElement;
      expect(within(row).getByRole('alert')).toHaveTextContent('Not saved. Retry.');
      expect(button('Turn on again: Birds')).toHaveFocus();
      expect(names()).toHaveLength(3);
    });
  });

  describe('an address that gets no email', () => {
    it('not verified: the text says why, there is no control, and nothing is read', () => {
      const read = vi.spyOn(api, 'emailSettings');
      const { container } = render(form({ verified: false }));

      expect(container).toHaveTextContent(WORDS.notVerified);
      expect(container.querySelector('input, button')).toBeNull();
      expect(read).not.toHaveBeenCalled();
    });

    it('suppressed: every control stays in the tab order, says why, and changes nothing', async () => {
      const calls = [
        vi.spyOn(api, 'updateEmailSettings'),
        vi.spyOn(api, 'pauseEmail'),
        vi.spyOn(api, 'endEmailPause'),
        vi.spyOn(api, 'turnOnCommunityEmail'),
      ];
      const { container } = await renderForm({ stopped_communities: [community('a', 'Apples')] }, { suppressed: true });

      expect(screen.getAllByText(WORDS.suppressed).length).toBeGreaterThan(0);
      const controls = [...container.querySelectorAll<HTMLElement>('input, button')];
      expect(controls.length).toBeGreaterThanOrEqual(10);
      for (const control of controls) {
        expect(control).toHaveAttribute('aria-disabled', 'true');
        expect(control).toBeEnabled();
        expect(control).toHaveAccessibleDescription(expect.stringContaining(WORDS.suppressed));
        fireEvent.click(control);
      }
      setTime('Quiet hours start', '20:00');
      fireEvent.blur(time('Quiet hours start'));

      expect(radio('Soon, then together')).toBeChecked();
      calls.forEach((call) => expect(call).not.toHaveBeenCalled());
    });

    it('the choices work again when the address works again', async () => {
      const save = vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(accepts({ rhythm: 'never' }));
      const { rerender } = await renderForm({}, { suppressed: true });

      rerender(form());
      await userEvent.click(radio('Never'));

      expect(screen.queryByText(WORDS.suppressed)).not.toBeInTheDocument();
      expect(save).toHaveBeenCalledOnce();
    });
  });

  it('works with the keyboard alone: Tab reaches every control in the order of the page, Space turns a switch', async () => {
    const save = vi
      .spyOn(api, 'updateEmailSettings')
      .mockResolvedValue(accepts({ groups: { replies_and_mentions: false, direct_messages: true } }));
    await renderForm({ stopped_communities: [community('a', 'Apples')] });

    const order = [
      radio('Soon, then together'),
      toggle('Replies and mentions'),
      toggle('Direct messages'),
      time('Quiet hours start'),
      time('Quiet hours end'),
      button('Pause for 2 weeks'),
      button('Pause for 1 month'),
      button('Turn on again: Apples'),
    ];
    for (const control of order) {
      await userEvent.tab();
      expect(control).toHaveFocus();
    }

    toggle('Replies and mentions').focus();
    await userEvent.keyboard(' ');
    expect(save).toHaveBeenCalledOnce();
    expect(toggle('Replies and mentions')).toHaveFocus();
  });

  it('has targets of 44 px on a phone', async () => {
    await renderForm({ stopped_communities: [community('a', 'Apples')] });

    for (const name of ['Pause for 2 weeks', 'Pause for 1 month']) {
      expect(button(name)).toHaveClass('max-md:min-h-11');
    }
    expect(button('Turn on again: Apples')).toHaveClass('touch-target');
    expect(time('Quiet hours start')).toHaveClass('h-11');
    expect(radio('Never').closest('label')).toHaveClass('min-h-11');
  });

  it.each([
    ['the settings', {}, {}],
    ['a pause and a stopped community', { paused_until: '2027-01-08T10:00:00Z', stopped_communities: [community('a', 'Apples')] }, {}],
    ['a suppressed address', { stopped_communities: [community('a', 'Apples')] }, { suppressed: true }],
  ] as const)('has no automated violation (axe): %s', async (_name, changes, options) => {
    const { container } = await renderForm(changes as Partial<NotificationEmailSettings>, options);

    const results = await axe.run(container, {
      rules: { 'color-contrast': { enabled: false }, region: { enabled: false }, 'heading-order': { enabled: false } },
    });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });

  it('has no automated violation (axe) with an alert at each part', async () => {
    vi.spyOn(api, 'updateEmailSettings').mockResolvedValue(refused);
    vi.spyOn(api, 'pauseEmail').mockResolvedValue(refused);
    vi.spyOn(api, 'turnOnCommunityEmail').mockResolvedValue(refused);
    const { container } = await renderForm({ stopped_communities: [community('a', 'Apples')] });
    await userEvent.click(radio('Never'));
    await userEvent.click(toggle('Direct messages'));
    await userEvent.click(button('Pause for 2 weeks'));
    await userEvent.click(button('Turn on again: Apples'));
    await waitFor(() => expect(screen.getAllByRole('alert')).toHaveLength(4));

    const results = await axe.run(container, {
      rules: { 'color-contrast': { enabled: false }, region: { enabled: false }, 'heading-order': { enabled: false } },
    });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});
