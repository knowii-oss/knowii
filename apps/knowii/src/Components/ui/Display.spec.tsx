import { describe, expect, it, vi, afterEach } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import { AppDataProvider, DEFAULT_TOAST_LIFE, useAppData } from '@knowii/common';
import type { ToastMessage } from '@knowii/common';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';
import { Avatar, getInitials } from './Avatar';
import { Breadcrumb } from './Breadcrumb';
import { Card, CardBody, CardHeader } from './Card';
import { Collapsible } from './Collapsible';
import { Spinner } from './Spinner';
import { Stepper } from './Stepper';
import { Toaster } from './Toaster';

describe('Breadcrumb', () => {
  it('links the parents and marks the last item as the current page', () => {
    render(
      <Breadcrumb
        items={[{ label: 'Home', href: '/dashboard' }, { label: 'My community', href: '/communities/mine' }, { label: 'Settings' }]}
      />,
    );
    const nav = screen.getByRole('navigation', { name: 'Breadcrumb' });
    expect(within(nav).getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/dashboard');
    expect(within(nav).getByRole('link', { name: 'My community' })).toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: 'Settings' })).not.toBeInTheDocument();
    expect(within(nav).getByText('Settings').closest('[aria-current]')).toHaveAttribute('aria-current', 'page');
  });

  const path = [
    { label: 'Home', href: '/dashboard' },
    { label: 'My community', href: '/communities/mine' },
    { label: 'General', href: '/communities/mine/general' },
    { label: 'A post' },
  ];
  const isCollapsed = (label: string) => screen.getByText(label).closest('li')?.hasAttribute('data-collapsed');

  it('keeps the parent and the open page on phones, and shows the full path on demand (#909, #1873)', async () => {
    render(<Breadcrumb items={path} />);
    const nav = screen.getByRole('navigation', { name: 'Breadcrumb' });
    expect(['Home', 'My community', 'General', 'A post'].map(isCollapsed)).toEqual([true, true, false, false]);
    // The button takes the place of what it shows: first on the screen and first for the keyboard
    const button = within(nav).getByRole('button', { name: 'Show the full path' });
    expect(within(nav).getAllByRole('listitem')[0]).toContainElement(button);
    // On a phone only, with a target of 44 px, on a path of one line
    expect(button.closest('li')).toHaveClass('md:hidden');
    expect(button).toHaveClass('size-11');
    expect(within(nav).getByRole('list')).toHaveClass('max-md:flex-nowrap');

    await userEvent.click(button);

    expect(['Home', 'My community', 'General', 'A post'].map(isCollapsed)).toEqual([false, false, false, false]);
    expect(within(nav).queryByRole('button', { name: 'Show the full path' })).toBeNull();
    expect(within(nav).getByRole('link', { name: 'Home' })).toHaveFocus();
    // The full path takes the lines that it needs
    expect(within(nav).getByRole('list')).not.toHaveClass('max-md:flex-nowrap');
  });

  it('is one line again on the next page, and stays open when the same page loads again (#1873)', async () => {
    const { rerender } = render(<Breadcrumb items={path} />);
    await userEvent.click(screen.getByRole('button', { name: 'Show the full path' }));

    rerender(<Breadcrumb items={path.map((item) => ({ ...item }))} />);
    expect(isCollapsed('Home')).toBe(false);

    rerender(<Breadcrumb items={[...path.slice(0, 3), { label: 'Another post' }]} />);
    expect(screen.getByRole('button', { name: 'Show the full path' })).toBeInTheDocument();
    expect(isCollapsed('Home')).toBe(true);
  });

  it('keeps a path of two items complete', () => {
    render(<Breadcrumb items={[{ label: 'Home', href: '/dashboard' }, { label: 'My community' }]} />);
    expect(screen.queryByRole('button', { name: 'Show the full path' })).toBeNull();
    expect(isCollapsed('Home')).toBe(false);
    // A long name of the community never takes the room of "Home"
    expect(screen.getByText('Home').closest('li')).toHaveClass('max-md:shrink-0');
  });

  it('keeps the open page for screen readers only on phones when the page shows its own title (#1873)', async () => {
    const { rerender } = render(<Breadcrumb items={path} />);
    const current = () => screen.getByText('A post').closest('li');
    expect(current()).not.toHaveClass('max-md:sr-only');

    rerender(<Breadcrumb items={path} titleInContent />);
    expect(current()).toHaveClass('max-md:sr-only');
    expect(screen.getByText('A post').closest('[aria-current]')).toHaveAttribute('aria-current', 'page');

    // The full path is the whole path
    await userEvent.click(screen.getByRole('button', { name: 'Show the full path' }));
    expect(current()).not.toHaveClass('max-md:sr-only');
  });

  describe('whose first step is in the header on phones (#1580)', () => {
    const home = { label: 'Home', href: '/dashboard', wideOnly: true };
    const isHidden = (label: string) => screen.getByText(label).closest('li')?.classList.contains('max-md:hidden');

    it('shows the two steps before the open page, without the button', () => {
      render(<Breadcrumb items={[home, ...path.slice(1)]} titleInContent />);

      expect(['Home', 'My community', 'General'].map(isHidden)).toEqual([true, false, false]);
      // The line ends with a name, not with an arrow
      expect(screen.getByText('General').closest('li')?.querySelector(':scope > svg')).toHaveClass('max-md:hidden');
      expect(screen.queryByRole('button', { name: 'Show the full path' })).toBeNull();
      // A long name before it never takes the room of the parent, which says where the page is
      expect(screen.getByText('General').closest('li')).toHaveClass('max-md:max-w-[60%]', 'max-md:shrink-0');
      expect(screen.getByText('My community').closest('li')).toHaveClass('max-md:min-w-14');
      // From `md` the path is complete: the step is there, and it is not a part that the button shows
      expect(screen.getByRole('link', { name: 'Home' })).toBeInTheDocument();
      expect(isCollapsed('Home')).toBe(false);
    });

    it('keeps the button for a longer path, which gives the focus to the first step that shows', async () => {
      render(<Breadcrumb items={[home, ...path.slice(1, 3), { label: 'A lesson', href: '/lesson' }, path[3]!]} titleInContent />);
      expect(['Home', 'My community', 'General', 'A lesson'].map(isHidden)).toEqual([true, true, true, false]);
      // Alone in the line: it has all the room
      expect(screen.getByText('A lesson').closest('li')).not.toHaveClass('max-md:max-w-[60%]');

      await userEvent.click(screen.getByRole('button', { name: 'Show the full path' }));

      expect(['Home', 'My community', 'General', 'A lesson'].map(isHidden)).toEqual([true, false, false, false]);
      expect(screen.getByRole('link', { name: 'My community' })).toHaveFocus();
    });

    it('has muted arrows, in the path and beside the button: they lead nowhere, and the magenta says what to do (#1602)', () => {
      const { container } = render(<Breadcrumb items={[home, ...path.slice(1, 3), { label: 'A lesson', href: '/lesson' }, path[3]!]} />);

      const arrows = [...container.querySelectorAll('li > svg')];
      // One after each step but the last, and the one of the button
      expect(arrows).toHaveLength(5);
      arrows.forEach((arrow) => expect(arrow).toHaveClass('text-muted'));
      expect(container.innerHTML).not.toMatch(/secondary/);
    });

    it('keeps the name of the open page when no other step shows', () => {
      render(<Breadcrumb items={[home, { label: 'My community' }]} titleInContent />);

      expect(screen.getByText('My community').closest('li')).not.toHaveClass('max-md:sr-only');
    });
  });
});

