import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useState } from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { AccessGroup } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { PROGRAM_COMMUNITY } from '@/test-utils/programs';
import { DoorFields } from './DoorFields';
import type { DoorDraft } from './program-door';

vi.mock('@inertiajs/react', () => ({ Link: (props: React.ComponentProps<'a'>) => <a {...props} /> }));
vi.stubGlobal('route', (name: string) => `/${name}`);

const list = vi.spyOn(knowiiApiClient.communities.accessGroups, 'list');
const groupOf = (cuid: string, name: string, members_count: number) => ({ cuid, name, members_count }) as AccessGroup;
const answer = (...data: AccessGroup[]) => ({ ok: true as const, message: '', data });
const FAILED = { ok: false as const, status: 500, message: 'No', errors: {} };
const GOLD = { cuid: 'g2', name: 'Gold' };

const changed = vi.fn();
function Fields({ groups = [], who = 'groups' }: Partial<DoorDraft>) {
  const [door, setDoor] = useState<DoorDraft>({ who, groups, wayInName: '', wayInUrl: '' });
  return (
    <DoorFields
      id="p"
      community={PROGRAM_COMMUNITY}
      door={door}
      errors={{}}
      onChange={(changes) => {
        changed(changes);
        setDoor((was) => ({ ...was, ...changes }));
      }}
    />
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  list.mockResolvedValue(answer(groupOf('g1', 'Editors', 1), groupOf('g2', 'Gold', 38)));
});

describe('DoorFields', () => {
  it('reads the access groups when the program is for groups only', async () => {
    render(<Fields who="members" />);
    expect(list).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('radio', { name: 'Only the people of these access groups' }));
    expect(changed).toHaveBeenCalledWith({ who: 'groups' });
    expect(await screen.findByRole('checkbox', { name: 'Editors 1 member' })).not.toBeChecked();
    expect(screen.getByRole('checkbox', { name: 'Gold 38 members' })).not.toBeChecked();
  });

  it('adds and takes out a group', async () => {
    render(<Fields groups={[GOLD]} />);
    await userEvent.click(await screen.findByRole('checkbox', { name: /Editors/ }));
    expect(changed).toHaveBeenLastCalledWith({ groups: [GOLD, { cuid: 'g1', name: 'Editors' }] });
    await userEvent.click(screen.getByRole('checkbox', { name: /Gold/ }));
    expect(changed).toHaveBeenLastCalledWith({ groups: [{ cuid: 'g1', name: 'Editors' }] });
  });

  it('says where the groups are made when the community has none', async () => {
    list.mockResolvedValue(answer());
    render(<Fields />);
    expect(await screen.findByText('No access groups yet')).toBeInTheDocument();
    expect(screen.getByText('The owner and the admins create them in the settings of the community.')).toBeInTheDocument();
    // A moderator writes a program and cannot create a group: no link that leads to nothing (#1589)
    expect(screen.queryByRole('link')).toBeNull();
    // The check of the program and a new try of the list give the focus to it
    expect(screen.getByRole('group', { name: 'Access groups' })).toHaveAttribute('id', 'p-groups');
  });

  it('never says that there is no group when the list did not load, and keeps the chosen ones', async () => {
    list.mockResolvedValueOnce(FAILED);
    render(<Fields groups={[GOLD]} />);
    expect(await screen.findByText('The access groups did not load.')).toBeInTheDocument();
    expect(screen.queryByText('No access groups yet')).toBeNull();
    const gold = screen.getByRole('checkbox', { name: 'Gold' });
    expect(gold).toBeChecked();
    // It can come back
    await userEvent.click(gold);
    expect(gold).not.toBeChecked();
    await userEvent.click(gold);
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('checkbox', { name: /Editors/ })).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'Gold 38 members' })).toBeChecked();
    await waitFor(() => expect(screen.queryByText('The access groups did not load.')).toBeNull());
  });

  it('says that a chosen group was deleted meanwhile, so the person can take it out', async () => {
    list.mockResolvedValue(answer(groupOf('g1', 'Editors', 1)));
    render(<Fields groups={[GOLD]} />);
    // Not known before the list is there
    expect(screen.getByRole('checkbox', { name: 'Gold' })).toBeChecked();
    expect(await screen.findByRole('checkbox', { name: 'Editors 1 member' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('checkbox', { name: 'Gold deleted' }));
    expect(changed).toHaveBeenLastCalledWith({ groups: [] });
  });

  it('never says "deleted" of a group that came after the list, with the version of another person', async () => {
    list.mockResolvedValue(answer(groupOf('g1', 'Editors', 1)));
    const fields = (...groups: DoorDraft['groups']) => (
      <DoorFields
        id="p"
        community={PROGRAM_COMMUNITY}
        door={{ who: 'groups', groups, wayInName: '', wayInUrl: '' }}
        errors={{}}
        onChange={changed}
      />
    );
    const { rerender } = render(fields());
    await screen.findByRole('checkbox', { name: 'Editors 1 member' });
    rerender(fields(GOLD));
    expect(screen.getByRole('checkbox', { name: 'Gold' })).toBeChecked();
  });
});
