import type { MockInstance } from 'vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { AccessGroup, ApiResult, Onboarding, Space, SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { NewMembersSetting } from './NewMembersSetting';

type BeforeListener = (event: { detail: { visit: unknown }; preventDefault: () => void }) => void;
const inertia = vi.hoisted(() => ({ listeners: [] as unknown[] }));

vi.mock('@inertiajs/react', () => ({
  router: {
    on: (_type: string, callback: unknown) => {
      inertia.listeners.push(callback);
      return () => {
        inertia.listeners = inertia.listeners.filter((listener) => listener !== callback);
      };
    },
    visit: vi.fn(),
  },
}));

// jsdom has no scrolling: the focus helper scrolls the element that gets the focus into view
Element.prototype.scrollIntoView = () => undefined;

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };
const FED = 'An entitlement rule feeds this group: new members do not get it from here.';
const WARNING = 'Some new members cannot read this space. They land on the community home.';
const LATER = 'A group that a rule gives comes after the join, within seconds when the member linked their account, else during the night.';
const HINT =
  'Where a new member lands after joining, unless they joined from a page that they can now read. A member who cannot read this space lands on the community home.';

const now = new Date();
const group = (cuid: string, name: string, changes: Partial<AccessGroup> = {}): AccessGroup => ({
  cuid,
  name,
  description: '',
  entitlement_keys: [],
  space_groups: [],
  for_new_members: false,
  created_at: '',
  ...changes,
});
const space = (cuid: string, name: string, spaceGroup: string, changes: Partial<Space> = {}): Space => ({
  cuid,
  name,
  slug: cuid,
  description: '',
  emoji: '',
  type: 'discussion',
  visibility: 'members',
  posting_policy: 'members',
  position: 0,
  space_group_cuid: spaceGroup,
  access_groups: [],
  created_at: now,
  updated_at: now,
  ...changes,
});

const free = group('g1', 'Free tier', { for_new_members: true });
const courses = group('g2', 'Course members', { space_groups: [{ cuid: 'sg2', name: 'Courses' }] });
const paid = group('g3', 'Paid members', { entitlement_keys: ['example.paid'] });

const spaceGroups: SpaceGroup[] = [
  {
    cuid: 'sg1',
    name: 'Start here',
    position: 0,
    created_at: now,
    updated_at: now,
    spaces: [
      space('s1', 'Welcome', 'sg1'),
      space('s2', 'Shop', 'sg1', { type: 'link', url: 'https://shop.example.com' }),
      space('s3', 'Free lounge', 'sg1', { visibility: 'groups', access_groups: [{ cuid: 'g1', name: 'Free tier' }] }),
      space('s4', 'Paid lounge', 'sg1', { visibility: 'groups', access_groups: [{ cuid: 'g3', name: 'Paid members' }] }),
    ],
  },
  {
    cuid: 'sg2',
    name: 'Courses',
    position: 1,
    created_at: now,
    updated_at: now,
    spaces: [space('s5', 'Welcome', 'sg2', { visibility: 'groups' })],
  },
];

const settingOf = (groups: AccessGroup[], landing: string | null): Onboarding => {
  const found = spaceGroups.flatMap((spaceGroup) => spaceGroup.spaces ?? []).find((item) => item.cuid === landing);
  return {
    access_groups: groups.map(({ cuid, name }) => ({ cuid, name, fed_by_rule: false })),
    landing_space: found ? { cuid: found.cuid, name: found.name, slug: found.slug, type: found.type, visibility: found.visibility } : null,
  };
};
const ok = <T,>(data: T): ApiResult<T> => ({ ok: true, message: '', data });
const refused = (errors: Record<string, string[]>, message = 'The request is invalid', status = 400): ApiResult<never> => ({
  ok: false,
  status,
  message,
  errors,
});

let get: MockInstance<typeof knowiiApiClient.communities.onboarding.get>;
let update: MockInstance<typeof knowiiApiClient.communities.onboarding.update>;
let list: MockInstance<typeof knowiiApiClient.communities.accessGroups.list>;

