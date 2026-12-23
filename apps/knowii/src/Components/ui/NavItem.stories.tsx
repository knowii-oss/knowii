import type { MouseEvent } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, userEvent, within } from 'storybook/test';
import { FaArrowRightFromBracket, FaArrowUpRightFromSquare, FaEnvelope, FaHouse, FaUser } from 'react-icons/fa6';
import { Avatar } from './Avatar';
import { CountBadge } from './CountBadge';
import { DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses } from './DropdownMenu';
import { NavItem } from './NavItem';

// Outside the application, there is no page to visit: a click on a link stops the visit. After the handlers of the entry:
// Headless UI skips them once the default action is prevented
function stopVisit(event: MouseEvent): void {
  if (event.target instanceof Element && event.target.closest('a')) {
    event.preventDefault();
  }
}

/**
 * One entry of a navigation: an icon, words, and what follows them (a count, a dot, a mark). The main menu, the space
 * navigation, "Messages" and the user menu use it, so the open page looks the same everywhere. For the views of one page,
 * use `LinkTabs`; for the path to the page, a `Breadcrumb`.
 *
 * Put it in a list, a `nav` or a `DropdownMenuItem`. `className` changes the size of the row, never the look of the open
 * entry.
 *
 * Accessibility: a link. The entry of the open page (`current`) has `aria-current="page"`, a fill and a bold text: the
 * marker is never a color alone, and the bold text stays in forced colors. The icon is hidden from screen readers. Each
 * entry is 44 px high on a small screen. An entry that opens a page outside (`external`) says it in its words.
 */
const meta = {
  component: NavItem,
  render: (args) => (
    <div onClick={stopVisit} className="max-w-60">
      <NavItem {...args} />
    </div>
  ),
  args: {
    href: '/communities/atlas-garden/messages',
    children: 'Messages',
    icon: <FaEnvelope />,
  },
} satisfies Meta<typeof NavItem>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Messages' });
    await expect(link).toHaveAttribute('href', '/communities/atlas-garden/messages');
    await expect(link).not.toHaveAttribute('aria-current');
    await expect(link).not.toHaveClass('font-bold');
    await expect(within(link).getByText('Messages')).not.toHaveClass('forced-colors:underline');
    await expect(link).toHaveClass('min-h-11');
    // The visible focus
    await expect(link).toHaveClass('focus-visible:outline-2', 'focus-visible:outline-offset-2', 'focus-visible:outline-primary');
    await expect(link.querySelector('svg')?.parentElement).toHaveAttribute('aria-hidden', 'true');
    await userEvent.tab();
    await expect(link).toHaveFocus();
  },
};

/**
 * The page of the entry is open
 */
export const Current: Story = {
  args: { current: true },
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Messages', current: 'page' });
    await expect(link).toHaveClass('bg-overlay/15', 'font-bold', 'text-primary');
    // The mark of the open page in forced colors, where the fill is lost
    await expect(within(link).getByText('Messages')).toHaveClass('forced-colors:underline');
  },
};

/**
 * A place that gives the row another size and weight: the open entry keeps its look
 */
export const CurrentInALargerRow: Story = {
  args: { current: true, className: 'px-4 py-3 text-base font-medium' },
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Messages' });
    await expect(link).toHaveClass('px-4', 'py-3', 'text-base', 'bg-overlay/15', 'font-bold');
    await expect(link).not.toHaveClass('font-medium', 'px-2', 'text-sm');
  },
};

export const WithACount: Story = {
  args: { end: <CountBadge count={3} label="unread" /> },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('link', { name: /^Messages\s*3 unread$/ })).toBeInTheDocument();
  },
};

/**
 * Without an icon to show, the place stays empty: the words of the list stay in one column
 */
export const WithAnEmptyIcon: Story = {
  args: { icon: '' },
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Messages' });
    await expect(link.firstElementChild).toBeEmptyDOMElement();
    await expect(link.firstElementChild).toHaveClass('w-5');
  },
};

