import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { LockScreenForm, WayIn } from '@knowii/common';
import { lockScreenFormSchema } from '@knowii/common';
import { WaysInFields } from './WaysInFields';

// jsdom has no scrolling: the focus helper scrolls the focused field into view
Element.prototype.scrollIntoView = () => undefined;

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

const wayIn = (name: string): WayIn => ({ name, text: `About ${name}`, url: `https://example.com/${name.toLowerCase()}` });

/**
 * The ways in in a form of their own, with the values of the form shown as text for the checks
 */
function Harness({ waysIn }: { waysIn: WayIn[] }) {
  const form = useForm<LockScreenForm>({
    resolver: zodResolver(lockScreenFormSchema),
    defaultValues: { show_locked: false, title: '', body: '', image_upload_cuid: null, image_alt: '', ways_in: waysIn },
  });
  return (
    <main>
      <form>
        <WaysInFields form={form} />
      </form>
    </main>
  );
}

const group = (number: number) => screen.getByRole('group', { name: `Way in ${number}` });
const nameOf = (number: number) => within(group(number)).getByRole('textbox', { name: 'Name' });
const names = () => screen.getAllByRole('textbox', { name: 'Name' }).map((field) => (field as HTMLInputElement).value);

describe('the ways in of the lock screen editor (#1421, design 6.4 point 3, 6.5 point 3)', () => {
  it('no way in yet: the sentence of the design, and "Add a way in" puts the focus on the name of the new one', async () => {
    const { container } = render(<Harness waysIn={[]} />);

    expect(screen.getByText('No way in yet')).toBeInTheDocument();
    expect(screen.getByText('Without one, the lock screen tells members to ask the team.')).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);

    await userEvent.click(screen.getByRole('button', { name: 'Add a way in' }));

    await waitFor(() => expect(nameOf(1)).toHaveFocus());
    expect(screen.queryByText(/No way in yet/)).toBeNull();
  });

  it('gives each way in a name, a short text and a link with the hint of the design, and counters on the text fields', async () => {
    const { container } = render(<Harness waysIn={[wayIn('Course')]} />);

    const item = group(1);
    expect(within(item).getByRole('textbox', { name: 'Short text' })).toHaveValue('About Course');
    const link = within(item).getByRole('textbox', { name: 'Link' });
    expect(link).toHaveAccessibleDescription(
      'Any address that starts with http:// or https://. If it is an invite link of this community, a member who opens it joins what the link gives.',
    );
    expect(nameOf(1)).toHaveAccessibleDescription('6 of 80 characters.');
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('goes through each way in with Tab: its fields, then its moves and "Remove", then "Add a way in"', async () => {
    render(<Harness waysIn={[wayIn('One'), wayIn('Two')]} />);

    nameOf(1).focus();
    const order: string[] = [];
    for (let step = 0; step < 13; step++) {
      const active = document.activeElement as HTMLElement;
      order.push(active.getAttribute('aria-label') ?? (active as HTMLInputElement).labels?.[0]?.textContent ?? active.textContent ?? '');
      await userEvent.tab();
    }

    expect(order).toEqual([
      'Name',
      'Short text',
      'Link',
      'Move way in 1 up',
      'Move way in 1 down',
      'Remove way in 1',
      'Name',
      'Short text',
      'Link',
      'Move way in 2 up',
      'Move way in 2 down',
      'Remove way in 2',
      'Add a way in',
    ]);
  });

  it('moves a way in with the keyboard, and the focus follows the moved way in', async () => {
    render(<Harness waysIn={[wayIn('One'), wayIn('Two'), wayIn('Three')]} />);

    screen.getByRole('button', { name: 'Move way in 1 down' }).focus();
    // A node that React moves can lose the focus in a browser, and jsdom keeps it. The editor must give it back itself:
    // the calls of focus() made once the list shows the new order, without the one that React makes in its commit
    const original = HTMLElement.prototype.focus;
    const focusedAfterMove: HTMLElement[] = [];
    const focus = vi.spyOn(HTMLElement.prototype, 'focus').mockImplementation(function (this: HTMLElement, options?: FocusOptions) {
      if (names()[0] === 'Two' && !(new Error().stack ?? '').includes('flushMutationEffects')) {
        focusedAfterMove.push(this);
      }
      original.call(this, options);
    });
    await userEvent.keyboard('{Enter}');

    expect(names()).toEqual(['Two', 'One', 'Three']);
    await waitFor(() => expect(focusedAfterMove).toContain(screen.getByRole('button', { name: 'Move way in 2 down' })));
    focus.mockRestore();
    // The moved way in is now the second one: its "Move down" keeps the focus, so Enter moves it again
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move way in 2 down' })).toHaveFocus());
    await userEvent.keyboard('{Enter}');
    expect(names()).toEqual(['Two', 'Three', 'One']);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move way in 3 down' })).toHaveFocus());

    screen.getByRole('button', { name: 'Move way in 3 up' }).focus();
    await userEvent.keyboard(' ');
    expect(names()).toEqual(['Two', 'One', 'Three']);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Move way in 2 up' })).toHaveFocus());
  });

  it('keeps the move buttons in the tab order at the ends of the list, where they do nothing', async () => {
    render(<Harness waysIn={[wayIn('One'), wayIn('Two')]} />);

    const up = screen.getByRole('button', { name: 'Move way in 1 up' });
    const down = screen.getByRole('button', { name: 'Move way in 2 down' });
    expect(up).toHaveAttribute('aria-disabled', 'true');
    expect(up).not.toBeDisabled();
    expect(down).toHaveAttribute('aria-disabled', 'true');

    up.focus();
    await userEvent.keyboard('{Enter}');
    expect(names()).toEqual(['One', 'Two']);
    expect(up).toHaveFocus();
  });

  it('"Remove" puts the focus on the name of the way in that takes its place, else on "Add a way in"', async () => {
    render(<Harness waysIn={[wayIn('One'), wayIn('Two')]} />);

    await userEvent.click(screen.getByRole('button', { name: 'Remove way in 1' }));
    expect(names()).toEqual(['Two']);
    await waitFor(() => expect(nameOf(1)).toHaveFocus());

    await userEvent.click(screen.getByRole('button', { name: 'Remove way in 1' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Add a way in' })).toHaveFocus());
    expect(screen.getByText(/No way in yet/)).toBeInTheDocument();
  });

  it('at five ways in, "Add a way in" stays in the page, aria-disabled, with the reason as text', async () => {
    const { container } = render(<Harness waysIn={['A', 'B', 'C', 'D', 'E'].map(wayIn)} />);

    const add = screen.getByRole('button', { name: 'Add a way in' });
    expect(add).toHaveAttribute('aria-disabled', 'true');
    expect(add).not.toBeDisabled();
    expect(add).toHaveAccessibleDescription('You can add 5 ways in at most. Remove one to add another.');
    add.focus();
    await userEvent.keyboard('{Enter}');
    expect(names()).toHaveLength(5);
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('gives every button 44 px on small screens', () => {
    render(<Harness waysIn={[wayIn('One')]} />);

    for (const name of ['Move way in 1 up', 'Move way in 1 down', 'Remove way in 1']) {
      expect(screen.getByRole('button', { name })).toHaveClass('size-11', 'md:size-10');
    }
    expect(screen.getByRole('button', { name: 'Add a way in' })).toHaveClass('h-11', 'md:h-10');
  });

  it('is a plain ordered list of groups: no role added on the list', () => {
    const { container } = render(<Harness waysIn={[wayIn('One')]} />);

    const list = container.querySelector('ol');
    expect(list).not.toBeNull();
    expect(list).not.toHaveAttribute('role');
  });
});
