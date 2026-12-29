import { beforeAll, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ClosedGates } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { eventFixture, eventsCommunity, eventsRoute, eventsSpace } from '@/test-utils/events';
import EventFormPage from './Form';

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
  Head: () => null,
  router: { visit: vi.fn(), on: vi.fn(() => () => undefined) },
  usePage: () => ({
    props: { auth: { user: { cuid: 'me', name: 'Ada Lovelace', username: 'ada', avatar_url: null, time_zone: 'Europe/Brussels' } } },
    url: '/',
  }),
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: eventsRoute, writable: true });
});

const props = {
  community: eventsCommunity,
  space: eventsSpace,
  spaceGroups: [],
  timeZones: ['UTC', 'Europe/Brussels'],
  rooms: { max_people: 8, longest_minutes: 40, own_people: null },
  // The owner or an admin: the field "Host" is theirs (ADR 0053 point 5)
  permissions: { canNotifyNow: false, canManageAllEvents: true, canChooseHost: true },
};

describe('the page of the form of an event (#1514, design 6.3)', () => {
  it('is "New event" without an event, with the reader as the host, and names the form after its title', () => {
    render(
      <AppDataProvider>
        <EventFormPage {...props} event={null} />
      </AppDataProvider>,
    );

    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(screen.getByRole('heading', { level: 1, name: 'New event' })).toBeInTheDocument();
    expect(screen.getByRole('form', { name: 'New event' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Remove Ada Lovelace' })).toBeInTheDocument();
    expect(screen.getByLabelText('Title')).toHaveValue('');
    // The size of a room comes from the server (#1933)
    expect(screen.getByText('This room holds 8 people: the host and 7 more. An event in it lasts 40 minutes at most.')).toBeInTheDocument();
  });

  it('is "Edit the event" with an event, filled with its values and its host', () => {
    const event = eventFixture('e1', 'Weekly review', {
      body: 'Bring questions',
      host: { cuid: 'u2', name: 'Grace Hopper', username: 'grace', avatar_url: null },
    });
    render(
      <AppDataProvider>
        <EventFormPage {...props} event={event} />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'Edit the event' })).toBeInTheDocument();
    expect(screen.getByLabelText('Title')).toHaveValue('Weekly review');
    expect(screen.getByLabelText('Meeting address')).toHaveValue('https://meet.example.com/abc');
    expect(screen.getByRole('button', { name: 'Remove Grace Hopper' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeInTheDocument();
  });

  it('gives the form what the plan of the community does not give (#1910)', () => {
    const message = 'Live rooms are in the plan Oak.';
    const page = (closed_gates?: ClosedGates) => (
      <AppDataProvider>
        <EventFormPage {...props} rooms={null} event={null} {...(closed_gates === undefined ? {} : { closed_gates })} />
      </AppDataProvider>
    );
    const { rerender } = render(page({ rooms: { message } }));
    expect(screen.getByText(message)).toBeInTheDocument();
    expect(screen.getByRole('radio', { name: 'Here, in a live room' })).toBeDisabled();
    for (const nothing of [null, undefined, {}]) {
      rerender(page(nothing));
      expect(screen.queryByText(message)).toBeNull();
      expect(screen.queryByRole('radio', { name: 'Here, in a live room' })).toBeNull();
    }
  });

  it('keeps the text when the plan ends and comes back while the form is open (#1910)', () => {
    const page = (rooms: typeof props.rooms | null, closed_gates: ClosedGates) => (
      <AppDataProvider>
        <EventFormPage {...props} rooms={rooms} event={null} closed_gates={closed_gates} />
      </AppDataProvider>
    );
    const { rerender } = render(page(props.rooms, null));
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Office hour' } });
    rerender(page(null, { rooms: { message: 'Live rooms are in the plan Oak.' } }));
    expect(screen.getByLabelText('Title')).toHaveValue('Office hour');
    rerender(page(props.rooms, null));
    expect(screen.getByLabelText('Title')).toHaveValue('Office hour');
  });

  it('has no field "Host" for a member: they host the event that they create', () => {
    render(
      <AppDataProvider>
        <EventFormPage {...props} permissions={{ canNotifyNow: false, canManageAllEvents: false, canChooseHost: false }} event={null} />
      </AppDataProvider>,
    );

    expect(screen.queryByRole('combobox', { name: 'Host' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Remove Ada Lovelace' })).toBeNull();
  });
});