/**
 * Long words are cut: the row stays one line, and what follows the words stays in view
 */
export const LongWords: Story = {
  args: {
    children: 'Questions and answers about the garden on the balcony',
    icon: '🌱',
    end: <CountBadge count={12} label="unread" />,
    current: true,
  },
};

/**
 * A page outside the application: a new tab, without the address of the page that is open
 */
export const External: Story = {
  args: {
    href: 'https://example.com/',
    external: true,
    icon: '🔗',
    children: (
      <>
        Seed shop <span className="sr-only">(opens a page outside Knowii in a new tab)</span>
      </>
    ),
    end: <FaArrowUpRightFromSquare aria-hidden="true" className="size-3 shrink-0 text-muted" />,
  },
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Seed shop (opens a page outside Knowii in a new tab)' });
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(link).toHaveAttribute('rel', 'noopener noreferrer');
  },
};

/**
 * A navigation: a list of entries, one of them open. Tab goes from entry to entry
 */
export const InANavigation: Story = {
  render: () => (
    <nav aria-label="Main menu" onClick={stopVisit} className="max-w-60">
      <ul className="flex flex-col gap-0.5">
        <li>
          <NavItem href="/dashboard" icon={<FaHouse />} current>
            Dashboard
          </NavItem>
        </li>
        <li>
          <NavItem href="/messages" icon={<FaEnvelope />}>
            Messages
          </NavItem>
        </li>
      </ul>
    </nav>
  ),
  play: async ({ canvasElement }) => {
    const nav = within(canvasElement).getByRole('navigation', { name: 'Main menu' });
    await expect(nav.querySelectorAll('[aria-current="page"]')).toHaveLength(1);
    await userEvent.tab();
    await expect(within(nav).getByRole('link', { name: 'Dashboard' })).toHaveFocus();
    await userEvent.tab();
    await expect(within(nav).getByRole('link', { name: 'Messages' })).toHaveFocus();
  },
};

/**
 * In a menu, inside a `DropdownMenuItem`: the entry gets the role of a menu entry, the arrows move to it, and the open
 * page keeps its look. "Log out" sends a request, so it is a button.
 */
export const InAMenu: Story = {
  parameters: { docs: { story: { inline: false, iframeHeight: '240px' } } },
  render: () => (
    <div onClick={stopVisit} className="flex justify-end">
      <DropdownMenu label="Account menu" trigger={<Avatar name="Rose Gardener" />}>
        <DropdownMenuItem>
          <NavItem href="/user/profile" icon={<FaUser />} className={dropdownMenuItemClasses} current>
            Edit profile
          </NavItem>
        </DropdownMenuItem>
        <DropdownMenuItem>
          <NavItem href="/logout" method="post" as="button" icon={<FaArrowRightFromBracket />} className={dropdownMenuItemClasses}>
            Log out
          </NavItem>
        </DropdownMenuItem>
      </DropdownMenu>
    </div>
  ),
  play: async ({ canvasElement }) => {
    await userEvent.tab();
    await userEvent.keyboard('{Enter}');
    const body = within(canvasElement.ownerDocument.body);
    const profile = await body.findByRole('menuitem', { name: 'Edit profile' });
    await expect(profile).toHaveAttribute('aria-current', 'page');
    // Under the cursor of the menu, the open entry has a stronger fill, and an outline in forced colors, which show no fill
    await expect(profile).toHaveClass('bg-overlay/15', 'font-bold', 'data-focus:bg-overlay/20', 'forced-colors:data-focus:outline-2');
    await expect(profile).toHaveAttribute('data-focus');
    await userEvent.keyboard('{ArrowDown}');
    const logOut = body.getByRole('menuitem', { name: 'Log out' });
    await expect(logOut).toHaveAttribute('data-focus');
    await expect(logOut.tagName).toBe('BUTTON');
    await expect(profile).not.toHaveAttribute('data-focus');
  },
};
