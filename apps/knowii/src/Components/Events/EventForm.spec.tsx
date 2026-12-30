import type { MockInstance } from 'vitest';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type {
  ApiResult,
  Author,
  Community,
  EventFormPermissions,
  EventFormRooms,
  EventRoom,
  PlanNotice,
  Space,
  SpaceEvent,
} from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { EVENT_TEST_NOW, eventFixture, eventsCommunity, eventsRoute, eventsSpace } from '@/test-utils/events';
import { EVENT_WORDS } from './event-words';
import { EventForm } from './EventForm';

// An address with a script scheme, in two parts: it must never become a link
const NOT_AN_ADDRESS = ['java', 'script:alert(1)'].join('');

type BeforeVisit = (event: { detail: { visit: object }; preventDefault: () => void }) => void;
const shared = vi.hoisted(() => ({ visit: vi.fn(), guards: new Set<unknown>(), answered: new Set<() => void>() }));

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
  router: {
    visit: shared.visit,
    on: (name: string, listener: () => void) => {
      const listeners: Set<unknown> = name === 'success' ? shared.answered : shared.guards;
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
  },
  // Nobody is signed in for the editor: it keeps no text in the browser
  usePage: () => ({ props: { auth: { user: null } } }),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: eventsRoute, writable: true });
  Element.prototype.scrollIntoView = vi.fn();
});