beforeEach(() => {
  get = vi.spyOn(knowiiApiClient.communities.onboarding, 'get').mockResolvedValue(ok(settingOf([free], 's1')));
  update = vi.spyOn(knowiiApiClient.communities.onboarding, 'update');
  list = vi.spyOn(knowiiApiClient.communities.accessGroups, 'list').mockResolvedValue(ok([courses, free, paid]));
});

afterEach(() => {
  vi.restoreAllMocks();
  inertia.listeners = [];
});

function ui(props: { refreshKey?: number; onSaved?: () => void; onOutdated?: () => void; spaceGroups?: SpaceGroup[] } = {}) {
  return (
    <AppDataProvider>
      <main>
        <h1>Settings</h1>
        <NewMembersSetting communityCuid="c1" spaceGroups={spaceGroups} {...props} />
      </main>
    </AppDataProvider>
  );
}

async function renderSetting(props: Parameters<typeof ui>[0] = {}) {
  const view = render(ui(props));
  await screen.findByRole('form', { name: 'New members' });
  return view;
}

const box = (name: string) => screen.getByRole('checkbox', { name });
const select = () => screen.getByRole('button', { name: 'Landing space' });
// While it is busy, the spinner of the button says "Loading" before its name
const save = () => screen.getByRole('button', { name: /^(Loading ?)?Save$/ });
const choose = async (name: string) => {
  await userEvent.click(select());
  await userEvent.click(await screen.findByRole('option', { name }));
};
const expectNoViolation = async () => expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

/**
 * A promise that the test settles: a request that runs
 */
function pending<T>() {
  let settle: (value: T) => void = () => undefined;
  const promise = new Promise<T>((resolve) => (settle = resolve));
  return { promise, settle };
}