describe('Avatar', () => {
  it('computes the initials', () => {
    expect(getInitials('Ada Lovelace')).toBe('AL');
    expect(getInitials('  grace  ')).toBe('G');
    expect(getInitials('Jean Paul Sartre')).toBe('JS');
    expect(getInitials(null)).toBe('?');
  });

  // In a live room and beside "Here now", the letters are all that says who it is (#1602)
  it.each([
    ['an emoji', '😀 Bob', '😀B'],
    ['an emoji of several parts', '👩‍👩‍👧 Family', '👩‍👩‍👧F'],
    ['a flag', '🇧🇪 Belgian', '🇧🇪B'],
    ['a letter with a separate accent', 'E\u0301mile Zola', 'E\u0301Z'],
    ['a letter outside the first plane', '𝒜da Love', '𝒜L'],
    ['a sign before the name', '(Ada) "Lovelace"', 'AL'],
    ['only signs', '!!! ...', '!.'],
    ['Arabic', 'محمد علي', 'مع'],
    ['one word in Chinese', '李小龍', '李'],
  ])('computes whole initials for %s', (_, name, initials) => {
    expect(getInitials(name)).toBe(initials);
  });

  it('is decorative', () => {
    const { container } = render(<Avatar name="Ada Lovelace" />);
    expect(container.firstChild).toHaveAttribute('aria-hidden', 'true');
    expect(container).toHaveTextContent('AL');
  });

  // The magenta says what to do and what is new. A person is neither (#1602)
  it('is a neutral disc for each person without a picture, also for one who is not known', () => {
    const { container } = render(
      <>
        <Avatar name="Ada Lovelace" />
        <Avatar name="Grace Hopper" imageUrl="https://example.com/grace.webp" />
        <Avatar name={null} />
      </>,
    );

    expect(container).toHaveTextContent('AL?');
    [...container.children].forEach((disc) => {
      expect(disc).toHaveClass('bg-avatar', 'text-avatar-text');
      expect(disc.className).not.toMatch(/secondary/);
    });
  });

  // A contrast theme of the system takes the fill away: without a border, two letters stand alone
  it('has a border in forced colors', () => {
    const { container } = render(<Avatar name="Ada Lovelace" />);
    expect(container.firstChild).toHaveClass('forced-colors:border');
  });
});