const ME: Author = { cuid: 'me', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const GRACE: Author = { cuid: 'u2', name: 'Grace Hopper', username: 'grace', avatar_url: null };
const ZONES = ['UTC', 'Europe/Brussels', 'Europe/Paris', 'America/New_York', 'Asia/Singapore'];
const HOST: EventFormPermissions = { canNotifyNow: false, canManageAllEvents: false, canChooseHost: false };
const MODERATOR: EventFormPermissions = { canNotifyNow: true, canManageAllEvents: false, canChooseHost: false };
const OWNER: EventFormPermissions = { canNotifyNow: true, canManageAllEvents: true, canChooseHost: true };

const ROOMS: EventFormRooms = { max_people: 12, longest_minutes: 220, own_people: null };

// The real formatter, kept before any spy replaces it
const RealDateTimeFormat = Intl.DateTimeFormat;

/**
 * The zone that the browser reports: only the formatter without a locale and without options speaks for the browser
 */
function browserIn(zone: string): void {
  // A function, not an arrow: the code calls it with and without `new`
  vi.spyOn(Intl, 'DateTimeFormat').mockImplementation(function (...args: ConstructorParameters<typeof Intl.DateTimeFormat>) {
    const format = new RealDateTimeFormat(...args);
    if (args[0] === undefined && args[1] === undefined) {
      return { resolvedOptions: () => ({ ...format.resolvedOptions(), timeZone: zone }) } as unknown as Intl.DateTimeFormat;
    }
    return format;
  } as unknown as typeof Intl.DateTimeFormat);
}

interface Options {
  event?: SpaceEvent | null;
  permissions?: EventFormPermissions;
  accountZone?: string | null;
  rooms?: EventFormRooms | null;
  noRooms?: PlanNotice | undefined;
  space?: Space;
  community?: Community;
}

const formOf = ({
  event = null,
  permissions = HOST,
  accountZone = 'Europe/Brussels',
  rooms = null,
  noRooms,
  space = eventsSpace,
  community = eventsCommunity,
}: Options = {}) => (
  <AppDataProvider>
    <AccountTimeZoneProvider value={accountZone}>
      <main>
        <h1 id="event-form-title">{event ? 'Edit the event' : 'New event'}</h1>
        <EventForm
          community={community}
          space={space}
          event={event}
          timeZones={ZONES}
          rooms={rooms}
          noRooms={noRooms}
          permissions={permissions}
          currentUser={ME}
        />
      </main>
      <Toaster />
    </AccountTimeZoneProvider>
  </AppDataProvider>
);

const renderForm = (options: Options = {}) => render(formOf(options));

/**
 * Puts a value in a field and leaves it: the two steps of a person
 */
function fill(label: string, value: string, leave = true): HTMLInputElement {
  const input = screen.getByLabelText<HTMLInputElement>(label);
  fireEvent.change(input, { target: { value } });
  if (leave) {
    fireEvent.blur(input);
  }
  return input;
}

function fillTimes(date = '2026-11-18', start = '17:00', end = '18:00') {
  fill('Title', 'Weekly review office hour');
  fill('Start date', date);
  fill('Start time', start);
  fill('End time', end);
}

const zoneField = () => screen.getByRole<HTMLInputElement>('combobox', { name: 'Time zone' });

async function chooseZone(user: ReturnType<typeof userEvent.setup>, search: string, option: RegExp) {
  await user.click(zoneField());
  await user.clear(zoneField());
  await user.paste(search);
  await user.click(await screen.findByRole('option', { name: option }));
}

/**
 * The browser is about to load the page again: true when it asks first
 */
function asksBeforeReload(): boolean {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
}

/**
 * The router is about to follow a link of the page: true when the page stops it
 */
function stopsLink(): boolean {
  let isStopped = false;
  const visit = { url: new URL('http://localhost/community/tests'), method: 'get', only: [], except: [] };
  act(() => {
    for (const guard of [...shared.guards]) {
      (guard as BeforeVisit)({ detail: { visit }, preventDefault: () => (isStopped = true) });
    }
  });
  return isStopped;
}

const summary = () => document.querySelector('[data-slot="event-when-summary"]')?.textContent ?? '';
const formError = () => document.querySelector('[data-slot="event-form-error"]');
const saved = (changes: Record<string, unknown> = {}) => ({
  ok: true as const,
  message: '',
  data: eventFixture('e1', 'Weekly review office hour', changes),
});

/**
 * What the list of the answers gives the form: the number of Yes answers, in `counts`
 */
const yesAnswers = (yes: number) => ({
  ok: true as const,
  message: '',
  data: {
    items: [],
    pagination: { limit: 1, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: yes },
    counts: { yes, replay: 0, no: 0 },
  },
});
const capacityStatus = () => document.querySelector('[data-slot="event-capacity-status"]') as HTMLElement;

// Each key in the list of the zones renders up to 50 entries: seconds on a busy machine
describe('the form of the host of an event (#1514, design 4.2, 6.3 and 11.1)', { timeout: 30_000 }, () => {
  let create: MockInstance<typeof knowiiApiClient.communities.events.create>;
  let update: MockInstance<typeof knowiiApiClient.communities.events.update>;
  let setState: MockInstance<typeof knowiiApiClient.communities.events.setState>;
  let upload: MockInstance<typeof knowiiApiClient.communities.uploads.image>;
  let answersList: MockInstance<typeof knowiiApiClient.communities.events.answers.list>;

  beforeEach(() => {
    // Only the clock of `new Date()`: the current year decides whether a date names its year
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(EVENT_TEST_NOW);
    shared.visit.mockClear();
    browserIn('Europe/Brussels');
    create = vi.spyOn(knowiiApiClient.communities.events, 'create').mockResolvedValue(saved({ state: 'draft' }));
    update = vi.spyOn(knowiiApiClient.communities.events, 'update').mockResolvedValue(saved());
    setState = vi.spyOn(knowiiApiClient.communities.events, 'setState').mockResolvedValue(saved());
    upload = vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        cuid: 'up1',
        url: '/uploads/cover.webp',
        mime_type: 'image/webp',
        width: 1600,
        height: 900,
        size_bytes: 1000,
        alt: 'x',
        created_at: new Date(),
      },
    });
    // The number of Yes answers of a published or cancelled event (#1515): none, unless a test says so
    answersList = vi.spyOn(knowiiApiClient.communities.events.answers, 'list').mockResolvedValue(yesAnswers(0));
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, message: '', data: [GRACE] });
    vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('<p>Preview</p>');
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  describe('the fields (rule 24)', () => {
    it('has the fields of the design, in their order, each with a label that is not a placeholder', () => {
      // "Host" is for the owner and the admins (ADR 0053 point 5)
      renderForm({ permissions: OWNER });

      const labels = [
        'Title',
        'Description',
        'Cover description',
        'Start date',
        'Start time',
        'End time',
        'Time zone',
        'At another address',
        'In a place',
        'Meeting address',
        'Also in a place (optional)',
        // The three fields of the answers (#1515), after "Place" and before "Host"
        'Every member',
        'Members who answer Yes',
        'Limit of places',
        'A replay will exist',
        'Host',
      ];
      // The label of the zone names its field and the button of its list
      const fields = labels.map((label) => (label === 'Time zone' ? zoneField() : screen.getByLabelText(label)));
      for (let index = 1; index < fields.length; index++) {
        const before = fields[index - 1] as HTMLElement;
        const after = fields[index] as HTMLElement;
        expect(before.compareDocumentPosition(after) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      }
      // The cover is a group with a button, between the description and its own description
      const cover = screen.getByRole('group', { name: 'Cover' });
      expect(within(cover).getByRole('button', { name: 'Choose an image' })).toBeInTheDocument();
      expect((fields[1] as HTMLElement).compareDocumentPosition(cover) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(cover.compareDocumentPosition(fields[2] as HTMLElement) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      // The names come from labels: a field with a placeholder keeps its label
      expect(screen.getByLabelText('Title')).not.toHaveAttribute('placeholder');
      expect(screen.getByText('Leave empty when the image is decoration')).toBeInTheDocument();
    });

    it('puts the four fields of the time in one group "When", with native date and time fields', () => {
      renderForm();

      const group = screen.getByRole('group', { name: 'When' });
      expect(group.tagName).toBe('FIELDSET');
      expect(within(group).getByLabelText('Start date')).toHaveAttribute('type', 'date');
      expect(within(group).getByLabelText('Start time')).toHaveAttribute('type', 'time');
      expect(within(group).getByLabelText('End time')).toHaveAttribute('type', 'time');
      expect(within(group).getByRole('combobox', { name: 'Time zone' })).toBeInTheDocument();
    });

    it('names the reader as the host of a new event for the owner and the admins, who may choose another member', () => {
      renderForm({ permissions: OWNER });

      expect(screen.getByRole('button', { name: 'Remove Ada Lovelace' })).toBeInTheDocument();
      expect(screen.getByText('One member. Type a name, then choose with the arrows and Enter.')).toBeInTheDocument();
    });

    it.each([
      ['a member', HOST],
      ['a moderator', MODERATOR],
    ])('has no field "Host" for %s: they host the event that they create (ADR 0053 point 5)', (_who, permissions) => {
      renderForm({ permissions });

      expect(screen.queryByRole('combobox', { name: 'Host' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Remove Ada Lovelace' })).toBeNull();
    });
  });

  describe('"When" (rule 25)', () => {
    it('starts in the zone of the account, with the place and the offset in the field', () => {
      renderForm({ accountZone: 'America/New_York' });

      expect(zoneField().value).toMatch(/^New York, America \(UTC-[45]\)$/);
    });

    it('starts in the zone of the browser without a zone of the account', () => {
      browserIn('Asia/Singapore');
      renderForm({ accountZone: null });

      expect(zoneField().value).toBe('Singapore, Asia (UTC+8)');
    });

    it('starts an edit in the zone of the event, with its local date and times', () => {
      renderForm({ event: eventFixture('e1', 'Weekly review', { time_zone: 'Asia/Singapore' }), accountZone: 'America/New_York' });

      expect(zoneField().value).toBe('Singapore, Asia (UTC+8)');
      // 18 November 2026, 16:00 UTC is Thursday 19 November, 00:00 in Singapore
      expect(screen.getByLabelText('Start date')).toHaveValue('2026-11-19');
      expect(screen.getByLabelText('Start time')).toHaveValue('00:00');
      expect(screen.getByLabelText('End time')).toHaveValue('01:00');
    });

    it('keeps the zone of the account and the zone of the browser at the top of the list, and offers only the zones of the server', async () => {
      browserIn('Asia/Singapore');
      renderForm({ accountZone: 'America/New_York' });
      const user = userEvent.setup();

      await user.click(zoneField());
      const options = within(await screen.findByRole('listbox', { name: 'Time zone' }))
        .getAllByRole('option')
        .map((option) => option.textContent ?? '');

      expect(options).toHaveLength(ZONES.length);
      expect(options[0]).toMatch(/^New York, America/);
      expect(options[1]).toMatch(/^Singapore, Asia/);
    });

    it('shows "End date" only when the end time is not after the start time, set to the next day', () => {
      renderForm();
      fillTimes('2026-11-18', '17:00', '18:00');
      expect(screen.queryByLabelText('End date')).toBeNull();

      fill('End time', '01:00');
      expect(screen.getByLabelText('End date')).toHaveValue('2026-11-19');
      expect(screen.getByLabelText('End date')).toHaveAttribute('type', 'date');

      // The same time is not after the start either: 24 hours
      fill('End time', '17:00');
      expect(screen.getByLabelText('End date')).toHaveValue('2026-11-19');

      // The next day follows the start date
      fill('Start date', '2026-12-31');
      expect(screen.getByLabelText('End date')).toHaveValue('2027-01-01');

      fill('End time', '19:00');
      expect(screen.queryByLabelText('End date')).toBeNull();
    });

    it('shows the end date of an event that ends on the next day', () => {
      renderForm({
        event: eventFixture('e1', 'Late', { starts_at: '2026-11-18T22:00:00.000000Z', ends_at: '2026-11-19T00:00:00.000000Z' }),
      });

      expect(screen.getByLabelText('Start time')).toHaveValue('23:00');
      expect(screen.getByLabelText('End time')).toHaveValue('01:00');
      expect(screen.getByLabelText('End date')).toHaveValue('2026-11-19');
    });

    describe('an event of 24 hours over a change of the clocks: it ends on the next day, with an end time after its start time', () => {
      // Brussels, 27 March 2027, 12:00 (UTC+1) to 28 March, 13:00 (UTC+2): the clocks go forward in the night
      const overTheChange = () =>
        eventFixture('e1', 'A full day', { starts_at: '2027-03-27T11:00:00.000000Z', ends_at: '2027-03-28T11:00:00.000000Z', host: ME });

      it('shows "End date" with the stored day, without the sentence about the end time', () => {
        renderForm({ event: overTheChange() });

        expect(screen.getByLabelText('Start date')).toHaveValue('2027-03-27');
        expect(screen.getByLabelText('Start time')).toHaveValue('12:00');
        expect(screen.getByLabelText('End time')).toHaveValue('13:00');
        expect(screen.getByLabelText('End date')).toHaveValue('2027-03-28');
        // "The end time is not after the start time" is not true here
        expect(screen.queryByText(EVENT_WORDS.endDateHint)).toBeNull();
        expect(screen.getByLabelText('End date')).not.toHaveAttribute('aria-describedby');
        expect(summary()).toBe(
          'Saturday 27 March 2027, 12:00, Central European Standard Time (UTC+1) to Sunday 28 March 2027, 13:00, Central European Summer Time (UTC+2). In your zone: the same.',
        );
      });

      it('keeps the end date when a time changes, and sends the end on that day', async () => {
        renderForm({ event: overTheChange() });

        fill('End time', '12:30');
        expect(screen.getByLabelText('End date')).toHaveValue('2027-03-28');
        fill('Start time', '11:30');
        expect(screen.getByLabelText('End date')).toHaveValue('2027-03-28');
        fill('Start time', '12:00');

        await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

        await waitFor(() =>
          expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {
            starts_at: '2027-03-27T12:00:00+01:00',
            ends_at: '2027-03-28T12:30:00+02:00',
            time_zone: 'Europe/Brussels',
          }),
        );
      });

      it('changes the end date only when the person changes it', async () => {
        renderForm({ event: overTheChange() });

        fill('End date', '2027-03-27');
        // The field stays for the rest of the edit: the person can change it again
        expect(screen.getByLabelText('End date')).toHaveValue('2027-03-27');
        await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

        await waitFor(() =>
          expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {
            starts_at: '2027-03-27T12:00:00+01:00',
            ends_at: '2027-03-27T13:00:00+01:00',
            time_zone: 'Europe/Brussels',
          }),
        );
      });

      it('sends no time when nothing changed', async () => {
        renderForm({ event: overTheChange() });

        await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

        await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {}));
      });
    });
  });

  describe('the status of "When" (rule 26)', () => {
    it('repeats the time in words with the zone and its offset, and says "the same" for a reader in that zone', () => {
      renderForm();
      fillTimes();

      expect(summary()).toBe('Wednesday 18 November 2026, 17:00 to 18:00, Central European Standard Time (UTC+1). In your zone: the same.');
      const status = document.querySelector('[data-slot="event-when-summary"]');
      expect(status).toHaveAttribute('role', 'status');
      expect(status).toHaveAttribute('aria-live', 'polite');
    });

    it('gives the time of the reader when the event is entered in another zone', async () => {
      renderForm({ accountZone: 'Europe/Brussels' });
      const user = userEvent.setup();
      fillTimes('2026-11-18', '11:00', '12:00');

      await chooseZone(user, 'new york', /^New York, America/);

      await waitFor(() =>
        expect(summary()).toBe(
          'Wednesday 18 November 2026, 11:00 to 12:00, Eastern Standard Time (UTC-5). In your zone: Wednesday 18 November, 17:00 to 18:00 Central European Standard Time.',
        ),
      );
    });

    it('names the other day of the reader: midnight in Singapore is the evening before in Brussels', async () => {
      renderForm({ accountZone: 'Europe/Brussels' });
      const user = userEvent.setup();
      fillTimes('2026-11-19', '00:00', '01:00');

      await chooseZone(user, 'singapore', /^Singapore, Asia/);

      await waitFor(() =>
        expect(summary()).toBe(
          'Thursday 19 November 2026, 00:00 to 01:00, Singapore Standard Time (UTC+8). In your zone: Wednesday 18 November, 17:00 to 18:00 Central European Standard Time.',
        ),
      );
    });

    it('changes when the person leaves a field, never at each key', () => {
      renderForm();
      fillTimes();
      const before = summary();

      const field = fill('Start time', '16:00', false);
      expect(summary()).toBe(before);

      fireEvent.blur(field);
      expect(summary()).toBe('Wednesday 18 November 2026, 16:00 to 18:00, Central European Standard Time (UTC+1). In your zone: the same.');
    });

    it('waits for the end of a press on a button: the sentence would move the button away from under the pointer', async () => {
      renderForm();
      fillTimes();
      const before = summary();
      const field = fill('Start time', '16:00', false);
      const button = screen.getByRole('button', { name: 'Save as draft' });

      // A press on the button takes the focus away from the field before the click
      fireEvent.pointerDown(button);
      fireEvent.blur(field);
      expect(summary()).toBe(before);

      fireEvent.pointerUp(button);
      await waitFor(() =>
        expect(summary()).toBe(
          'Wednesday 18 November 2026, 16:00 to 18:00, Central European Standard Time (UTC+1). In your zone: the same.',
        ),
      );
    });

    it('saves with one click on the button right after a time is typed', async () => {
      renderForm();
      fill('Title', 'Weekly review office hour');
      fill('Start date', '2026-11-18');
      fill('Start time', '17:00');
      // The person types the end time and clicks "Save as draft" at once, without leaving the field first
      const user = userEvent.setup();
      await user.click(screen.getByLabelText('End time'));
      fireEvent.change(screen.getByLabelText('End time'), { target: { value: '18:00' } });

      await user.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).toMatchObject({ starts_at: '2026-11-18T17:00:00+01:00', ends_at: '2026-11-18T18:00:00+01:00' });
    });

    it('is empty until the date and the two times are there', () => {
      renderForm();
      fill('Start date', '2026-11-18');
      fill('Start time', '17:00');

      expect(summary()).toBe('');
    });

    it('names the day of an end on the next day', () => {
      renderForm();
      fillTimes('2026-11-18', '23:00', '01:00');
      fireEvent.blur(screen.getByLabelText('End date'));

      expect(summary()).toBe(
        'Wednesday 18 November 2026, 23:00 to Thursday 19 November 2026, 01:00, Central European Standard Time (UTC+1). In your zone: the same.',
      );
    });

    it('refuses a time that the zone skips, with the two times around the gap, and sends nothing', async () => {
      renderForm();
      fillTimes('2027-03-28', '02:30', '04:00');

      const alert = screen.getByText('This time does not exist in this zone. Choose 01:59 or earlier, or 03:00 or later.');
      expect(alert).toHaveAttribute('role', 'alert');
      expect(alert).toHaveAttribute('id', 'event-start-time-error');
      expect(screen.getByLabelText('Start time')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Start time')).toHaveAttribute('aria-describedby', 'event-start-time-error');
      expect(summary()).toBe('');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(formError()).toHaveTextContent(EVENT_WORDS.fixTheFields));
      expect(create).not.toHaveBeenCalled();
    });

    it('names the day before when the clocks go forward at midnight (28 March 2027, 00:30 in the Azores)', () => {
      renderForm({ accountZone: 'Atlantic/Azores' });
      fillTimes('2027-03-28', '00:30', '02:00');

      // 23:59 is a time of 27 March: "Choose 23:59 or earlier" would name a time after the one that was typed
      const alert = screen.getByText('This time does not exist in this zone. Choose 23:59 the day before or earlier, or 01:00 or later.');
      expect(alert).toHaveAttribute('role', 'alert');
      expect(alert).toHaveAttribute('id', 'event-start-time-error');
      expect(screen.queryByText(EVENT_WORDS.skippedTime('23:59', '01:00'))).toBeNull();
    });

    it('asks "summer time or winter time?" for a time that exists twice, and sends the offset of the answer', async () => {
      renderForm();
      fillTimes('2027-10-31', '02:30', '04:00');

      const group = screen.getByRole('group', { name: 'The start: 02:30 in summer time (UTC+2) or in winter time (UTC+1)?' });
      const summer = within(group).getByRole('radio', { name: 'Summer time (UTC+2)' });
      const winter = within(group).getByRole('radio', { name: 'Winter time (UTC+1)' });
      expect(summer).not.toBeChecked();
      expect(winter).not.toBeChecked();
      // The question appears before the field that has the focus: the status of "When" says it, for a screen reader
      expect(summary()).toBe('This time exists twice on this day. Choose summer time or winter time below.');
      expect(document.querySelector('[data-slot="event-when-summary"]')).toHaveAttribute('aria-live', 'polite');

      // Without an answer nothing is sent
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      expect(await within(group).findByText('Choose summer time or winter time')).toHaveAttribute('role', 'alert');
      await waitFor(() => expect(summer).toHaveFocus());
      expect(create).not.toHaveBeenCalled();

      await userEvent.click(winter);
      expect(summary()).toBe('Sunday 31 October 2027, 02:30 to 04:00, Central European Standard Time (UTC+1). In your zone: the same.');
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({
        starts_at: '2027-10-31T02:30:00+01:00',
        ends_at: '2027-10-31T04:00:00+01:00',
        time_zone: 'Europe/Brussels',
      });
    });

    it('sends the summer offset when the person chooses the summer time', async () => {
      renderForm();
      fillTimes('2027-10-31', '02:30', '04:00');

      await userEvent.click(screen.getByRole('radio', { name: 'Summer time (UTC+2)' }));
      expect(summary()).toBe(
        'Sunday 31 October 2027, 02:30, Central European Summer Time (UTC+2) to 04:00, Central European Standard Time (UTC+1). In your zone: the same.',
      );
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({ starts_at: '2027-10-31T02:30:00+02:00', ends_at: '2027-10-31T04:00:00+01:00' });
    });

    it('says when the end is not after the start, and when the event is too long', () => {
      renderForm();
      fillTimes('2026-11-18', '17:00', '16:00');
      // The person puts the end on the day of the start
      fill('End date', '2026-11-18');
      expect(screen.getByText('The end must be after the start')).toHaveAttribute('role', 'alert');
      expect(screen.getByText('The end must be after the start')).toHaveAttribute('id', 'event-end-time-error');

      fill('End date', '2026-11-20');
      expect(screen.getByText('An event lasts 24 hours at most')).toHaveAttribute('role', 'alert');
      expect(summary()).toBe('');
    });
  });

  describe('the buttons (rule 27)', () => {
    it('offers "Save as draft" and "Publish" for a new event and for a draft', () => {
      const { unmount } = renderForm();
      expect(screen.getByRole('button', { name: 'Save as draft' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Publish' })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Save changes' })).toBeNull();
      expect(screen.getByRole('link', { name: 'Cancel' })).toHaveAttribute('href', '/community/tests/space/office-hours');
      unmount();

      renderForm({ event: eventFixture('e1', 'Weekly review', { state: 'draft' }) });
      expect(screen.getByRole('button', { name: 'Save as draft' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Publish' })).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'Cancel' })).toHaveAttribute(
        'href',
        '/community/tests/space/office-hours/event/weekly-review',
      );
    });

    it.each(['published', 'cancelled'])('offers only "Save changes" for a %s event', (state) => {
      renderForm({ event: eventFixture('e1', 'Weekly review', { state }), permissions: OWNER });

      expect(screen.getByRole('button', { name: 'Save changes' })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Save as draft' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
      expect(screen.queryByRole('checkbox', { name: 'Publish now' })).toBeNull();
    });

    it('shows "Publish now" with its hint only to a reader who may tell the members now', () => {
      const { unmount } = renderForm({ permissions: HOST });
      expect(screen.queryByRole('checkbox', { name: 'Publish now' })).toBeNull();
      unmount();

      renderForm({ permissions: MODERATOR });
      const checkbox = screen.getByRole('checkbox', { name: 'Publish now' });
      expect(checkbox).not.toBeChecked();
      expect(checkbox).toHaveAccessibleDescription('Without it, members are told after 5 minutes.');
    });

    it('sends notify_now with a publication when "Publish now" is ticked, and never with a draft', async () => {
      const { unmount } = renderForm({ permissions: MODERATOR });
      fillTimes();
      await userEvent.click(screen.getByRole('checkbox', { name: 'Publish now' }));

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('notify_now');
      unmount();

      renderForm({ permissions: MODERATOR });
      fillTimes();
      await userEvent.click(screen.getByRole('checkbox', { name: 'Publish now' }));
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(create.mock.calls[1]?.[2]).toMatchObject({ state: 'published', notify_now: true });
    });
  });

  describe('a new event (rules 26 and 29)', () => {
    it('saves a draft with the instants and their offset, the zone, and no field that the form does not have', async () => {
      renderForm();
      fillTimes();
      fill('Meeting address', 'https://meet.example.com/abc');
      fill('Also in a place (optional)', 'Room 2');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]).toEqual([
        'c1',
        's1',
        {
          title: 'Weekly review office hour',
          body: '',
          starts_at: '2026-11-18T17:00:00+01:00',
          ends_at: '2026-11-18T18:00:00+01:00',
          time_zone: 'Europe/Brussels',
          meeting_url: 'https://meet.example.com/abc',
          place: 'Room 2',
          cover_upload_cuid: null,
          cover_alt: null,
          // The three fields of the answers, as a new form starts (#1515)
          location_visibility: 'members',
          capacity: null,
          replay_expected: false,
          state: 'draft',
        },
      ]);
      expect(await screen.findByText('Draft saved')).toBeInTheDocument();
      expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour');
    });

    it('publishes, says so and opens the page of the event', async () => {
      create.mockResolvedValue(saved({ slug: 'the-slug-of-the-server' }));
      renderForm();
      fillTimes();

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).toMatchObject({ state: 'published' });
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('notify_now');
      // A new form sends the three fields of the answers as they start (#1515)
      expect(create.mock.calls[0]?.[2]).toMatchObject({ location_visibility: 'members', capacity: null, replay_expected: false });
      expect(await screen.findByText('Event published')).toBeInTheDocument();
      expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/the-slug-of-the-server');
    });

    it('sends an end on the next day with its date', async () => {
      renderForm();
      fillTimes('2026-11-18', '23:00', '01:00');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({ starts_at: '2026-11-18T23:00:00+01:00', ends_at: '2026-11-19T01:00:00+01:00' });
    });

    it('sends the times in the zone that the host chose', async () => {
      renderForm();
      const user = userEvent.setup();
      fillTimes('2026-11-18', '11:00', '12:00');
      await chooseZone(user, 'new york', /^New York, America/);

      await user.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({
        starts_at: '2026-11-18T11:00:00-05:00',
        ends_at: '2026-11-18T12:00:00-05:00',
        time_zone: 'America/New_York',
      });
    });
  });

  describe('the cover (rule 28)', () => {
    const file = new File(['x'], 'cover.png', { type: 'image/png' });
    const fileInput = () => document.querySelector<HTMLInputElement>('#event-cover-file') as HTMLInputElement;

    it('uploads the image when it is chosen, with the description that the host typed, and shows a preview', async () => {
      renderForm();
      fill('Cover description', 'The team at a table');

      await userEvent.upload(fileInput(), file);

      await waitFor(() => expect(upload).toHaveBeenCalledWith('c1', file, 'The team at a table'));
      expect(await screen.findByRole('img', { name: 'The team at a table' })).toHaveAttribute('src', '/uploads/cover.webp');
      expect(screen.getByRole('button', { name: 'Change the image' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Remove the cover' })).toBeInTheDocument();
      expect(screen.getByText('Cover added')).toHaveAttribute('role', 'status');
    });

    it('sends "Cover of an event" to the upload without a description, and never stores it as the description', async () => {
      renderForm();
      fillTimes();

      await userEvent.upload(fileInput(), file);
      await waitFor(() => expect(upload).toHaveBeenCalledWith('c1', file, 'Cover of an event'));
      // A decoration: the preview has an empty description
      await waitFor(() => expect(document.querySelector('img[src="/uploads/cover.webp"]')).toHaveAttribute('alt', ''));

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({ cover_upload_cuid: 'up1', cover_alt: null });
    });

    it('removes the cover and gives the focus to the button that chooses an image', async () => {
      const cover = {
        cuid: 'up0',
        url: '/uploads/old.webp',
        mime_type: 'image/webp',
        width: 1600,
        height: 900,
        size_bytes: 1000,
        alt: 'x',
      };
      renderForm({ event: eventFixture('e1', 'Weekly review', { cover, cover_alt: 'An old picture', state: 'draft' }) });
      expect(screen.getByRole('img', { name: 'An old picture' })).toBeInTheDocument();

      await userEvent.click(screen.getByRole('button', { name: 'Remove the cover' }));

      expect(screen.queryByRole('img')).toBeNull();
      await waitFor(() => expect(screen.getByRole('button', { name: 'Choose an image' })).toHaveFocus());
      expect(screen.getByText('Cover removed')).toHaveAttribute('role', 'status');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { cover_upload_cuid: null }));
    });

    it('shows the refusal of the server next to the cover, and keeps the form', async () => {
      upload.mockResolvedValue({ ok: false, status: 400, message: 'The image is not valid.', errors: {} });
      renderForm();

      await userEvent.upload(fileInput(), file);

      const alert = await screen.findByText('The image is not valid.');
      expect(alert).toHaveAttribute('role', 'alert');
      expect(screen.queryByRole('button', { name: 'Remove the cover' })).toBeNull();
    });

    it('refuses a file that is no image, without a request', async () => {
      renderForm();

      fireEvent.change(fileInput(), { target: { files: [new File(['x'], 'notes.pdf', { type: 'application/pdf' })] } });

      expect(await screen.findByText('Choose a JPEG, PNG, WebP or GIF image.')).toHaveAttribute('role', 'alert');
      expect(upload).not.toHaveBeenCalled();
    });
  });

  describe('the host (rules 24 and 29, ADR 0053 point 5)', () => {
    async function nameGraceAsHost(user: ReturnType<typeof userEvent.setup>) {
      await user.click(screen.getByRole('button', { name: 'Remove Ada Lovelace' }));
      await user.type(screen.getByRole('combobox', { name: 'Host' }), 'gra');
      await user.click(await screen.findByRole('option', { name: /Grace Hopper/ }));
    }

    it('sends no host when the owner stays the host, and the other member when they name one', async () => {
      const { unmount } = renderForm({ permissions: OWNER });
      const user = userEvent.setup();
      fillTimes();

      await user.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('host_cuid');
      unmount();

      renderForm({ permissions: OWNER });
      fillTimes();
      await nameGraceAsHost(user);
      await user.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(create.mock.calls[1]?.[2]).toMatchObject({ host_cuid: 'u2', state: 'published' });
      expect(shared.visit).toHaveBeenLastCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour');
    });

    it('has no field "Host" for a person who may not give the event to another host, and sends no host', async () => {
      const update = vi
        .spyOn(knowiiApiClient.communities.events, 'update')
        .mockResolvedValue({ ok: true, message: '', data: eventFixture('e1', 'Weekly review') });
      renderForm({ event: eventFixture('e1', 'Weekly review'), permissions: { ...OWNER, canChooseHost: false } });
      const user = userEvent.setup();
      expect(screen.queryByRole('combobox', { name: 'Host' })).toBeNull();

      await user.type(screen.getByRole('textbox', { name: /Title/ }), ' again');
      await user.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalled());
      expect(update.mock.calls[0]?.[3]).not.toHaveProperty('host_cuid');
    });

    it('sends no host for a member: the server names them', async () => {
      renderForm({ permissions: HOST });
      const user = userEvent.setup();
      fillTimes();

      await user.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('host_cuid');
      expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour');
    });

    it('goes to the page of a draft that the owner gives to another host: the owner sees every draft', async () => {
      renderForm({ permissions: OWNER });
      const user = userEvent.setup();
      fillTimes();

      await nameGraceAsHost(user);
      await user.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour'));
      expect(create.mock.calls[0]?.[2]).toMatchObject({ host_cuid: 'u2', state: 'draft' });
    });

    it('gives the focus to the field "Host" when the keyboard removes the host: the field was disabled until then', async () => {
      renderForm({ permissions: OWNER });
      const user = userEvent.setup();
      const field = screen.getByRole('combobox', { name: 'Host' });
      expect(field).toBeDisabled();
      const remove = screen.getByRole('button', { name: 'Remove Ada Lovelace' });

      remove.focus();
      await user.keyboard('{Enter}');

      expect(screen.queryByRole('button', { name: 'Remove Ada Lovelace' })).toBeNull();
      await waitFor(() => expect(field).toHaveFocus());
      expect(field).toBeEnabled();
    });

    it('asks for a host when there is none, and sends nothing', async () => {
      renderForm({ permissions: OWNER });
      const user = userEvent.setup();
      fillTimes();
      await user.click(screen.getByRole('button', { name: 'Remove Ada Lovelace' }));

      await user.click(screen.getByRole('button', { name: 'Save as draft' }));

      expect(await screen.findByText('Choose a host')).toHaveAttribute('role', 'alert');
      await waitFor(() => expect(screen.getByRole('combobox', { name: 'Host' })).toHaveFocus());
      expect(create).not.toHaveBeenCalled();
    });
  });

  describe('a change of an event (rules 24, 27 and 29)', () => {
    const draft = () => eventFixture('e1', 'Weekly review', { state: 'draft', body: 'Bring questions', place: 'Room 2', host: ME });
    const published = () => eventFixture('e1', 'Weekly review', { body: 'Bring questions', host: ME });
    const nameGrace = async (user: ReturnType<typeof userEvent.setup>) => {
      await user.click(screen.getByRole('button', { name: 'Remove Ada Lovelace' }));
      await user.type(screen.getByRole('combobox', { name: 'Host' }), 'gra');
      await user.click(await screen.findByRole('option', { name: /Grace Hopper/ }));
    };

    it('sends only what changed, and none of the three fields of the answers when they did not change', async () => {
      renderForm({ event: published() });
      fill('Title', 'A better title');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { title: 'A better title' }));
      expect(setState).not.toHaveBeenCalled();
      expect(await screen.findByText('Changes saved')).toBeInTheDocument();
      expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour');
    });

    it('sends the three values of the time together when one of them changes', async () => {
      renderForm({ event: published() });
      fill('End time', '19:00');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() =>
        expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {
          starts_at: '2026-11-18T17:00:00+01:00',
          ends_at: '2026-11-18T19:00:00+01:00',
          time_zone: 'Europe/Brussels',
        }),
      );
    });

    it('removes an address and a place with null', async () => {
      renderForm({ event: eventFixture('e1', 'Weekly review', { place: 'Room 2', host: ME }) });
      fill('Meeting address', '');
      fill('Also in a place (optional)', '');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { meeting_url: null, place: null }));
    });

    it('saves a draft with one call, and says "Draft saved"', async () => {
      renderForm({ event: draft() });
      fill('Also in a place (optional)', 'Room 3');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { place: 'Room 3' }));
      expect(setState).not.toHaveBeenCalled();
      expect(await screen.findByText('Draft saved')).toBeInTheDocument();
    });

    it('publishes a draft: the changes first, then the state, with "Publish now" when it is ticked', async () => {
      const order: string[] = [];
      update.mockImplementation(() => {
        order.push('update');
        return Promise.resolve(saved({ state: 'draft' }));
      });
      setState.mockImplementation(() => {
        order.push('state');
        return Promise.resolve(saved({ slug: 'weekly-review' }));
      });
      renderForm({ event: draft(), permissions: MODERATOR });
      fill('Title', 'A better title');
      await userEvent.click(screen.getByRole('checkbox', { name: 'Publish now' }));

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(setState).toHaveBeenCalledWith('c1', 's1', 'e1', 'published', true));
      expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { title: 'A better title' });
      expect(order).toEqual(['update', 'state']);
      expect(await screen.findByText('Event published')).toBeInTheDocument();
      expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review');
    });

    it('sends the new host with the other changes when the owner or an admin publishes a draft: two requests', async () => {
      const order: string[] = [];
      update.mockImplementation((_community, _space, _event, input) => {
        order.push(`update ${Object.keys(input).join(',')}`);
        return Promise.resolve(saved({ state: 'draft' }));
      });
      setState.mockImplementation(() => {
        order.push('state');
        return Promise.resolve(saved());
      });
      renderForm({ event: draft(), permissions: OWNER });
      const user = userEvent.setup();
      fill('Title', 'A better title');
      await nameGrace(user);

      await user.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(shared.visit).toHaveBeenCalled());
      expect(order).toEqual(['update title,host_cuid', 'state']);
      expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { title: 'A better title', host_cuid: 'u2' });
    });

    it('shows a field error of the new host next to "Host", and publishes nothing', async () => {
      update.mockResolvedValueOnce({
        ok: false,
        status: 400,
        message: 'The given data was invalid.',
        errors: { host_cuid: ['Choose a member of the community who can read this space'] },
      });
      renderForm({ event: draft(), permissions: OWNER });
      const user = userEvent.setup();
      await nameGrace(user);

      await user.click(screen.getByRole('button', { name: 'Publish' }));

      expect(await screen.findByText('Choose a member of the community who can read this space')).toHaveAttribute('id', 'event-host-error');
      expect(setState).not.toHaveBeenCalled();
      expect(formError()).toBeEmptyDOMElement();
    });

    describe('a publication whose requests do not all work', () => {
      // What the server answers after the first request: the draft with the new title
      const draftAnswer = () => saved({ state: 'draft', title: 'A better title', body: 'Bring questions', place: 'Room 2', host: ME });
      const publishedAnswer = () => saved({ title: 'A better title', body: 'Bring questions', place: 'Room 2', host: ME });
      const refused = (status: number, message: string) => ({ ok: false as const, status, message, errors: {} });

      it('saves nothing when the first request fails: the message of the server, and the form of a draft', async () => {
        update.mockResolvedValue(refused(403, 'This action is unauthorized.'));
        renderForm({ event: draft() });
        fill('Title', 'A better title');

        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

        await waitFor(() => expect(formError()?.textContent).toBe('This action is unauthorized.'));
        expect(setState).not.toHaveBeenCalled();
        expect(screen.getByRole('button', { name: 'Save as draft' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Publish' })).toBeInTheDocument();
        expect(shared.visit).not.toHaveBeenCalled();
        expect(screen.queryByText('Event published')).toBeNull();
      });

      it('says that the changes are saved when the publication fails, and the next publication sends them no more', async () => {
        update.mockResolvedValue(draftAnswer());
        setState.mockResolvedValueOnce(refused(422, 'An event that started cannot be published.'));
        setState.mockResolvedValueOnce(publishedAnswer());
        renderForm({ event: draft() });
        fill('Title', 'A better title');

        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

        await waitFor(() =>
          expect(formError()?.textContent).toBe(
            'An event that started cannot be published. Your changes are saved. The event is not published.',
          ),
        );
        expect(update).toHaveBeenLastCalledWith('c1', 's1', 'e1', { title: 'A better title' });
        // The event is still a draft: the form too
        expect(screen.getByRole('button', { name: 'Save as draft' })).toBeInTheDocument();
        expect(shared.visit).not.toHaveBeenCalled();
        expect(screen.queryByText('Event published')).toBeNull();

        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

        await waitFor(() =>
          expect(shared.visit).toHaveBeenCalledWith('/community/tests/space/office-hours/event/weekly-review-office-hour'),
        );
        // The title is on the server: the form compares with the event that the server answered
        expect(update).toHaveBeenLastCalledWith('c1', 's1', 'e1', {});
        expect(await screen.findByText('Event published')).toBeInTheDocument();
        expect(formError()).toBeEmptyDOMElement();
      });
    });

    it('keeps the answer to "summer time or winter time?" of the event', () => {
      // 31 October 2027, 02:30 in winter time (UTC+1) is 01:30 UTC
      renderForm({
        event: eventFixture('e1', 'Night', { starts_at: '2027-10-31T01:30:00.000000Z', ends_at: '2027-10-31T03:00:00.000000Z', host: ME }),
      });

      expect(screen.getByRole('radio', { name: 'Winter time (UTC+1)' })).toBeChecked();
      expect(screen.getByRole('radio', { name: 'Summer time (UTC+2)' })).not.toBeChecked();
      expect(summary()).toBe('Sunday 31 October 2027, 02:30 to 04:00, Central European Standard Time (UTC+1). In your zone: the same.');
    });
  });

  describe('changes that are not saved (#1589)', () => {
    it('asks nothing for a form that nobody touched, new or not', () => {
      const { unmount } = renderForm({ rooms: ROOMS, permissions: OWNER });
      expect(asksBeforeReload()).toBe(false);
      expect(stopsLink()).toBe(false);
      unmount();
      renderForm({ rooms: ROOMS, permissions: OWNER, event: eventFixture('e1', 'Office hour', { has_room: true, host: GRACE }) });
      expect(asksBeforeReload()).toBe(false);
      expect(stopsLink()).toBe(false);
    });

    it('asks before a reload and before a link of the page, and "Keep editing" keeps the words', async () => {
      renderForm();
      fill('Title', 'Weekly review');
      expect(asksBeforeReload()).toBe(true);
      expect(stopsLink()).toBe(true);

      await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Keep editing' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(screen.getByLabelText('Title')).toHaveValue('Weekly review');
      expect(shared.visit).not.toHaveBeenCalled();
    });

    it.each<[string, () => Promise<void>]>([
      ['a cover', async () => userEvent.click(screen.getByRole('button', { name: 'Remove the cover' }))],
      ['a place in "Where"', async () => userEvent.click(screen.getByRole('radio', { name: EVENT_WORDS.whereAddress }))],
      ['the host', async () => userEvent.click(screen.getByRole('button', { name: /^Remove Grace Hopper/ }))],
    ])('asks after another change: %s', async (_what, change) => {
      renderForm({
        rooms: ROOMS,
        permissions: OWNER,
        event: eventFixture('e1', 'Office hour', {
          has_room: true,
          host: GRACE,
          cover: { cuid: 'up1', url: '/uploads/cover.webp', width: 1200, height: 675 },
        } as Partial<SpaceEvent>),
      });
      expect(asksBeforeReload()).toBe(false);
      await change();
      expect(asksBeforeReload()).toBe(true);
    });

    it('asks after a refusal, and never while a save is on its way or after it', async () => {
      create.mockResolvedValueOnce({ ok: false, status: 500, message: 'We could not save the event. Try again.', errors: {} });
      let answer: (value: ReturnType<typeof saved>) => void = () => undefined;
      create.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
      renderForm();
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent('We could not save the event. Try again.'));
      expect(asksBeforeReload()).toBe(true);

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(asksBeforeReload()).toBe(false);
      await act(async () => answer(saved({ host: ME })));
      await waitFor(() => expect(shared.visit).toHaveBeenCalled());
      expect(asksBeforeReload()).toBe(false);
      expect(stopsLink()).toBe(false);
    });

    it('does not ask for what the first request saved when the publication fails, and asks again after a new change', async () => {
      update.mockResolvedValue(saved({ state: 'draft', title: 'A better title', host: ME }));
      setState.mockResolvedValue({ ok: false, status: 422, message: 'An event that started cannot be published.', errors: {} });
      renderForm({ event: eventFixture('e1', 'Office hour', { state: 'draft', host: ME }) });
      fill('Title', 'A better title');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent('Your changes are saved.'));
      expect(screen.getByLabelText('Title')).toHaveValue('A better title');
      expect(asksBeforeReload()).toBe(false);

      fill('Title', 'The best title');
      expect(asksBeforeReload()).toBe(true);
    });

    it('is the form of a published event after a publication, also when the next page does not come', async () => {
      update.mockResolvedValue(saved({ state: 'draft', host: ME }));
      setState.mockResolvedValue(saved({ state: 'published', host: ME }));
      renderForm({ event: eventFixture('e1', 'Office hour', { state: 'draft', host: ME }) });
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(shared.visit).toHaveBeenCalledOnce());

      expect(await screen.findByRole('button', { name: 'Save changes' })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
    });

    it('keeps the words that come while the first request runs, and asks for them when the publication is refused', async () => {
      let answer: (value: ReturnType<typeof saved>) => void = () => undefined;
      update.mockReturnValue(new Promise((resolve) => (answer = resolve)));
      setState.mockResolvedValue({ ok: false, status: 422, message: 'An event that started cannot be published.', errors: {} });
      renderForm({ event: eventFixture('e1', 'Office hour', { state: 'draft', host: ME }) });
      fill('Title', 'A better title');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(update).toHaveBeenCalled());
      fill('Title', 'A better title, typed later');
      await act(async () => answer(saved({ state: 'draft', title: 'A better title', host: ME })));

      await waitFor(() => expect(formError()).toHaveTextContent('Your changes are saved.'));
      expect(screen.getByLabelText('Title')).toHaveValue('A better title, typed later');
      expect(asksBeforeReload()).toBe(true);
    });

    it.each([
      ['a new event', null],
      ['a stored event', eventFixture('e1', 'Office hour', { host: ME })],
    ])('asks again after a new change when the next page does not come: %s', async (_what, event) => {
      create.mockResolvedValue(saved({ title: 'A better title', state: 'published', host: ME }));
      update.mockResolvedValue(saved({ title: 'A better title', host: ME }));
      renderForm({ event });
      if (event === null) {
        fillTimes();
      }
      // The spaces around the words are not a change that is not saved
      fill('Title', 'A better title ');
      await userEvent.click(screen.getByRole('button', { name: event === null ? 'Publish' : 'Save changes' }));
      await waitFor(() => expect(shared.visit).toHaveBeenCalledOnce());
      expect(asksBeforeReload()).toBe(false);

      fill('Title', 'The best title');
      expect(asksBeforeReload()).toBe(true);
      expect(stopsLink()).toBe(true);
      // The event is on the server: the next press saves it again, and makes no second one
      await userEvent.click(await screen.findByRole('button', { name: 'Keep editing' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      create.mockClear();
      update.mockClear();
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await waitFor(() => expect(update).toHaveBeenCalledOnce());
      expect(create).not.toHaveBeenCalled();
    });
  });

  describe('the errors (rule 30)', () => {
    // The errors show first, and the focus moves after them (`useFocusOnRefusal`): a test waits for each of the two
    it('shows the errors of the form next to their fields, gives the focus to the first one, and sends nothing', async () => {
      renderForm();
      const button = screen.getByRole('button', { name: 'Save as draft' });

      await userEvent.click(button);

      expect(await screen.findByText('Use between 3 and 200 characters')).toHaveAttribute('role', 'alert');
      expect(screen.getByText('Choose a start date')).toHaveAttribute('role', 'alert');
      expect(screen.getByText('Choose a start time')).toHaveAttribute('role', 'alert');
      expect(screen.getByText('Choose an end time')).toHaveAttribute('role', 'alert');
      expect(screen.getByLabelText('Title')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Title')).toHaveAttribute('aria-describedby', 'event-title-error');
      await waitFor(() => expect(screen.getByLabelText('Title')).toHaveFocus());
      expect(formError()).toHaveTextContent(EVENT_WORDS.fixTheFields);
      expect(formError()).toHaveAttribute('role', 'alert');
      expect(create).not.toHaveBeenCalled();
    });

    it('refuses an address that is no http or https address, next to its field', async () => {
      renderForm();
      fillTimes();
      fill('Meeting address', NOT_AN_ADDRESS);

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      expect(await screen.findByText('Use an address that starts with http:// or https://')).toHaveAttribute(
        'id',
        'event-meeting-url-error',
      );
      expect(create).not.toHaveBeenCalled();
    });

    it('says above the buttons what no field shows, also when another field has an error (#1589)', async () => {
      create.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The title is too short. (and 1 more error)',
        errors: { state: ['Members cannot publish an event here.'], title: ['The title is too short.'] },
      });
      renderForm();
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      expect(await screen.findByText('The title is too short.')).toHaveAttribute('id', 'event-title-error');
      expect(formError()?.textContent).toBe('Members cannot publish an event here.');
      await waitFor(() => expect(screen.getByLabelText('Title')).toHaveFocus());
    });

    it.each(['meeting_url', 'notes', 'host_cuid'])(
      'says above the buttons an error of a field that the form does not show: %s',
      async (name) => {
        create.mockResolvedValue({ ok: false, status: 400, message: 'Refused', errors: { [name]: ['Choose something else.'] } });
        // In a live room, before its end, by a member
        renderForm({ rooms: ROOMS });
        fillTimes();
        await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

        await waitFor(() => expect(formError()?.textContent).toBe('Choose something else.'));
        expect(screen.getAllByText('Choose something else.')).toHaveLength(1);
      },
    );

    it('shows a field error of the server next to its field: the start under "Start time", the end under "End time"', async () => {
      create.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The given data was invalid.',
        errors: {
          starts_at: ['Choose a start in the future'],
          ends_at: ['An event lasts 24 hours at most'],
          title: ['Use at least 3 characters for the title.'],
          host_cuid: ['Choose a member of the community who can read this space'],
          cover_upload_cuid: ['Choose an image uploaded in this community'],
        },
      });
      renderForm({ permissions: OWNER });
      fillTimes();
      const button = screen.getByRole('button', { name: 'Publish' });

      await userEvent.click(button);

      const start = await screen.findByText('Choose a start in the future');
      expect(start).toHaveAttribute('role', 'alert');
      expect(start).toHaveAttribute('id', 'event-start-time-error');
      expect(screen.getByText('An event lasts 24 hours at most')).toHaveAttribute('id', 'event-end-time-error');
      expect(screen.getByText('Use at least 3 characters for the title.')).toHaveAttribute('id', 'event-title-error');
      expect(screen.getByText('Choose a member of the community who can read this space')).toHaveAttribute('id', 'event-host-error');
      expect(screen.getByText('Choose an image uploaded in this community')).toHaveAttribute('id', 'event-cover-error');
      // The focus goes to the first field with an error, and the page stays
      await waitFor(() => expect(screen.getByLabelText('Title')).toHaveFocus());
      expect(shared.visit).not.toHaveBeenCalled();
      expect(formError()).toBeEmptyDOMElement();
    });

    it('links the error of "Time zone" to its field, which is marked as invalid', async () => {
      create.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The given data was invalid.',
        errors: { time_zone: ['Choose a time zone of the list'] },
      });
      renderForm();
      fillTimes();
      // A valid field has no error state, and nothing describes it
      expect(zoneField()).not.toHaveAttribute('aria-invalid');
      expect(zoneField()).not.toHaveAttribute('aria-describedby');

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      const error = await screen.findByText('Choose a time zone of the list');
      expect(error).toHaveAttribute('role', 'alert');
      expect(error).toHaveAttribute('id', 'event-time-zone-error');
      expect(zoneField()).toHaveAttribute('aria-invalid', 'true');
      expect(zoneField()).toHaveAttribute('aria-describedby', 'event-time-zone-error');
      expect(zoneField()).toHaveAccessibleDescription('Choose a time zone of the list');
    });

    it('keeps its live regions in the page while they are empty, never with display none: their first text is read', () => {
      renderForm();

      // An empty region that is `display: none` is not in the accessibility tree
      const regions = ['event-when-summary', 'event-form-error'].map((slot) => document.querySelector(`[data-slot="${slot}"]`));
      for (const region of regions) {
        expect(region).toBeEmptyDOMElement();
        expect(region).toHaveClass('empty:sr-only');
        expect(region).not.toHaveClass('empty:hidden');
        expect(region).not.toHaveClass('hidden');
      }
      expect(regions.map((region) => region?.getAttribute('role'))).toEqual(['status', 'alert']);
    });

    it('shows a refused rule of the server (422) above the buttons, with its words', async () => {
      update.mockResolvedValue(saved({ state: 'draft' }));
      setState.mockResolvedValue({ ok: false, status: 422, message: 'An event that started cannot be published again.', errors: {} });
      renderForm({ event: eventFixture('e1', 'Weekly review', { state: 'draft', host: ME }) });

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(formError()).toHaveTextContent('An event that started cannot be published again.'));
      expect(formError()).toHaveAttribute('role', 'alert');
      const buttons = screen.getByRole('button', { name: 'Publish' });
      expect((formError() as Element).compareDocumentPosition(buttons) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(shared.visit).not.toHaveBeenCalled();
    });

    it('keeps the focus on the busy button, and sends one request for two clicks', async () => {
      let answer: (value: Awaited<ReturnType<typeof knowiiApiClient.communities.events.create>>) => void = () => undefined;
      create.mockImplementation(
        () =>
          new Promise((resolve) => {
            answer = resolve;
          }),
      );
      renderForm();
      fillTimes();
      const button = screen.getByRole('button', { name: 'Publish' });

      await userEvent.click(button);
      await waitFor(() => expect(button).toHaveAttribute('aria-busy', 'true'));
      await userEvent.click(button);
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      expect(create).toHaveBeenCalledTimes(1);
      expect(button).not.toBeDisabled();
      expect(document.activeElement).not.toBe(document.body);
      await act(async () => answer(saved()));
      await waitFor(() => expect(shared.visit).toHaveBeenCalledTimes(1));
    });
  });

  describe('the three fields of the answers (#1515, rules 45 to 54)', () => {
    const published = (changes: Record<string, unknown> = {}) =>
      eventFixture('e1', 'Weekly review', { body: 'Bring questions', host: ME, ...changes });
    const visibility = () => screen.getByRole('group', { name: 'Who sees the meeting address and the place' });
    const limit = () => screen.getByLabelText<HTMLInputElement>('Limit of places');
    const replay = () => screen.getByRole<HTMLInputElement>('checkbox', { name: 'A replay will exist' });

    it('puts them after "Place" and before "Host", in their order (rule 45)', () => {
      renderForm({ permissions: OWNER });

      const order = [
        screen.getByLabelText('Also in a place (optional)'),
        visibility(),
        limit(),
        replay(),
        screen.getByRole('combobox', { name: 'Host' }),
      ];
      for (let index = 1; index < order.length; index++) {
        expect(
          (order[index - 1] as HTMLElement).compareDocumentPosition(order[index] as HTMLElement) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
      }
    });

    it('asks who sees the meeting address in a fieldset with two radios, and starts a new event with "Every member" (rule 46)', () => {
      renderForm();

      expect(visibility().tagName).toBe('FIELDSET');
      expect(visibility().querySelector('legend')).toHaveTextContent('Who sees the meeting address and the place');
      const radios = within(visibility()).getAllByRole('radio');
      expect(radios.map((radio) => radio.closest('label')?.textContent)).toEqual(['Every member', 'Members who answer Yes']);
      expect(within(visibility()).getByRole('radio', { name: 'Every member' })).toBeChecked();
      expect(screen.queryByText('The host, the owner and the admins always see them.')).toBeNull();
    });

    it('starts an edit with the stored choice, and says who always sees them with "Members who answer Yes" (rule 46)', async () => {
      renderForm({ event: published({ location_visibility: 'going' }) });

      expect(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' })).toBeChecked();
      const hint = screen.getByText('The host, the owner and the admins always see them.');
      // A polite status that describes the group: it is read when it comes, and when the focus enters the group
      expect(hint).toHaveAttribute('role', 'status');
      expect(visibility()).toHaveAccessibleDescription('The host, the owner and the admins always see them.');

      await userEvent.click(within(visibility()).getByRole('radio', { name: 'Every member' }));
      expect(screen.queryByText('The host, the owner and the admins always see them.')).toBeNull();
      // The region stays in the page, empty
      expect(hint).toBeInTheDocument();
      expect(hint).toBeEmptyDOMElement();
    });

    it('moves the choice with the arrow keys: one tab stop for the two radios (rule 46)', async () => {
      renderForm();

      within(visibility()).getByRole('radio', { name: 'Every member' }).focus();
      await userEvent.keyboard('{ArrowDown}');

      expect(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' })).toBeChecked();
      expect(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' })).toHaveFocus();
      await userEvent.tab();
      expect(limit()).toHaveFocus();
    });

    it('writes the hints of "Meeting address" and "Place" for the choice (rule 47)', async () => {
      renderForm();
      const address = screen.getByLabelText('Meeting address');
      const place = screen.getByLabelText('Also in a place (optional)');
      expect(address).toHaveAccessibleDescription('An address that starts with https://. Only members see it.');
      expect(place).toHaveAccessibleDescription('For example a street address. Only members see it.');

      await userEvent.click(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' }));

      expect(address).toHaveAccessibleDescription('An address that starts with https://. Only members who answer Yes see it.');
      expect(place).toHaveAccessibleDescription('For example a street address. Only members who answer Yes see it.');
    });

    it('has a field "Limit of places" with its label and its hint, empty for a new event (rule 48)', () => {
      renderForm();

      expect(limit()).toHaveValue('');
      expect(limit()).toHaveAttribute('inputmode', 'numeric');
      expect(limit()).toHaveAccessibleDescription('Leave empty for no limit. Only the Yes answers take a place.');
      expect(screen.getByText('Limit of places').tagName).toBe('LABEL');
    });

    it.each(['0', '5001', '1.5', 'abc'])('refuses the limit "%s" next to its field, and sends nothing (rule 48)', async (value) => {
      renderForm();
      fillTimes();
      fill('Limit of places', value);

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      const error = await screen.findByText('Use a whole number from 1 to 5000, or leave the field empty');
      expect(error).toHaveAttribute('role', 'alert');
      expect(limit()).toHaveAttribute('aria-invalid', 'true');
      expect(limit().getAttribute('aria-describedby')).toContain(error.id);
      expect(create).not.toHaveBeenCalled();
      expect(formError()).toHaveTextContent(EVENT_WORDS.fixTheFields);
    });

    it.each([
      ['1', 1],
      ['5000', 5000],
      [' 40 ', 40],
    ])('accepts the limit "%s" and sends it as a number (rule 48)', async (value, sent) => {
      renderForm();
      fillTimes();
      fill('Limit of places', value);

      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));

      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).toMatchObject({ capacity: sent });
    });

    it('sends no request for the Yes answers of a new event and of a draft, and shows no line (rule 49)', async () => {
      const { unmount } = renderForm();
      expect(answersList).not.toHaveBeenCalled();
      expect(capacityStatus()).toBeEmptyDOMElement();
      unmount();

      renderForm({ event: published({ state: 'draft', can_answer: false }) });
      await act(async () => undefined);
      expect(answersList).not.toHaveBeenCalled();
      expect(capacityStatus()).toBeEmptyDOMElement();
    });

    it.each([
      [0, ''],
      [1, '1 member answered Yes.'],
      [12, '12 members answered Yes.'],
    ])('reads the number of Yes answers of a published event one time, and says it under the limit: %i (rule 49)', async (yes, words) => {
      answersList.mockResolvedValue(yesAnswers(yes));
      renderForm({ event: published({ capacity: 40 }) });

      await waitFor(() => expect(answersList).toHaveBeenCalledTimes(1));
      expect(answersList).toHaveBeenCalledWith('c1', 's1', 'e1', 'yes', 1, 0);
      await waitFor(() => expect(capacityStatus().textContent).toBe(words));
      // A polite status that is in the page from the start, and a part of the description of the field when it says something
      expect(capacityStatus()).toHaveAttribute('role', 'status');
      expect(limit()).toHaveAccessibleDescription(
        `Leave empty for no limit. Only the Yes answers take a place.${words === '' ? '' : ` ${words}`}`,
      );

      // A change of the form sends no second request
      fill('Title', 'A better title');
      fill('Limit of places', '50');
      expect(answersList).toHaveBeenCalledTimes(1);
    });

    it('reads the Yes answers of a cancelled event too (rule 49)', async () => {
      answersList.mockResolvedValue(yesAnswers(3));
      renderForm({ event: published({ state: 'cancelled', can_answer: false }) });

      await waitFor(() => expect(capacityStatus()).toHaveTextContent('3 members answered Yes.'));
    });

    it('shows no line and no error when the number cannot be read (rule 49)', async () => {
      answersList.mockResolvedValue({ ok: false, status: 500, message: 'Failed to load the answers.', errors: {} });
      renderForm({ event: published({ capacity: 40 }) });

      await waitFor(() => expect(answersList).toHaveBeenCalledTimes(1));
      await act(async () => undefined);
      expect(capacityStatus()).toBeEmptyDOMElement();
      expect(screen.queryByText('Failed to load the answers.')).toBeNull();
      expect(screen.queryByRole('alert', { name: /answers/ })).toBeNull();
      expect(formError()).toBeEmptyDOMElement();
    });

    it('says what a limit under the number of Yes answers means, as a hint, and saves it (rule 50)', async () => {
      answersList.mockResolvedValue(yesAnswers(12));
      renderForm({ event: published({ capacity: 40 }) });
      await waitFor(() => expect(capacityStatus()).toHaveTextContent('12 members answered Yes.'));

      // While the person types, the line waits: it changes when the field is left
      fill('Limit of places', '10', false);
      expect(capacityStatus().textContent).toBe('12 members answered Yes.');
      fireEvent.blur(limit());

      expect(capacityStatus().textContent).toBe('12 members answered Yes. Nobody is removed. No other member can answer Yes.');
      // A hint in the polite status, not an error
      expect(limit()).not.toHaveAttribute('aria-invalid', 'true');
      expect(screen.queryByText('Use a whole number from 1 to 5000, or leave the field empty')).toBeNull();

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { capacity: 10 }));
    });

    it.each([
      ['the same number', '12'],
      ['a larger number', '13'],
      ['no limit', ''],
      ['a text that is no limit', 'abc'],
    ])('keeps the plain line for %s (rule 50)', async (_name, value) => {
      answersList.mockResolvedValue(yesAnswers(12));
      renderForm({ event: published({ capacity: 10 }) });
      // The stored limit is under the number of Yes answers: the form says so when it opens
      await waitFor(() => expect(capacityStatus()).toHaveTextContent('Nobody is removed.'));

      fill('Limit of places', value);

      expect(capacityStatus().textContent).toBe('12 members answered Yes.');
    });

    it('has the checkbox "A replay will exist" with its hint, not ticked for a new event (rule 51)', async () => {
      renderForm();

      expect(replay()).not.toBeChecked();
      expect(replay()).toHaveAccessibleDescription('Members can then answer Replay only.');

      await userEvent.click(screen.getByText('A replay will exist'));
      expect(replay()).toBeChecked();
    });

    it('sends the three fields with a new event (rule 52)', async () => {
      renderForm();
      fillTimes();
      await userEvent.click(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' }));
      fill('Limit of places', '40');
      await userEvent.click(replay());

      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      expect(create.mock.calls[0]?.[2]).toMatchObject({
        location_visibility: 'going',
        capacity: 40,
        replay_expected: true,
        state: 'published',
      });
    });

    it.each([
      ['who sees the meeting address', { location_visibility: 'going' }],
      ['the limit', { capacity: 25 }],
      ['the replay choice', { replay_expected: true }],
    ] as const)('sends only %s when it is the one that changed (rule 52)', async (_name, change) => {
      renderForm({ event: published({ capacity: 40 }) });

      if ('location_visibility' in change) {
        await userEvent.click(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' }));
      } else if ('capacity' in change) {
        fill('Limit of places', '25');
      } else {
        await userEvent.click(replay());
      }
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', change));
    });

    it('sends an empty limit as null, and nothing when the limit was already empty (rule 52)', async () => {
      const { unmount } = renderForm({ event: published({ capacity: 40, location_visibility: 'going', replay_expected: true }) });
      expect(limit()).toHaveValue('40');
      fill('Limit of places', '');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { capacity: null }));
      unmount();
      update.mockClear();

      renderForm({ event: published({ capacity: null }) });
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {}));
    });

    it('shows a field error of the server next to each of the three fields (rule 53)', async () => {
      update.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The provided data is invalid',
        errors: {
          capacity: ['The capacity field must not be greater than 5000.'],
          location_visibility: ['The selected location visibility is invalid.'],
          replay_expected: ['The replay expected field must be true or false.'],
        },
      });
      renderForm({ event: published() });
      fill('Limit of places', '50');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      const capacityError = await screen.findByText('The capacity field must not be greater than 5000.');
      expect(limit().getAttribute('aria-describedby')).toContain(capacityError.id);
      expect(limit()).toHaveAttribute('aria-invalid', 'true');
      expect(within(visibility()).getByText('The selected location visibility is invalid.')).toHaveAttribute('role', 'alert');
      const replayError = screen.getByText('The replay expected field must be true or false.');
      expect(replay().getAttribute('aria-describedby')).toContain(replayError.id);
      // Each error is next to its field: nothing above the buttons
      expect(formError()).toBeEmptyDOMElement();
      // The first one belongs to a group: the focus goes to its choice
      await waitFor(() => expect(within(visibility()).getByRole('radio', { checked: true })).toHaveFocus());
      expect(shared.visit).not.toHaveBeenCalled();
    });

    it.each<[string, () => HTMLElement]>([
      ['cover_upload_cuid', () => screen.getByRole('button', { name: EVENT_WORDS.chooseCover })],
      ['replay_expected', () => replay()],
    ])('gives the focus to the control of "%s" when the server refuses it', async (field, control) => {
      update.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The provided data is invalid',
        errors: { [field]: ['This choice is not possible.'] },
      });
      renderForm({ event: published() });
      fill('Limit of places', '50');

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      expect(await screen.findByText('This choice is not possible.')).toHaveAttribute('role', 'alert');
      await waitFor(() => expect(control()).toHaveFocus());
    });

    it('shows the limit and the replay choice of a copy: the server copied them (rule 54)', () => {
      // The form of the draft that "Duplicate" made
      renderForm({
        event: published({ state: 'draft', can_answer: false, capacity: 40, replay_expected: true, location_visibility: 'going' }),
      });

      expect(limit()).toHaveValue('40');
      expect(replay()).toBeChecked();
      expect(within(visibility()).getByRole('radio', { name: 'Members who answer Yes' })).toBeChecked();
    });

    it('listens to no live signal: nothing changes what the host typed (rule 58)', async () => {
      const { emitSocketEvent } = await import('@/test-utils/fake-echo');
      answersList.mockResolvedValue(yesAnswers(12));
      renderForm({ event: published({ capacity: 40 }) });
      await waitFor(() => expect(capacityStatus()).toHaveTextContent('12 members answered Yes.'));
      fill('Limit of places', '30');

      act(() => emitSocketEvent('community.c1.space.s1', 'space.event.answers.changed', { space_cuid: 's1', event_cuid: 'e1' }));
      act(() => emitSocketEvent('community.c1.space.s1', 'space.event.updated', { space_cuid: 's1', event_cuid: 'e1' }));

      expect(limit()).toHaveValue('30');
      expect(answersList).toHaveBeenCalledTimes(1);
    });
  });

  describe('"Where" and the live rooms (#1933, rooms design 3.1)', () => {
    const where = () => screen.getByRole('group', { name: 'Where' });
    const choice = (name: string) => within(where()).getByRole<HTMLInputElement>('radio', { name });
    const choices = () =>
      within(where())
        .getAllByRole('radio')
        .map((radio) => [radio.closest('label')?.textContent, (radio as HTMLInputElement).checked]);
    const refused = (metadata: unknown) => ({
      ok: false as const,
      status: 422,
      message: 'The rooms are not free at this time. The next free times: ...',
      errors: {},
      metadata,
    });
    // The comma after the day depends on the version of the browser
    const THURSDAY = /^Thu,? 19 Nov, 17:00$/;
    // 17:30 the same day, and 17:00 the day after, in Brussels
    const FREE = { free_starts: ['2026-11-18T16:30:00Z', '2026-11-19T16:00:00Z'] };

    it('starts a new event in a live room when the community has them, with the size and the longest event', async () => {
      renderForm({ rooms: ROOMS });

      expect(choices()).toEqual([
        ['Here, in a live room', true],
        ['At another address', false],
        ['In a place', false],
      ]);
      const size = 'This room holds 12 people: the host and 11 more. An event in it lasts 3 hours and 40 minutes at most.';
      expect(choice('Here, in a live room')).toHaveAccessibleDescription(size);
      expect(screen.queryByLabelText('Meeting address')).toBeNull();
      expect(screen.getByLabelText('Also in a place (optional)')).toBeInTheDocument();

      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({ has_room: true, meeting_url: null, place: null });
    });

    it('says the length in words', () => {
      renderForm({ rooms: { max_people: 2, longest_minutes: 61, own_people: null } });
      expect(
        screen.getByText('This room holds 2 people: the host and 1 more. An event in it lasts 1 hour and 1 minute at most.'),
      ).toBeVisible();
    });

    it('starts a new event at another address when the community may not use the rooms', async () => {
      renderForm();

      expect(choices()).toEqual([
        ['At another address', true],
        ['In a place', false],
      ]);
      fillTimes();
      fill('Meeting address', 'https://meet.example.com/new');
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).toMatchObject({ meeting_url: 'https://meet.example.com/new' });
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('has_room');
    });

    it.each([
      ['a room', { has_room: true, meeting_url: null, place: 'Library' }, 'Here, in a live room'],
      ['an address', { place: 'Library' }, 'At another address'],
      ['a place alone', { meeting_url: null, place: 'Library' }, 'In a place'],
      ['nothing yet', { meeting_url: null, place: null }, 'At another address'],
    ])(
      'keeps the choice of an event with %s, and sends nothing for it (also for the copy of "Duplicate")',
      async (_name, changes, checked) => {
        renderForm({ rooms: ROOMS, event: eventFixture('e1', 'Weekly review', { ...changes, state: 'draft', host: ME }) });

        expect(choice(checked)).toBeChecked();
        expect(screen.getByLabelText(checked === 'In a place' ? 'Place' : 'Also in a place (optional)')).toHaveValue(changes.place ?? '');
        await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
        await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', {}));
      },
    );

    it('moves an event from its address to a room and back, and keeps the address that the person typed', async () => {
      renderForm({ rooms: ROOMS, event: eventFixture('e1', 'Weekly review', { state: 'draft', host: ME }) });
      // A wrong address behind another choice stops no save
      fill('Meeting address', 'no address');
      await userEvent.click(choice('Here, in a live room'));
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { has_room: true, meeting_url: null }));

      await userEvent.click(choice('At another address'));
      expect(screen.getByLabelText('Meeting address')).toHaveValue('no address');
    });

    it('takes the room away', async () => {
      const event = eventFixture('e1', 'Weekly review', { state: 'draft', has_room: true, meeting_url: null, host: ME });
      renderForm({ rooms: ROOMS, event });
      await userEvent.click(choice('In a place'));
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { has_room: false }));
    });

    describe('while the event is published', () => {
      const event = eventFixture('e1', 'Weekly review', { has_room: true, meeting_url: null, place: 'Library', host: ME });
      const answers = (answer: object) =>
        vi.spyOn(knowiiApiClient.communities.events.room, 'get').mockResolvedValue(answer as unknown as ApiResult<EventRoom>);
      const takeAway = async () => {
        renderForm({ rooms: ROOMS, event });
        await userEvent.click(choice('In a place'));
        await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      };

      it('takes the room away at once when nobody can be in it', async () => {
        answers({ ok: true, data: { open: false } });
        await takeAway();
        await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { has_room: false }));
        expect(screen.queryByRole('dialog')).toBeNull();
      });

      it.each([
        ['is open', { ok: true, data: { open: true } }, /The room is open now\./],
        ['cannot be asked', { ok: false, status: 503, message: 'No.', errors: {} }, /We cannot see at the moment/],
      ])('asks first when the room %s, and saves only with a yes', async (_name, answer, words) => {
        answers(answer);
        await takeAway();
        let question = within(await screen.findByRole('dialog', { name: 'End the session in the live room?' }));
        expect(question.getByText(words)).toBeVisible();
        await userEvent.click(question.getByRole('button', { name: 'Cancel' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(update).not.toHaveBeenCalled();

        await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
        question = within(await screen.findByRole('dialog'));
        await userEvent.click(question.getByRole('button', { name: 'End the session and save' }));
        await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { has_room: false }));
      });
    });

    it('asks who can join the room, and says what an empty limit means there: never "no limit"', async () => {
      renderForm({ rooms: ROOMS });
      const limit = screen.getByLabelText('Limit of places');
      const who = screen.getByRole('group', { name: 'Who can join the room' });
      expect(limit).toHaveAccessibleDescription('Leave empty: every member can answer Yes. The first 12 people get in.');

      await userEvent.click(within(who).getByRole('radio', { name: 'Members who answer Yes' }));
      expect(limit).toHaveAccessibleDescription('Leave empty for all the places of the room: 11, and one for the host.');
      expect(who).not.toHaveAccessibleDescription();

      await userEvent.click(choice('At another address'));
      expect(limit).toHaveAccessibleDescription('Leave empty for no limit. Only the Yes answers take a place.');
      expect(screen.getByRole('group', { name: 'Who sees the meeting address and the place' })).toBeInTheDocument();
    });

    it('offers the next free times as buttons: one press moves the event, and the next one publishes it', async () => {
      create.mockResolvedValueOnce(refused(FREE));
      renderForm({ rooms: ROOMS });
      fillTimes('2026-11-18', '17:00', '18:30');
      const scroll = vi.mocked(Element.prototype.scrollIntoView);
      scroll.mockClear();
      const publish = screen.getByRole('button', { name: 'Publish' });
      await userEvent.click(publish);

      const times = await screen.findByRole('group', { name: 'Choose one of them:' });
      expect(
        within(times)
          .getAllByRole('button')
          .map((button) => button.textContent),
      ).toEqual(['17:30', expect.stringMatching(THURSDAY)]);
      // The focus stays, and the block with the words and the button comes into view, with one scroll
      expect(publish).toHaveFocus();
      expect(scroll.mock.calls).toEqual([[{ block: 'nearest' }]]);
      const shown = scroll.mock.contexts[0] as Element;
      expect([formError(), times, publish].map((part) => shown.contains(part))).toEqual([true, true, true]);
      expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

      await userEvent.click(within(times).getByRole('button', { name: THURSDAY }));
      expect(screen.getByLabelText('Start date')).toHaveValue('2026-11-19');
      expect(screen.getByLabelText('Start time')).toHaveValue('17:00');
      expect(screen.getByLabelText('End time')).toHaveValue('18:30');
      expect(screen.queryByRole('group', { name: 'Choose one of them:' })).toBeNull();
      expect(formError()).toBeEmptyDOMElement();
      expect(publish).toHaveFocus();
      expect(document.querySelector('[data-slot="event-chosen-start"]')).toHaveTextContent(
        /^Now: Thursday 19 November, 17:00 to 18:30.*Nothing is saved yet\.$/,
      );

      await userEvent.click(publish);
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(create.mock.calls[1]?.[2]).toMatchObject({
        starts_at: '2026-11-19T17:00:00+01:00',
        ends_at: '2026-11-19T18:30:00+01:00',
        state: 'published',
      });
    });

    it('moves a published event with "Save changes", over midnight, and to the second 02:30 of the night when the clocks go back', async () => {
      update.mockResolvedValueOnce(refused({ free_starts: ['2026-11-18T22:30:00Z'] }));
      renderForm({ rooms: ROOMS, event: eventFixture('e1', 'Weekly review', { has_room: true, meeting_url: null, host: ME }) });
      fill('Start time', '16:30');
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await userEvent.click(await screen.findByRole('button', { name: '23:30' }));
      expect(screen.getByLabelText('End time')).toHaveValue('01:00');
      expect(screen.getByLabelText('End date')).toHaveValue('2026-11-19');
      expect(screen.getByRole('button', { name: 'Save changes' })).toHaveFocus();

      // 02:30 in winter time
      update.mockResolvedValueOnce(refused({ free_starts: ['2027-10-31T01:30:00Z'] }));
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await userEvent.click(await screen.findByRole('button', { name: /^Sun,? 31 Oct, 02:30$/ }));
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await waitFor(() => expect(update).toHaveBeenCalledTimes(3));
      expect(update.mock.calls[2]?.[3]).toMatchObject({ starts_at: '2027-10-31T02:30:00+01:00', ends_at: '2027-10-31T04:00:00+01:00' });
    });

    it('offers the free times also when the publication of a stored draft is refused', async () => {
      const event = eventFixture('e1', 'Weekly review', { state: 'draft', has_room: true, meeting_url: null, host: ME });
      update.mockResolvedValue({ ok: true, message: '', data: event });
      setState.mockResolvedValueOnce(refused(FREE));
      renderForm({ rooms: ROOMS, event });
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      const times = await screen.findByRole('group', { name: 'Choose one of them:' });
      expect(within(times).getAllByRole('button')).toHaveLength(2);
      // The sentence that names the free times is the last one, over the buttons
      expect(formError()).toHaveTextContent(/^Your changes are saved\. The event is not published\. The rooms are not free at this time\./);

      // The new time is not saved: no sentence says that everything is
      await userEvent.click(within(times).getAllByRole('button')[0] as HTMLElement);
      expect(formError()).toBeEmptyDOMElement();
    });

    it('leaves nothing of a refusal of the rooms when the next one is about something else, or the event goes elsewhere', async () => {
      create.mockResolvedValue(refused(FREE));
      renderForm({ rooms: ROOMS });
      fillTimes();
      const publish = screen.getByRole('button', { name: 'Publish' });
      const times = () => screen.queryByRole('group', { name: 'Choose one of them:' });
      await userEvent.click(publish);
      await waitFor(() => expect(times()).toBeInTheDocument());

      // A field that is wrong: nothing is sent
      fill('Title', '');
      await userEvent.click(publish);
      await waitFor(() => expect(formError()).toHaveTextContent('Some fields need a change'));
      expect(times()).toBeNull();

      fill('Title', 'A talk');
      await userEvent.click(publish);
      await waitFor(() => expect(times()).toBeInTheDocument());
      await userEvent.click(choice('At another address'));
      expect(times()).toBeNull();
      expect(formError()).toBeEmptyDOMElement();

      // Another refusal, without free times
      await userEvent.click(choice('Here, in a live room'));
      await userEvent.click(publish);
      await waitFor(() => expect(times()).toBeInTheDocument());
      create.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'This instance has no live rooms',
        errors: { has_room: ['This instance has no live rooms'] },
        metadata: null,
      });
      await userEvent.click(publish);
      await waitFor(() => expect(formError()).toHaveTextContent(/^This instance has no live rooms$/));
      expect(times()).toBeNull();
    });

    it('takes away what the server said about the room when the event goes elsewhere', async () => {
      create.mockResolvedValueOnce({ ...refused(null), message: 'An event in a live room lasts 3 hours and 40 minutes at most.' });
      renderForm({ rooms: ROOMS });
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent('lasts 3 hours'));
      await userEvent.click(choice('At another address'));
      expect(formError()).toBeEmptyDOMElement();

      await userEvent.click(choice('Here, in a live room'));
      create.mockResolvedValueOnce({ ...refused(null), errors: { capacity: ['The room holds the host and 11 more.'] } });
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      expect(await screen.findByText('The room holds the host and 11 more.')).toBeVisible();
      await userEvent.click(choice('In a place'));
      expect(screen.queryByText('The room holds the host and 11 more.')).toBeNull();
    });

    it('asks for the place of an event "In a place" when the members will read it, and not for a draft', async () => {
      const { unmount } = renderForm({ rooms: ROOMS });
      fillTimes();
      await userEvent.click(choice('In a place'));
      const place = () => screen.getByLabelText('Place');
      fill('Place', '   ');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(place()).toHaveFocus());
      expect(place()).toHaveAccessibleDescription(/Write where it takes place\.$/);
      expect(place()).toBeInvalid();
      expect(formError()).toHaveTextContent('Some fields need a change');
      expect(create).not.toHaveBeenCalled();

      // The question goes with the choice
      await userEvent.click(choice('Here, in a live room'));
      expect(screen.queryByText('Write where it takes place.')).toBeNull();
      await userEvent.click(choice('In a place'));
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
      unmount();

      renderForm({ rooms: ROOMS });
      fillTimes();
      await userEvent.click(choice('In a place'));
      fill('Place', 'Library');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(create.mock.calls[1]?.[2]).toMatchObject({ place: 'Library', state: 'published' });
    });

    it('keeps what is wrong with every choice of "Where"', async () => {
      renderForm({ rooms: ROOMS });
      fillTimes();
      const publish = () => userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      const FIELDS = 'Not saved. Some fields need a change: see the message next to each one.';
      const LIMIT = /^Use a whole number from 1 to/;

      // Only the place is missing: the sentence above the buttons goes with it
      await userEvent.click(choice('In a place'));
      await publish();
      await waitFor(() => expect(formError()).toHaveTextContent(FIELDS));
      await userEvent.click(choice('Here, in a live room'));
      expect(formError()).toBeEmptyDOMElement();

      // The limit is no number, wherever the event is
      fill('Limit of places', 'many');
      await publish();
      expect(await screen.findByText(LIMIT)).toBeVisible();
      await userEvent.click(choice('At another address'));
      await waitFor(() => expect(screen.getByLabelText('Limit of places')).toBeInvalid());
      expect(screen.getByText(LIMIT)).toBeVisible();
      expect(formError()).toHaveTextContent(FIELDS);
      fill('Limit of places', '');

      // The end is before the start: no field of the form library
      fill('End time', '01:00');
      fill('End date', '2026-11-17');
      await userEvent.click(choice('In a place'));
      await publish();
      await waitFor(() => expect(screen.getByLabelText('End time')).toBeInvalid());
      expect(formError()).toHaveTextContent(FIELDS);
      await userEvent.click(choice('At another address'));
      expect(formError()).toHaveTextContent(FIELDS);
      expect(create).not.toHaveBeenCalled();
    });

    it.each([
      [403, 'This action is unauthorized.', true],
      [429, 'Too Many Requests', true],
      [422, 'An event in a live room lasts 3 hours and 40 minutes at most.', false],
    ])('after a refusal %s of the event in a room, another choice keeps the words: %s (%s)', async (status, message, stays) => {
      create.mockResolvedValue({ ...refused(null), status, message });
      renderForm({ rooms: ROOMS });
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent(message));
      await userEvent.click(choice('At another address'));
      expect(formError()?.textContent).toBe(stays ? message : '');
    });

    it('keeps "Your changes are saved" when the event goes elsewhere after a refusal in two steps', async () => {
      const event = eventFixture('e1', 'Weekly review', { state: 'draft', has_room: true, meeting_url: null, host: ME });
      update.mockResolvedValue({ ok: true, message: '', data: event });
      setState.mockResolvedValueOnce(refused(FREE));
      renderForm({ rooms: ROOMS, event });
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent('The rooms are not free'));
      await userEvent.click(choice('At another address'));
      expect(formError()?.textContent).toBe('Your changes are saved. The event is not published.');
    });

    it('asks for the place of a published event too', async () => {
      renderForm({ rooms: ROOMS, event: eventFixture('e1', 'Weekly review', { meeting_url: null, place: 'Library', host: ME }) });
      fill('Place', '');
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      expect(await screen.findByText('Write where it takes place.')).toBeVisible();
      expect(update).not.toHaveBeenCalled();
    });

    it.each([
      [undefined],
      [null],
      ['text'],
      [{ free_starts: 'soon' }],
      [{ free_starts: ['no time', 4] }],
      [{ free_from: '2026-11-18T16:30:00Z' }],
    ])('offers no time when the refusal names none: %j', async (metadata) => {
      create.mockResolvedValueOnce(refused(metadata));
      renderForm({ rooms: ROOMS });
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent('The rooms are not free at this time.'));
      expect(screen.queryByText('Choose one of them:')).toBeNull();
    });
  });

  describe('a plan without live rooms (#1910)', () => {
    const NOTICE = { message: 'Live rooms are in the plan Oak. Choose an address or a place, or see the plans.', plan_url: '/tests/plan' };
    const PLANS = 'See the plans (in a new tab)';
    const where = () => screen.getByRole('group', { name: 'Where' });
    const choice = (name: string) => within(where()).getByRole<HTMLInputElement>('radio', { name });
    const here = () => choice('Here, in a live room');
    const links = () => screen.queryAllByRole('link', { name: PLANS });
    const refusal = (changes: { planUrl?: string } = { planUrl: '/tests/plan' }) => ({
      ok: false as const,
      status: 403,
      message: NOTICE.message,
      errors: { has_room: [NOTICE.message] },
      isRule: true as const,
      isOfPlan: true as const,
      ...changes,
    });
    const inARoom = (changes: Record<string, unknown> = {}) =>
      eventFixture('e1', 'Weekly review', { has_room: true, meeting_url: null, host: ME, ...changes });

    it('shows the choice off for a new event, with the words and the way to the plans under it', async () => {
      const { container } = renderForm({ noRooms: NOTICE, permissions: OWNER });

      expect(here()).toBeDisabled();
      expect(here().closest('label')).toHaveClass('has-disabled:text-muted');
      expect(here()).not.toBeChecked();
      expect(here()).toHaveAccessibleDescription(NOTICE.message);
      expect(choice('At another address')).toBeChecked();
      expect(within(where()).getByText(NOTICE.message)).toBeVisible();
      expect(links()).toHaveLength(1);
      expect(links()[0]).toHaveAttribute('href', '/tests/plan');
      // The text stays: the plans open beside it
      expect(links()[0]).toHaveAttribute('target', '_blank');
      expect(screen.queryByText(/This room holds/)).toBeNull();
      expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

      fillTimes();
      await userEvent.click(here());
      expect(here()).not.toBeChecked();
      await userEvent.click(choice('In a place'));
      expect(within(where()).getByText(NOTICE.message)).toBeVisible();
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(create).toHaveBeenCalled());
      expect(create.mock.calls[0]?.[2]).not.toHaveProperty('has_room');
    });

    it('has no such choice and no word for a person who gets no notice', () => {
      renderForm();
      expect(within(where()).getAllByRole('radio')).toHaveLength(2);
      expect(where()).not.toHaveTextContent('live room');
      expect(links()).toEqual([]);
    });

    it('keeps the choice of an event that is in a room, with the notice before the size, and without it elsewhere', async () => {
      const words = { message: 'This community has no live rooms at the moment.' };
      const { container } = renderForm({ rooms: ROOMS, noRooms: words, event: inARoom({ state: 'draft' }) });

      expect(here()).toBeChecked();
      expect(here()).toBeEnabled();
      const size = 'This room holds 12 people: the host and 11 more. An event in it lasts 3 hours and 40 minutes at most.';
      expect(here()).toHaveAccessibleDescription(`${words.message} ${size}`);
      expect(where().textContent).toContain(`${words.message}${size}`);
      expect(links()).toEqual([]);
      const status = screen.getByText(words.message).closest('[role="status"]') as HTMLElement;
      expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

      await userEvent.click(choice('At another address'));
      expect(status).toBeEmptyDOMElement();
      expect(status).toBeInTheDocument();
      expect(here()).toBeEnabled();
      await userEvent.click(here());
      expect(status).toHaveTextContent(words.message);
    });

    it('says after a refused save that nothing is saved, with the way to the plans, and keeps every word', async () => {
      create.mockResolvedValueOnce(refusal());
      renderForm({ rooms: ROOMS, permissions: OWNER });
      fillTimes();
      fill('Limit of places', '5');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      await waitFor(() => expect(formError()?.textContent).toBe(`Not saved. ${NOTICE.message}`));
      expect(screen.getAllByText(NOTICE.message, { exact: false })).toHaveLength(1);
      expect(links()).toHaveLength(1);
      expect(links()[0]).toHaveAttribute('target', '_blank');
      expect(screen.getByRole('button', { name: 'Publish' })).toHaveFocus();
      expect(shared.visit).not.toHaveBeenCalled();
      expect(screen.getByLabelText('Title')).toHaveValue('Weekly review office hour');
      expect(screen.getByLabelText('Start date')).toHaveValue('2026-11-18');
      expect(screen.getByLabelText('Limit of places')).toHaveValue('5');

      // Another place makes the words untrue. The form remembers them for "Here", and the next save goes through
      await userEvent.click(choice('At another address'));
      expect(formError()).toBeEmptyDOMElement();
      expect(links()).toEqual([]);
      expect(where()).not.toHaveTextContent(NOTICE.message);
      await userEvent.click(here());
      expect(where()).toHaveTextContent(NOTICE.message);
      expect(formError()).toBeEmptyDOMElement();
      expect(links()).toHaveLength(1);
      await userEvent.click(choice('At another address'));
      expect(links()).toEqual([]);
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      expect(create.mock.calls[1]?.[2]).not.toHaveProperty('has_room');
    });

    it('says after a refused publication that the changes are saved', async () => {
      const event = inARoom({ state: 'draft' });
      update.mockResolvedValue({ ok: true, message: '', data: event });
      setState.mockResolvedValueOnce(refusal());
      renderForm({ rooms: ROOMS, noRooms: NOTICE, permissions: OWNER, event });
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));

      const saves = 'Your changes are saved. The event is not published.';
      await waitFor(() => expect(formError()?.textContent).toBe(`${NOTICE.message} ${saves}`));
      // One under "Where", and one at the button
      expect(links()).toHaveLength(2);
      await userEvent.click(choice('In a place'));
      expect(formError()?.textContent).toBe(saves);
      expect(links()).toEqual([]);
    });

    it('takes the words away with the link also when the room came from another tab', async () => {
      // The draft had an address here, and somebody put it in a room meanwhile
      const event = eventFixture('e1', 'Weekly review', { state: 'draft', host: ME });
      update.mockResolvedValue({ ok: true, message: '', data: inARoom({ state: 'draft' }) });
      setState.mockResolvedValueOnce(refusal());
      renderForm({ rooms: ROOMS, permissions: OWNER, event });
      fill('Title', 'Another title');
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent(NOTICE.message));
      await userEvent.click(choice('In a place'));
      expect(formError()?.textContent).toBe('Your changes are saved. The event is not published.');
      expect(links()).toEqual([]);
    });

    it('opens the choice when the plan comes back, and closes it when it ends, with the text and the choice of the person', async () => {
      const page = (rooms: EventFormRooms | null, noRooms?: PlanNotice) => (
        <AppDataProvider>
          <AccountTimeZoneProvider value="Europe/Brussels">
            <main>
              <h1 id="event-form-title">New event</h1>
              <EventForm
                community={eventsCommunity}
                space={eventsSpace}
                event={null}
                timeZones={ZONES}
                rooms={rooms}
                noRooms={noRooms}
                permissions={OWNER}
                currentUser={ME}
              />
            </main>
          </AccountTimeZoneProvider>
        </AppDataProvider>
      );
      const { rerender } = render(page(null, NOTICE));
      expect(here()).toBeDisabled();
      rerender(page(ROOMS));
      expect(here()).toBeEnabled();
      expect(here()).not.toBeChecked();
      expect(choice('At another address')).toBeChecked();
      expect(where()).not.toHaveTextContent(NOTICE.message);
      // Nobody changed something: no question before a link
      expect(asksBeforeReload()).toBe(false);

      fill('Title', 'Office hour');
      await userEvent.click(here());
      rerender(page(null, NOTICE));
      expect(here()).toBeChecked();
      expect(here()).toBeDisabled();
      expect(where()).toHaveTextContent(NOTICE.message);
      expect(screen.getByLabelText('Title')).toHaveValue('Office hour');
    });

    it('forgets the words of a refusal at the next answer of the server for the page', async () => {
      create.mockResolvedValueOnce(refusal());
      const { unmount } = renderForm({ rooms: ROOMS, permissions: OWNER });
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(links()).toHaveLength(1));
      await userEvent.click(choice('At another address'));
      await userEvent.click(here());
      expect(where()).toHaveTextContent(NOTICE.message);
      // The rooms are the same as before: only the answer says that it is new
      act(() => shared.answered.forEach((listener) => listener()));
      expect(where()).not.toHaveTextContent(NOTICE.message);
      expect(here()).toBeChecked();
      unmount();
      expect(shared.answered.size).toBe(0);
    });

    it('keeps the chosen room of a host when the rooms go, also without a notice', async () => {
      create.mockResolvedValueOnce(refusal({}));
      const page = (rooms: EventFormRooms | null) => (
        <AppDataProvider>
          <main>
            <h1 id="event-form-title">New event</h1>
            <EventForm
              community={eventsCommunity}
              space={eventsSpace}
              event={null}
              timeZones={ZONES}
              rooms={rooms}
              permissions={HOST}
              currentUser={ME}
            />
          </main>
        </AppDataProvider>
      );
      const { rerender } = render(page(ROOMS));
      expect(here()).toBeChecked();
      rerender(page(null));
      expect(here()).toBeChecked();
      expect(here()).toBeDisabled();
      expect(where()).not.toHaveTextContent(NOTICE.message);
      // The person sees "Here", so the save asks for it, and the words of the refusal go with another choice
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(formError()).toHaveTextContent(NOTICE.message));
      expect(create.mock.calls[0]?.[2]).toMatchObject({ has_room: true, state: 'published' });
      await userEvent.click(choice('At another address'));
      expect(formError()).toBeEmptyDOMElement();
      expect(where()).not.toHaveTextContent(NOTICE.message);
      expect(screen.queryByRole('radio', { name: 'Here, in a live room' })).toBeNull();
    });

    it('asks for the room that the person chose also when the plan ended before the save of an event', async () => {
      update.mockResolvedValueOnce(refusal());
      const event = eventFixture('e1', 'Weekly review', { host: ME, meeting_url: 'https://meet.example.com/x' });
      const page = (rooms: EventFormRooms | null, noRooms?: PlanNotice) => (
        <AppDataProvider>
          <main>
            <h1 id="event-form-title">Edit the event</h1>
            <EventForm
              community={eventsCommunity}
              space={eventsSpace}
              event={event}
              timeZones={ZONES}
              rooms={rooms}
              noRooms={noRooms}
              permissions={OWNER}
              currentUser={ME}
            />
          </main>
        </AppDataProvider>
      );
      const { rerender } = render(page(ROOMS));
      await userEvent.click(here());
      rerender(page(null, NOTICE));
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await waitFor(() => expect(update).toHaveBeenCalledOnce());
      expect(update.mock.calls[0]?.[3]).toEqual({ has_room: true, meeting_url: null });
    });

    it('shows the newer words of the page in the place of the ones of a refusal', async () => {
      const event = inARoom({ state: 'draft' });
      update.mockResolvedValue({ ok: true, message: '', data: event });
      setState.mockResolvedValueOnce(refusal());
      const page = (noRooms?: PlanNotice) => (
        <AppDataProvider>
          <main>
            <h1 id="event-form-title">Edit the event</h1>
            <EventForm
              community={eventsCommunity}
              space={eventsSpace}
              event={event}
              timeZones={ZONES}
              rooms={ROOMS}
              noRooms={noRooms}
              permissions={OWNER}
              currentUser={ME}
            />
          </main>
        </AppDataProvider>
      );
      const { rerender } = render(page());
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(links()).toHaveLength(1));
      await userEvent.click(choice('In a place'));
      await userEvent.click(here());
      expect(where()).toHaveTextContent(NOTICE.message);
      rerender(page({ message: 'Live rooms are in the plan Elm.' }));
      expect(where()).toHaveTextContent('Live rooms are in the plan Elm.');
      expect(where()).not.toHaveTextContent(NOTICE.message);
    });

    it('names the words of the plan for "Here" only', async () => {
      create.mockResolvedValueOnce(refusal());
      renderForm({ rooms: ROOMS, permissions: OWNER });
      fillTimes();
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await waitFor(() => expect(links()).toHaveLength(1));
      await userEvent.click(choice('At another address'));
      expect(here()).not.toHaveAccessibleDescription();
      await userEvent.click(here());
      expect(here()).toHaveAccessibleDescription(expect.stringContaining(NOTICE.message));
      expect(choice('At another address')).not.toHaveAccessibleDescription();
      expect(choice('In a place')).not.toHaveAccessibleDescription();
    });

    it('counts another choice in "Where" as a change of a new event', async () => {
      renderForm({ rooms: ROOMS });
      expect(asksBeforeReload()).toBe(false);
      await userEvent.click(choice('In a place'));
      expect(asksBeforeReload()).toBe(true);
    });

    it.each([null, 12])('gives the places of the room while it is not larger than the ones of today: %s', (own_people) => {
      renderForm({ rooms: { ...ROOMS, own_people }, event: inARoom({ location_visibility: 'going' }) });
      expect(screen.getByLabelText('Limit of places')).toHaveAccessibleDescription(
        'Leave empty for all the places of the room: 11, and one for the host.',
      );
    });

    it('has no way to the plans for a host, and none is left after another refusal', async () => {
      create.mockResolvedValueOnce(refusal({}));
      renderForm({ rooms: ROOMS });
      fillTimes();
      const publish = () => userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await publish();
      await waitFor(() => expect(formError()?.textContent).toBe(`Not saved. ${NOTICE.message}`));
      expect(links()).toEqual([]);

      create.mockResolvedValueOnce(refusal());
      await publish();
      await waitFor(() => expect(links()).toHaveLength(1));
      create.mockResolvedValueOnce({ ok: false, status: 422, message: 'Something else.', errors: {} });
      await publish();
      await waitFor(() => expect(formError()?.textContent).toBe('Something else.'));
      expect(links()).toEqual([]);

      // Nothing is sent for a field that is wrong: no words of the last answer stay beside the ones of this one
      create.mockResolvedValueOnce(refusal());
      await publish();
      await waitFor(() => expect(links()).toHaveLength(1));
      fill('End time', '16:00');
      fill('End date', '2026-11-18');
      await publish();
      await waitFor(() => expect(formError()).toHaveTextContent('Not saved. Some fields need a change'));
      expect(links()).toEqual([]);
      fill('End time', '18:00');
      create.mockResolvedValueOnce(refusal());
      await publish();
      await waitFor(() => expect(links()).toHaveLength(1));
      fill('Title', '');
      await publish();
      await waitFor(() => expect(formError()).toHaveTextContent('Not saved. Some fields need a change'));
      expect(links()).toEqual([]);
    });

    it('says the size of the own room of an event for the members who said Yes, and the one of every room for all members', async () => {
      const event = inARoom({ location_visibility: 'going' });
      renderForm({ rooms: { ...ROOMS, own_people: 30 }, event });
      expect(where()).toHaveTextContent('This room holds 30 people: the host and 29 more.');
      // Another number than the one of the room: a new Yes stops at the size of today
      const limit = screen.getByLabelText('Limit of places');
      expect(limit).toHaveAccessibleDescription('Leave empty: a new Yes is possible while fewer than 11 members said Yes.');
      await userEvent.click(screen.getByRole('radio', { name: 'Every member' }));
      expect(where()).toHaveTextContent('This room holds 12 people: the host and 11 more.');
      expect(limit).toHaveAccessibleDescription('Leave empty: every member can answer Yes. The first 12 people get in.');
      await userEvent.click(screen.getByRole('radio', { name: 'Members who answer Yes' }));
      expect(where()).toHaveTextContent('This room holds 30 people: the host and 29 more.');
    });
  });

  describe('after the event (#1516, design 2.4)', () => {
    const ended = (changes: Record<string, unknown> = {}) =>
      eventFixture('e1', 'Weekly review', {
        host: ME,
        is_past: true,
        starts_at: '2026-11-04T16:00:00.000000Z',
        ends_at: '2026-11-04T17:00:00.000000Z',
        ...changes,
      });
    const group = () => screen.queryByRole('group', { name: 'After the event' });

    it('has the group "After the event" only on a published event that ended, after "A replay will exist" and before "Host"', () => {
      for (const event of [
        null,
        eventFixture('e1', 'Weekly review', { host: ME }),
        ended({ state: 'draft' }),
        ended({ state: 'cancelled' }),
      ]) {
        const { unmount } = renderForm({ event });
        expect(group()).toBeNull();
        unmount();
      }

      renderForm({ event: ended(), permissions: OWNER });
      const fieldset = group() as HTMLElement;
      const replay = screen.getByRole('checkbox', { name: 'A replay will exist' });
      const host = screen.getByRole('combobox', { name: 'Host' });
      expect(replay.compareDocumentPosition(fieldset) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(fieldset.compareDocumentPosition(host) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(fieldset).toHaveAttribute('id', 'event-after');
    });

    it('describes "Notes" with who reads them, and has no field for the replay, which is on the page of the event (#1936)', () => {
      renderForm({ event: ended() });

      expect(screen.queryByLabelText('Replay link')).toBeNull();
      expect(screen.getByLabelText('Notes')).toHaveAccessibleDescription('Everyone who can read the event reads the notes.');
    });

    it('sends only the notes when they changed, and an empty field clears them', async () => {
      update.mockResolvedValue(saved({ is_past: true }));
      renderForm({ event: ended({ notes: 'The slides' }) });

      fill('Notes', '');
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));

      await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', 'e1', { notes: '' }));
    });

    it('shows the error of the server under the notes, with the focus on them (axe)', async () => {
      update.mockResolvedValue({
        ok: false,
        status: 400,
        message: 'The given data was invalid.',
        errors: {
          notes: ['Add the notes once the event is published and over.'],
        },
      });
      const { container } = renderForm({ event: ended() });
      fill('Notes', 'The slides');
      const button = screen.getByRole('button', { name: 'Save changes' });

      await userEvent.click(button);

      const error = await screen.findByText('Add the notes once the event is published and over.');
      expect(error).toHaveAttribute('role', 'alert');
      expect(error).toHaveAttribute('id', 'event-notes-error');
      await waitFor(() => expect(screen.getByLabelText('Notes')).toHaveFocus());
      expect(shared.visit).not.toHaveBeenCalled();
      const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });
  });

  describe('accessibility (design 11.6)', () => {
    const rules = { 'color-contrast': { enabled: false }, region: { enabled: false } };

    it('has no automated violation with the three fields of the answers: a limit under the Yes answers, and a wrong limit (axe)', async () => {
      answersList.mockResolvedValue(yesAnswers(12));
      const { container } = renderForm({
        event: eventFixture('e1', 'Weekly review', { host: ME, capacity: 10, replay_expected: true, location_visibility: 'going' }),
        permissions: OWNER,
      });
      await waitFor(() => expect(capacityStatus()).toHaveTextContent('Nobody is removed.'));

      expect((await axe.run(container, { rules })).violations.map((violation) => violation.id)).toEqual([]);

      fill('Limit of places', '0');
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
      await screen.findByText('Use a whole number from 1 to 5000, or leave the field empty');

      expect((await axe.run(container, { rules })).violations.map((violation) => violation.id)).toEqual([]);
    });

    it('has no automated violation for a new event, for a moderator (axe)', async () => {
      const { container } = renderForm({ permissions: MODERATOR });
      fillTimes('2026-11-18', '23:00', '01:00');

      const results = await axe.run(container, { rules });

      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('has no automated violation with its errors and the question about the clocks (axe)', async () => {
      const { container } = renderForm();
      fill('Start date', '2027-10-31');
      fill('Start time', '02:30');
      await userEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await screen.findByText('Choose an end time');

      const results = await axe.run(container, { rules });

      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });

    it('has no automated violation for a published event with a cover (axe)', async () => {
      const cover = {
        cuid: 'up0',
        url: '/uploads/old.webp',
        mime_type: 'image/webp',
        width: 1600,
        height: 900,
        size_bytes: 1000,
        alt: 'x',
      };
      const { container } = renderForm({
        event: eventFixture('e1', 'Weekly review', { cover, cover_alt: 'An old picture', host: ME }),
        permissions: OWNER,
      });

      const results = await axe.run(container, { rules });

      expect(results.violations.map((violation) => violation.id)).toEqual([]);
    });
  });
});