describe('the setting "New members" (#1398, design 6.1)', () => {
  describe('what it shows', () => {
    it('the stored setting: the marked groups, the landing space, and the words of the design', async () => {
      await renderSetting();

      expect(screen.getByRole('region', { name: 'New members' })).toBeInTheDocument();
      expect(
        screen.getByText('What every person who joins gets, from now on. It never changes the members who are already here.'),
      ).toBeInTheDocument();
      expect(screen.getByRole('group', { name: 'Access groups for every new member' })).toHaveAccessibleDescription(
        'Whatever the way in: an invitation, an invite link or a join by themselves.',
      );
      expect(box('Free tier')).toBeChecked();
      expect(box('Course members')).not.toBeChecked();
      expect(select()).toHaveTextContent('Welcome (Start here)');
      expect(select()).toHaveAccessibleDescription(HINT);
      expect(screen.queryByText(WARNING)).toBeNull();
      // Nothing changed: the page does not ask before it is left
      expect(inertia.listeners).toHaveLength(0);
      await expectNoViolation();
    });

    it('a group that a rule feeds: a disabled checkbox, never checked, with the reason', async () => {
      // Also when an answer still holds the mark
      get.mockResolvedValue(ok(settingOf([free, paid], null)));
      await renderSetting();

      expect(box('Paid members')).toBeDisabled();
      expect(box('Paid members')).not.toBeChecked();
      expect(box('Paid members')).toHaveAccessibleDescription(FED);
      expect(box('Free tier')).not.toHaveAccessibleDescription();
    });

    it('the community home first, then the spaces in the order of the navigation with their space group, without the link spaces', async () => {
      get.mockResolvedValue(ok(settingOf([], null)));
      await renderSetting();

      expect(select()).toHaveTextContent('The community home');
      await userEvent.click(select());
      expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual([
        'The community home',
        'Welcome (Start here)',
        'Free lounge (Start here)',
        'Paid lounge (Start here)',
        'Welcome (Courses)',
      ]);
      await expectNoViolation();
    });

    it('no group: the sentence and a link to the section of the access groups', async () => {
      get.mockResolvedValue(ok(settingOf([], null)));
      list.mockResolvedValue(ok([]));
      await renderSetting();

      expect(screen.getByText(/No access group yet\./)).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'Access groups' })).toHaveAttribute('href', '#access-groups-title');
      expect(screen.queryByRole('checkbox')).toBeNull();
      await expectNoViolation();
    });

    it('while it loads: a status, and no form', async () => {
      get.mockReturnValue(new Promise(() => undefined));
      render(ui());

      expect(screen.getByRole('status')).toHaveTextContent('Loading the setting of new members');
      expect(screen.queryByRole('form')).toBeNull();
      await expectNoViolation();
    });

    it.each(['the setting', 'the access groups'])(
      'when %s does not load: the message and "Try again", and no form that could replace the setting',
      async (which) => {
        const failure = refused({}, 'We could not load it. Try again.', 500);
        if (which === 'the setting') {
          get.mockResolvedValueOnce(failure);
        } else {
          list.mockResolvedValueOnce(failure);
        }
        render(ui());

        expect(await screen.findByRole('alert')).toHaveTextContent(/^The setting for new members did not load\.$/);
        // Once: the button says it
        expect(screen.getAllByText(/Try again/)).toHaveLength(1);
        expect(screen.queryByRole('form')).toBeNull();
        await expectNoViolation();

        await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
        expect(await screen.findByRole('form', { name: 'New members' })).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
        // The button is gone: the title of the section has the focus
        await waitFor(() => expect(screen.getByText('New members')).toHaveFocus());
      },
    );
  });

  describe('the warning about the landing space', () => {
    it('no checked group opens the space: the warning, tied to the select, in a status', async () => {
      get.mockResolvedValue(ok(settingOf([], null)));
      await renderSetting();

      await choose('Free lounge (Start here)');

      expect(screen.getByText(WARNING).closest('[role="status"]')).not.toBeNull();
      expect(select()).toHaveAccessibleDescription(`${HINT} ${WARNING}`);
      expect(screen.queryByText(LATER)).toBeNull();
      await expectNoViolation();

      // The group that opens it is checked: no warning
      await userEvent.click(box('Free tier'));
      expect(screen.queryByText(WARNING)).toBeNull();
    });

    it('a group that opens the space group of the space counts', async () => {
      await renderSetting();

      await choose('Welcome (Courses)');
      expect(screen.getByText(WARNING)).toBeInTheDocument();
      await userEvent.click(box('Course members'));
      expect(screen.queryByText(WARNING)).toBeNull();
    });

    it('a group that a rule feeds opens the space: the warning also says when that group comes', async () => {
      await renderSetting();

      await choose('Paid lounge (Start here)');
      expect(select()).toHaveAccessibleDescription(`${HINT} ${WARNING} ${LATER}`);
      await expectNoViolation();
    });

    it('a space for the members, and the community home, give no warning', async () => {
      get.mockResolvedValue(ok(settingOf([], 's3')));
      await renderSetting();
      expect(screen.getByText(WARNING)).toBeInTheDocument();

      await choose('Welcome (Start here)');
      expect(screen.queryByText(WARNING)).toBeNull();
      await choose('The community home');
      expect(screen.queryByText(WARNING)).toBeNull();
    });
  });

  describe('the save', () => {
    it('sends the checked groups and the space in one request, stays busy with the focus, then says "Saved"', async () => {
      const request = pending<ApiResult<Onboarding>>();
      update.mockReturnValue(request.promise);
      const onSaved = vi.fn();
      await renderSetting({ onSaved });

      await userEvent.click(box('Course members'));
      await choose('Free lounge (Start here)');
      await userEvent.click(save());

      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1', 'g2'], landing_space: 's3' }));
      expect(save()).toHaveAttribute('aria-busy', 'true');
      expect(save()).toHaveFocus();
      // A second press while it is busy sends nothing
      await userEvent.click(save());
      expect(update).toHaveBeenCalledTimes(1);

      await act(async () => request.settle(ok(settingOf([courses, free], 's3'))));

      expect(await screen.findByText('Saved')).toBeInTheDocument();
      expect(save()).toHaveFocus();
      expect(onSaved).toHaveBeenCalledTimes(1);
      expect(box('Course members')).toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(inertia.listeners).toHaveLength(0);
      await expectNoViolation();

      // A new change is not saved: the status goes
      await userEvent.click(box('Course members'));
      expect(screen.queryByText('Saved')).toBeNull();
    });

    it('a change made while the save runs stays on the screen, is not "Saved", and the page still asks', async () => {
      const request = pending<ApiResult<Onboarding>>();
      update.mockReturnValueOnce(request.promise);
      await renderSetting({ onSaved: vi.fn() });
      await choose('Free lounge (Start here)');
      await userEvent.click(save());
      expect(screen.getByText('Saving')).toBeInTheDocument();

      await userEvent.click(box('Course members'));
      // The save still runs
      expect(screen.getByText('Saving')).toBeInTheDocument();
      await act(async () => request.settle(ok(settingOf([free], 's3'))));

      await waitFor(() => expect(save()).not.toHaveAttribute('aria-busy', 'true'));
      expect(box('Course members')).toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(screen.queryByText('Saved')).toBeNull();
      expect(screen.queryByText('Saving')).toBeNull();
      expect(inertia.listeners).toHaveLength(1);

      update.mockResolvedValueOnce(ok(settingOf([courses, free], 's3')));
      await userEvent.click(save());
      expect(update).toHaveBeenLastCalledWith('c1', expect.objectContaining({ access_groups: ['g1', 'g2'], landing_space: 's3' }));
      expect(await screen.findByText('Saved')).toBeInTheDocument();
    });

    it('sends null for the community home, and never a group that a rule feeds', async () => {
      get.mockResolvedValue(ok(settingOf([free, paid], 's1')));
      update.mockResolvedValue(ok(settingOf([free], null)));
      await renderSetting();

      await choose('The community home');
      await userEvent.click(save());

      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1'], landing_space: null }));
    });

    it('sends the setting that the page read last, with null for the community home', async () => {
      update.mockResolvedValueOnce(ok(settingOf([courses, free], null))).mockResolvedValueOnce(ok(settingOf([courses], null)));
      await renderSetting({ onSaved: vi.fn() });
      await userEvent.click(box('Course members'));
      await choose('The community home');
      await userEvent.click(save());
      expect(update).toHaveBeenLastCalledWith('c1', {
        access_groups: ['g1', 'g2'],
        landing_space: null,
        expected: { access_groups: ['g1'], landing_space: 's1' },
      });
      expect(await screen.findByText('Saved')).toBeInTheDocument();

      // The answer of a save is a setting that the page read
      await userEvent.click(box('Free tier'));
      await userEvent.click(save());
      expect(update).toHaveBeenLastCalledWith('c1', {
        access_groups: ['g2'],
        landing_space: null,
        expected: { access_groups: ['g1', 'g2'], landing_space: null },
      });
    });

    it('another admin saved first: takes their changes, keeps the ones made here, and asks to save again', async () => {
      const team = group('g5', 'Team');
      list.mockResolvedValue(ok([courses, free, paid, team]));
      const now = settingOf([courses], 's3');
      update.mockResolvedValueOnce({ ok: false, status: 409, message: 'Another person changed this setting', errors: {}, current: now });
      const onSaved = vi.fn();
      await renderSetting({ onSaved });
      // Here: "Team" comes. Elsewhere: "Free tier" goes, "Course members" comes, and another landing space
      await userEvent.click(box('Team'));
      get.mockResolvedValue(ok(now));
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).toHaveTextContent(
        'Someone else changed this setting in the meantime. You now see their changes, and what you changed yourself is still here. Check the setting, then save again.',
      );
      // The landing space was not changed here: there is no choice to replace
      expect(screen.getByRole('alert')).not.toHaveTextContent('They chose');
      expect(box('Team')).toBeChecked();
      expect(box('Course members')).toBeChecked();
      expect(box('Free tier')).not.toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(save()).toHaveFocus();
      expect(screen.queryByText('Saved')).toBeNull();
      expect(onSaved).not.toHaveBeenCalled();
      expect(inertia.listeners).toHaveLength(1);
      await expectNoViolation();

      // The next save names the setting of now
      update.mockResolvedValueOnce(ok(settingOf([courses, team], 's3')));
      await userEvent.click(save());
      expect(update).toHaveBeenLastCalledWith('c1', {
        access_groups: ['g2', 'g5'],
        landing_space: 's3',
        expected: { access_groups: ['g2'], landing_space: 's3' },
      });
      expect(await screen.findByText('Saved')).toBeInTheDocument();
      expect(screen.queryByRole('alert')).toBeNull();
    });

    it('another admin saved first: a landing space chosen here stays, and the groups follow', async () => {
      const now = settingOf([courses, free], null);
      update.mockResolvedValueOnce({ ok: false, status: 409, message: 'Another person changed this setting', errors: {}, current: now });
      await renderSetting();
      await choose('Free lounge (Start here)');
      // The answer itself holds the setting of now: the form does not wait for another load
      get.mockReturnValue(new Promise(() => undefined));
      await userEvent.click(save());

      await screen.findByRole('alert');
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(box('Course members')).toBeChecked();
    });

    it('only the groups changed elsewhere: the message names no landing space', async () => {
      update.mockResolvedValueOnce({ ok: false, status: 409, message: 'No', errors: {}, current: settingOf([courses], 's1') });
      await renderSetting();
      await choose('Free lounge (Start here)');
      get.mockReturnValue(new Promise(() => undefined));
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).not.toHaveTextContent('They chose');
      expect(select()).toHaveTextContent('Free lounge (Start here)');
    });

    it('both people changed the landing space: the message names the choice of the other one', async () => {
      update.mockResolvedValueOnce({ ok: false, status: 409, message: 'No', errors: {}, current: settingOf([free], 's3') });
      await renderSetting();
      await choose('Welcome (Courses)');
      get.mockReturnValue(new Promise(() => undefined));
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).toHaveTextContent(
        /then save again\. They chose "Free lounge" as the landing space\. Your choice replaces it when you save\.$/,
      );
      expect(select()).toHaveTextContent('Welcome (Courses)');
    });

    it('a stored landing space that the page does not know: the spaces load again after the 409, and the next save works', async () => {
      const lobby = space('s9', 'Lobby', 'sg1');
      const now: Onboarding = {
        access_groups: [{ cuid: 'g1', name: 'Free tier', fed_by_rule: false }],
        landing_space: { cuid: 's9', name: 'Lobby', slug: 's9', type: 'discussion', visibility: 'members' },
      };
      get.mockResolvedValue(ok(now));
      update.mockResolvedValueOnce({ ok: false, status: 409, message: 'No', errors: {}, current: now });
      const onOutdated = vi.fn();
      const view = await renderSetting({ onOutdated });
      await userEvent.click(box('Course members'));
      expect(onOutdated).not.toHaveBeenCalled();
      await userEvent.click(save());
      await screen.findByRole('alert');
      expect(onOutdated).toHaveBeenCalledTimes(1);

      view.rerender(
        ui({ onOutdated, spaceGroups: spaceGroups.map((item) => (item.cuid === 'sg1' ? { ...item, spaces: [lobby] } : item)) }),
      );
      expect(select()).toHaveTextContent('Lobby (Start here)');
      update.mockResolvedValueOnce(ok(now));
      await userEvent.click(save());
      expect(update).toHaveBeenLastCalledWith('c1', {
        access_groups: ['g1', 'g2'],
        landing_space: 's9',
        expected: { access_groups: ['g1'], landing_space: 's9' },
      });
    });

    it('shows a refused group next to its checkbox as an alert, with the focus on it, and keeps the other choices', async () => {
      const message = 'A group that an entitlement rule feeds cannot go to every new member';
      // The rules are off on this instance: the answer does not say that the group has one
      const hidden = group('g3', 'Paid members');
      delete hidden.entitlement_keys;
      list.mockResolvedValue(ok([courses, free, hidden]));
      update.mockResolvedValue(refused({ 'access_groups.2': [message] }));
      const onSaved = vi.fn();
      await renderSetting({ onSaved });

      await userEvent.click(box('Paid members'));
      await userEvent.click(box('Course members'));
      await choose('Free lounge (Start here)');
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).toHaveTextContent(message);
      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1', 'g2', 'g3'], landing_space: 's3' }));
      expect(box('Paid members')).toHaveAccessibleDescription(message);
      expect(box('Paid members')).toBeInvalid();
      expect(box('Course members')).toBeValid();
      // The page reads the groups again after a refusal: the choices stay
      await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
      expect(box('Paid members')).toBeChecked();
      expect(box('Course members')).toBeChecked();
      expect(box('Free tier')).toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      await waitFor(() => expect(box('Paid members')).toHaveFocus());
      expect(screen.queryByText('Saved')).toBeNull();
      expect(onSaved).not.toHaveBeenCalled();
      expect(inertia.listeners).toHaveLength(1);
      await expectNoViolation();

      // A change of the groups takes the message away
      await userEvent.click(box('Paid members'));
      expect(screen.queryByRole('alert')).toBeNull();
    });

    it('a refused group that is gone: the reason stays under the list', async () => {
      update.mockResolvedValue(refused({ 'access_groups.1': ['No access group of the community matches'] }));
      await renderSetting();
      await userEvent.click(box('Course members'));
      list.mockResolvedValue(ok([free, paid]));

      await userEvent.click(save());

      await waitFor(() => expect(screen.queryByRole('checkbox', { name: 'Course members' })).toBeNull());
      expect(screen.getByRole('alert')).toHaveTextContent('No access group of the community matches');
      expect(box('Free tier')).toBeChecked();
      await waitFor(() => expect(box('Free tier')).toHaveFocus());
    });

    it('shows a refusal of the whole list under the groups, tied to them', async () => {
      update.mockResolvedValue(refused({ access_groups: ['The list is too long'] }));
      await renderSetting();
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).toHaveTextContent('The list is too long');
      expect(screen.getByRole('group', { name: 'Access groups for every new member' })).toHaveAccessibleDescription(
        'Whatever the way in: an invitation, an invite link or a join by themselves. The list is too long',
      );
      // The first group that a person can choose
      await waitFor(() => expect(screen.getAllByRole('checkbox').find((one) => !(one as HTMLInputElement).disabled)).toHaveFocus());
    });

    it('the refusal of a space goes when another space is chosen', async () => {
      update.mockResolvedValue(refused({ landing_space: ['No space of the community matches'] }));
      await renderSetting();
      await userEvent.click(save());
      await screen.findByRole('alert');

      await choose('Free lounge (Start here)');

      expect(screen.queryByRole('alert')).toBeNull();
      expect(select()).toBeValid();
    });

    it('shows a refused space under the select, and an error of the whole request under the button', async () => {
      update.mockResolvedValueOnce(refused({ landing_space: ['No space of the community matches'] }));
      await renderSetting();
      await choose('Free lounge (Start here)');
      await userEvent.click(save());

      expect(await screen.findByRole('alert')).toHaveTextContent('No space of the community matches');
      expect(select()).toBeInvalid();
      expect(select()).toHaveAccessibleDescription(`No space of the community matches ${HINT}`);
      await waitFor(() => expect(select()).toHaveFocus());
      await expectNoViolation();

      update.mockResolvedValueOnce(refused({}, 'Failed to save the setting of new members.', 500));
      await userEvent.click(save());
      await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Failed to save the setting of new members.'));
      expect(select()).toBeValid();
      expect(save()).toHaveFocus();
    });
  });

  describe('the changes that are not saved', () => {
    it('asks before the page is left, and not when the change is undone', async () => {
      await renderSetting();

      await userEvent.click(box('Course members'));
      await userEvent.click(box('Free tier'));
      expect(inertia.listeners).toHaveLength(1);

      const preventDefault = vi.fn();
      const visit = { url: new URL('/community/atlas', window.location.origin), only: [], except: [] };
      act(() => (inertia.listeners[0] as BeforeListener)({ detail: { visit }, preventDefault }));
      expect(preventDefault).toHaveBeenCalled();
      const dialog = await screen.findByRole('dialog', { name: 'Discard your changes?' });
      await userEvent.click(within(dialog).getByRole('button', { name: 'Keep editing' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      expect(box('Course members')).toBeChecked();

      // The same choice as the stored one, in another order of clicks
      await userEvent.click(box('Free tier'));
      await userEvent.click(box('Course members'));
      expect(inertia.listeners).toHaveLength(0);
    });
  });

  describe('a change elsewhere', () => {
    it('a form without changes follows the server', async () => {
      const view = await renderSetting({ refreshKey: 0 });

      get.mockResolvedValue(ok(settingOf([courses], 's3')));
      view.rerender(ui({ refreshKey: 1 }));

      await waitFor(() => expect(box('Course members')).toBeChecked());
      expect(box('Free tier')).not.toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(inertia.listeners).toHaveLength(0);
    });

    it('a changed field keeps its changes, the other one follows: a save of the space keeps the marks of another admin', async () => {
      update.mockResolvedValue(ok(settingOf([courses, free], 's3')));
      const view = await renderSetting({ refreshKey: 0 });
      await choose('Free lounge (Start here)');

      get.mockResolvedValue(ok(settingOf([courses, free], 's1')));
      view.rerender(ui({ refreshKey: 1 }));
      await waitFor(() => expect(box('Course members')).toBeChecked());
      expect(select()).toHaveTextContent('Free lounge (Start here)');
      expect(inertia.listeners).toHaveLength(1);

      await userEvent.click(save());
      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1', 'g2'], landing_space: 's3' }));
    });

    it('each box follows the server unless it was changed here, and the save sends the merged list', async () => {
      const alumni = group('g4', 'Alumni', { for_new_members: true });
      const team = group('g5', 'Team');
      list.mockResolvedValue(ok([alumni, courses, free, paid, team]));
      get.mockResolvedValue(ok(settingOf([alumni, free], 's1')));
      update.mockResolvedValue(ok(settingOf([courses, team], 's1')));
      const view = await renderSetting({ refreshKey: 0 });
      // Here: "Free tier" goes, "Team" comes. Elsewhere: "Alumni" goes, "Course members" comes
      await userEvent.click(box('Free tier'));
      await userEvent.click(box('Team'));
      get.mockResolvedValue(ok(settingOf([courses, free], 's1')));
      view.rerender(ui({ refreshKey: 1 }));

      await waitFor(() => expect(box('Course members')).toBeChecked());
      expect(box('Alumni')).not.toBeChecked();
      expect(box('Free tier')).not.toBeChecked();
      expect(box('Team')).toBeChecked();
      await userEvent.click(save());
      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g2', 'g5'], landing_space: 's1' }));
    });

    it('a changed box keeps its change, and the landing space of another admin comes in', async () => {
      const view = await renderSetting({ refreshKey: 0 });
      await userEvent.click(box('Course members'));

      get.mockResolvedValue(ok(settingOf([free], 's3')));
      view.rerender(ui({ refreshKey: 1 }));

      await waitFor(() => expect(select()).toHaveTextContent('Free lounge (Start here)'));
      expect(box('Course members')).toBeChecked();
    });

    it('the answer of an older load does not replace a newer one', async () => {
      update.mockResolvedValue(refused({}, 'Failed to save the setting of new members.', 500));
      const view = await renderSetting({ refreshKey: 0 });
      const older = pending<ApiResult<Onboarding>>();
      get.mockReturnValueOnce(older.promise);
      // The refusal starts a load, and a change elsewhere the next one
      await userEvent.click(save());
      await waitFor(() => expect(get).toHaveBeenCalledTimes(2));
      get.mockResolvedValue(ok(settingOf([courses], 's3')));
      view.rerender(ui({ refreshKey: 1 }));
      await waitFor(() => expect(box('Course members')).toBeChecked());

      await act(async () => older.settle(ok(settingOf([free], 's1'))));

      expect(box('Course members')).toBeChecked();
      expect(box('Free tier')).not.toBeChecked();
      expect(select()).toHaveTextContent('Free lounge (Start here)');
    });

    it('a space that was chosen here and then deleted: the choice goes back to the stored space', async () => {
      update.mockResolvedValue(ok(settingOf([free], 's1')));
      const view = await renderSetting();
      await choose('Welcome (Courses)');

      view.rerender(ui({ spaceGroups: spaceGroups.slice(0, 1) }));

      await waitFor(() => expect(select()).toHaveTextContent('Welcome (Start here)'));
      expect(inertia.listeners).toHaveLength(0);
      await userEvent.click(save());
      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1'], landing_space: 's1' }));
    });

    it('a checked group that gets a rule, or that is deleted, leaves the choice', async () => {
      get.mockResolvedValue(ok(settingOf([], null)));
      const extra = group('g4', 'Alumni');
      list.mockResolvedValue(ok([extra, courses, free, paid]));
      update.mockResolvedValue(ok(settingOf([free], null)));
      const view = await renderSetting({ refreshKey: 0 });
      await userEvent.click(box('Alumni'));
      await userEvent.click(box('Course members'));
      await userEvent.click(box('Free tier'));

      list.mockResolvedValue(ok([{ ...courses, entitlement_keys: ['example.course'] }, free, paid]));
      view.rerender(ui({ refreshKey: 1 }));

      await waitFor(() => expect(box('Course members')).toBeDisabled());
      expect(box('Course members')).not.toBeChecked();
      expect(screen.queryByRole('checkbox', { name: 'Alumni' })).toBeNull();
      expect(box('Free tier')).toBeChecked();
      await userEvent.click(save());
      expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1'], landing_space: null }));
    });

    it('a load that runs during a save does not change the form', async () => {
      const request = pending<ApiResult<Onboarding>>();
      update.mockReturnValue(request.promise);
      const onSaved = vi.fn();
      const view = await renderSetting({ refreshKey: 0, onSaved });
      await userEvent.click(box('Course members'));
      await userEvent.click(save());

      // The load answers with the setting of before the save, while the save runs
      await act(async () => view.rerender(ui({ refreshKey: 1, onSaved })));
      await waitFor(() => expect(get).toHaveBeenCalledTimes(2));
      expect(save()).toHaveAttribute('aria-busy', 'true');
      await act(async () => request.settle(ok(settingOf([courses, free], 's1'))));

      expect(await screen.findByText('Saved')).toBeInTheDocument();
      expect(box('Course members')).toBeChecked();
      expect(inertia.listeners).toHaveLength(0);
    });

    it('a landing space that is deleted gives the community home, as on the server', async () => {
      update.mockResolvedValue(ok(settingOf([free], null)));
      const view = await renderSetting();

      view.rerender(ui({ spaceGroups: spaceGroups.slice(1) }));

      expect(select()).toHaveTextContent('The community home');
      await userEvent.click(save());
      expect(update).toHaveBeenCalledWith('c1', {
        access_groups: ['g1'],
        landing_space: null,
        expected: { access_groups: ['g1'], landing_space: null },
      });
    });

    it('a load that fails later keeps the form', async () => {
      const view = await renderSetting({ refreshKey: 0 });
      await userEvent.click(box('Course members'));

      get.mockResolvedValue(refused({}, 'Failed to load.', 500));
      await act(async () => view.rerender(ui({ refreshKey: 1 })));

      await waitFor(() => expect(get).toHaveBeenCalledTimes(2));
      expect(box('Course members')).toBeChecked();
      expect(screen.queryByText('Failed to load.')).toBeNull();
    });
  });

  it('works with the keyboard alone', async () => {
    update.mockResolvedValue(ok(settingOf([courses, free], 's3')));
    await renderSetting();

    await userEvent.tab();
    expect(box('Course members')).toHaveFocus();
    await userEvent.keyboard(' ');
    expect(box('Course members')).toBeChecked();
    await userEvent.tab();
    expect(box('Free tier')).toHaveFocus();
    // The disabled checkbox is not a stop
    await userEvent.tab();
    expect(select()).toHaveFocus();
    await userEvent.keyboard(' ');
    await screen.findByRole('listbox');
    await userEvent.keyboard('{ArrowDown}');
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(select()).toHaveTextContent('Free lounge (Start here)'));
    await waitFor(() => expect(select()).toHaveFocus());
    await userEvent.tab();
    expect(save()).toHaveFocus();
    await userEvent.keyboard('{Enter}');

    expect(update).toHaveBeenCalledWith('c1', expect.objectContaining({ access_groups: ['g1', 'g2'], landing_space: 's3' }));
    expect(await screen.findByText('Saved')).toBeInTheDocument();
    expect(save()).toHaveFocus();
  });
});