describe('Card', () => {
  it('renders a section with a heading', () => {
    render(
      <Card aria-labelledby="title">
        <CardHeader title={<span id="title">Recent resources</span>} actions={<button type="button">Add</button>} />
        <CardBody>No resources yet.</CardBody>
      </Card>,
    );
    expect(screen.getByRole('heading', { level: 2, name: 'Recent resources' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Recent resources' })).toHaveTextContent('No resources yet.');
  });

  it('keeps its color under the pointer when it is a link, with a layer over it (#1602)', () => {
    render(<Card interactive aria-label="Garden" />);

    const card = screen.getByRole('region', { name: 'Garden' });
    expect(card).toHaveClass('bg-surface', 'hover-layer');
    expect(card.className).not.toMatch(/hover:bg-/);
  });

  it('has a title with a muted icon and nothing in the magenta (#1602)', () => {
    const { container } = render(<CardHeader title="Recent resources" icon={<svg data-testid="icon" />} />);

    expect(screen.getByTestId('icon').parentElement).toHaveClass('text-muted');
    expect(container.innerHTML).not.toMatch(/secondary/);
    // No bar under it: the size and the weight of the title are the sign
    expect(screen.getByRole('heading').parentElement?.children).toHaveLength(1);
  });
});

describe('Collapsible', () => {
  it('opens and closes from its summary', async () => {
    render(
      <Collapsible title="Social links">
        <span>Content</span>
      </Collapsible>,
    );
    const details = screen.getByText('Social links').closest('details');
    expect(details).not.toHaveAttribute('open');
    await userEvent.click(screen.getByText('Social links'));
    expect(details).toHaveAttribute('open');
  });

  it('says when it opens, and not when it closes (#1592)', async () => {
    const onOpen = vi.fn();
    render(
      <Collapsible title="Social links" onOpen={onOpen}>
        <span>Content</span>
      </Collapsible>,
    );
    const details = screen.getByText('Social links').closest('details') as HTMLDetailsElement;
    const toggled = vi.fn();
    details.addEventListener('toggle', toggled);

    await userEvent.click(screen.getByText('Social links'));
    await waitFor(() => expect(toggled).toHaveBeenCalledTimes(1));
    expect(onOpen).toHaveBeenCalledTimes(1);

    await userEvent.click(screen.getByText('Social links'));
    await waitFor(() => expect(toggled).toHaveBeenCalledTimes(2));
    expect(onOpen).toHaveBeenCalledTimes(1);
  });
});

describe('Spinner', () => {
  it('announces its label', () => {
    render(<Spinner label="Creating the community" />);
    expect(screen.getByRole('status')).toHaveTextContent('Creating the community');
  });
});

describe('Stepper', () => {
  it('marks the current step', () => {
    render(<Stepper steps={['Overview', 'Details']} currentStep={1} />);
    const steps = screen.getAllByRole('listitem');
    expect(steps[0]).not.toHaveAttribute('aria-current');
    expect(steps[0]).toHaveTextContent('(completed)');
    expect(steps[1]).toHaveAttribute('aria-current', 'step');
  });
});

describe('Toaster', () => {
  afterEach(() => {
    vi.useRealTimers();
  });

  let showToast: (message: ToastMessage | ToastMessage[]) => void = () => undefined;

  function CaptureShowToast() {
    showToast = useAppData().showToast;
    return null;
  }

  // As in main.tsx: the link of a toast is the Inertia link of the application
  function renderToaster() {
    render(
      <ApplicationToolkitProvider>
        <AppDataProvider>
          <Toaster />
          <CaptureShowToast />
        </AppDataProvider>
      </ApplicationToolkitProvider>,
    );
  }

  it('shows toasts in a live region and dismisses them after their life', () => {
    vi.useFakeTimers();
    renderToaster();

    act(() => showToast({ severity: 'success', summary: 'Community created', detail: 'Welcome', life: 1000 }));

    const region = screen.getByRole('region', { name: 'Status messages' });
    // Both can hold the name of a person: a long one breaks
    expect(within(region).getByText('Community created')).toHaveClass('wrap-anywhere');
    expect(within(region).getByText('Welcome')).toHaveClass('wrap-anywhere');
    expect(region.querySelector('[aria-live="polite"]')).not.toBeNull();

    act(() => vi.advanceTimersByTime(1001));
    expect(screen.queryByText('Community created')).not.toBeInTheDocument();
  });

  it('sits at the bottom on every width, at the right from sm up: it never covers the top bar, its menus or the pop-up of the notifications (#1795)', () => {
    renderToaster();

    act(() => showToast({ severity: 'success', summary: 'Welcome', sticky: true }));

    const region = screen.getByRole('region', { name: 'Status messages' });
    const classes = region.className.split(' ');
    // 1rem from the edge, more on a page that has a field there (#1582)
    expect(classes).toContain('bottom-[var(--toaster-bottom,1rem)]');
    // At the top only where the style sheet says so: over a dialog on a phone (styles.spec.ts)
    expect(classes.filter((name) => /(^|:)top-/.test(name))).toEqual(['top-[var(--toaster-top,auto)]']);
    expect(within(region).getByRole('list').className.split(' ')).toEqual(
      expect.arrayContaining(['items-center', 'sm:[align-items:var(--toaster-align,flex-end)]']),
    );
    // A page that has a field at the right of the window moves them to the left, and makes them narrower (#1582)
    expect(within(region).getByRole('listitem')).toHaveClass('max-w-[var(--toaster-width,28rem)]');
  });

  it('announces errors as alerts and keeps sticky toasts until dismissed', async () => {
    renderToaster();
    act(() => showToast([{ severity: 'error', summary: 'Failed', sticky: true }]));

    // The text moves into the alert once the alert is in the page (#1651)
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Failed'));
    expect(screen.getByRole('alert').closest('li')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Dismiss notification' }));
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('pauses the timer while the pointer is on the toast', () => {
    vi.useFakeTimers();
    renderToaster();
    act(() => showToast({ severity: 'info', summary: 'Hello', life: 1000 }));

    const toast = screen.getByText('Hello').closest('li');
    if (!toast) {
      throw new Error('toast not found');
    }
    act(() => {
      toast.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    });
    act(() => vi.advanceTimersByTime(5000));
    expect(screen.getByText('Hello')).toBeInTheDocument();

    act(() => {
      toast.dispatchEvent(new MouseEvent('mouseout', { bubbles: true }));
    });
    act(() => vi.advanceTimersByTime(1001));
    expect(screen.queryByText('Hello')).not.toBeInTheDocument();
  });

  it('keeps a toast with a link until the user follows it or dismisses it (#1576)', async () => {
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
    vi.useFakeTimers();
    renderToaster();
    act(() => showToast({ severity: 'success', summary: 'Space created', action: { label: 'Open the space', href: '/space/lounge' } }));

    // Far more than the life of a toast: a link needs time to be reached with the keyboard (WCAG 2.2.1)
    act(() => vi.advanceTimersByTime(DEFAULT_TOAST_LIFE * 20));
    vi.useRealTimers();
    const region = screen.getByRole('region', { name: 'Status messages' });
    const link = within(region).getByRole('link', { name: 'Open the space' });
    expect(link).toHaveAttribute('href', '/space/lounge');

    await userEvent.click(link);
    expect(visit).toHaveBeenCalledOnce();
    expect(within(region).queryByText('Space created')).not.toBeInTheDocument();
    visit.mockRestore();
  });

  it('gives the focus back to the page when a toast that holds it is dismissed', async () => {
    render(
      <AppDataProvider>
        <Toaster />
        <CaptureShowToast />
        <button type="button">Add a space</button>
      </AppDataProvider>,
    );
    act(() => showToast({ severity: 'success', summary: 'Space created', action: { label: 'Open the space', href: '/space/lounge' } }));

    const trigger = screen.getByRole('button', { name: 'Add a space' });
    trigger.focus();
    // Shift+Tab from the page reaches the toast: the toaster is before the page
    await userEvent.tab({ shift: true });
    expect(screen.getByRole('button', { name: 'Dismiss notification' })).toHaveFocus();

    await userEvent.keyboard('{Enter}');
    expect(screen.queryByText('Space created')).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });
});