describe('who reads the description (#1581)', () => {
  it('is under the label of the description, also in a form that says the plan has no live rooms', () => {
    const noRooms = { message: 'Live rooms are in the plan Oak.', plan_url: '/tests/plan' };
    renderForm({ noRooms, space: { ...eventsSpace, visibility: 'public' } });
    const words = 'Once published, anyone on the internet can read this, with your name.';
    const field = screen.getByRole('textbox', { name: 'Description' });
    expect(field).toHaveAccessibleDescription(words);
    expect(screen.getByText('Description', { selector: 'label' }).nextElementSibling).toHaveTextContent(words);
    expect(screen.getAllByText(words)).toHaveLength(1);
    expect(screen.getByText(noRooms.message)).toBeInTheDocument();
  });

  const described = () => expect(screen.getByRole('textbox', { name: 'Description' }));
  const open = { ...eventsSpace, visibility: 'public' } as Space;

  it('is a promise for a new event and for a draft, and a fact once it is published', () => {
    const { unmount } = renderForm();
    described().toHaveAccessibleDescription('Once published, every member of Tests can read this.');
    unmount();
    const draft = renderForm({ event: eventFixture('e1', 'Office hour', { state: 'draft', host: ME }) });
    described().toHaveAccessibleDescription('Once published, every member of Tests can read this.');
    draft.unmount();
    renderForm({ event: eventFixture('e1', 'Office hour', { host: ME }) });
    described().toHaveAccessibleDescription('Every member of Tests can read this.');
  });

  it('follows the space and the community', () => {
    const { rerender } = renderForm();
    rerender(formOf({ community: { ...eventsCommunity, join_policy: 'open' } as Community }));
    described().toHaveAccessibleDescription('Once published, every member of Tests can read this, and anyone can join.');
    rerender(formOf({ space: open }));
    described().toHaveAccessibleDescription('Once published, anyone on the internet can read this, with your name.');
  });

  it('comes after the error of the field', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.events, 'create');
    create.mockResolvedValue({ ok: false, status: 422, message: 'Refused', errors: { body: ['Write less.'] } });
    renderForm();
    fillTimes();
    await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
    await waitFor(() => described().toHaveAccessibleDescription('Write less. Once published, every member of Tests can read this.'));
    create.mockRestore();
  });

  it('is a fact as soon as the server published a draft, before the page of the event comes', async () => {
    const events = knowiiApiClient.communities.events;
    const calls = [
      vi.spyOn(events, 'update').mockResolvedValue(saved({ state: 'draft', host: ME })),
      vi.spyOn(events, 'setState').mockResolvedValue(saved({ host: ME })),
    ];
    renderForm({ event: eventFixture('e1', 'Office hour', { state: 'draft', host: ME }) });
    described().toHaveAccessibleDescription(/^Once published/);
    await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
    await waitFor(() => described().toHaveAccessibleDescription('Every member of Tests can read this.'));
    calls.forEach((call) => call.mockRestore());
  });

  it('follows the host that the person chooses', async () => {
    const search = vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, message: '', data: [GRACE] });
    renderForm({ space: open, permissions: OWNER });
    await userEvent.click(screen.getByRole('button', { name: 'Remove Ada Lovelace' }));
    // Nobody is chosen: the page would show no name
    described().toHaveAccessibleDescription('Once published, anyone on the internet can read this.');
    await userEvent.type(screen.getByRole('combobox', { name: 'Host' }), 'gra');
    await userEvent.click(await screen.findByRole('option', { name: /Grace Hopper/ }));
    described().toHaveAccessibleDescription('Once published, anyone on the internet can read this.');
    search.mockRestore();
  });

  it('names the person only where the page shows their name: it shows the host', () => {
    const { unmount } = renderForm({ space: open });
    described().toHaveAccessibleDescription('Once published, anyone on the internet can read this, with your name.');
    unmount();
    renderForm({ space: open, permissions: OWNER, event: eventFixture('e1', 'Office hour', { host: GRACE }) });
    described().toHaveAccessibleDescription('Anyone on the internet can read this.');
  });
});
