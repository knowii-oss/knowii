import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, userEvent, within } from 'storybook/test';
import { Avatar } from './Avatar';
import { Dot } from './Dot';

/**
 * A small round mark next to an item: `online` for a member who is here now. Put it in a flex row
 * (`className="shrink-0"`), or in the corner of a `relative` box (`className="absolute right-0 bottom-0"`).
 *
 * Never a control, and never the only sign of a state: a color and a shape do not reach every person. Not a count
 * (`CountBadge`), not new content (`NewDot`) and not a state in words (`Badge`).
 *
 * Accessibility: the round shape is always hidden from screen readers. With `label`, the text sits next to it for
 * screen readers only and becomes a part of the name of the link around it. Without `label` the dot is decoration:
 * the item must then say the same thing in words elsewhere (the heading "Online now" of a list).
 */
const meta = {
  component: Dot,
  args: {
    tone: 'online',
  },
} satisfies Meta<typeof Dot>;

export default meta;
type Story = StoryObj<typeof meta>;

/**
 * The `online` tone alone: decoration, with nothing for a screen reader
 */
export const Online: Story = {
  play: async ({ canvasElement }) => {
    const dot = canvasElement.querySelector('span');
    await expect(dot).toHaveAttribute('aria-hidden', 'true');
    await expect(dot).toBeEmptyDOMElement();
    // The shape in forced colors, where the fill is lost
    await expect(dot).toHaveClass('forced-colors:border-5', 'forced-colors:border-current');
    // Nothing else is in the page: no text, no role, and the keyboard does not stop on it
    await expect(canvasElement).toHaveTextContent(/^$/);
    await expect(canvasElement.querySelectorAll('[role], [tabindex], [aria-label]')).toHaveLength(0);
    await userEvent.tab();
    await expect(canvasElement.ownerDocument.body).toHaveFocus();
  },
};

/**
 * In the row of a link, with its text for screen readers: the text is a part of the name of the link
 */
export const OnlineWithLabelInALink: Story = {
  args: { label: ', online now', className: 'shrink-0' },
  render: (args) => (
    <a
      href="#rose"
      className="flex max-w-xs items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
    >
      <span className="min-w-0 grow truncate">Rose Gardener</span>
      <Dot {...args} />
    </a>
  ),
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Rose Gardener, online now' });
    // The shape itself stays hidden: only the text is for screen readers
    await expect(link.querySelector('.rounded-full')).toHaveAttribute('aria-hidden', 'true');
    await userEvent.tab();
    await expect(link).toHaveFocus();
  },
};

/**
 * On the corner of an avatar, in a list whose heading says "Online now": the dot adds nothing for a screen reader
 */
export const OnlineInTheCornerOfAnAvatar: Story = {
  args: { className: 'absolute right-0 bottom-0' },
  render: (args) => (
    <a
      href="#rose"
      className="relative inline-flex rounded-full focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
    >
      <Avatar name="Rose Gardener" size="sm" />
      <Dot {...args} />
      <span className="sr-only">Rose Gardener</span>
    </a>
  ),
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'Rose Gardener' });
    const dot = link.querySelector('.bg-success');
    await expect(dot).toHaveAttribute('aria-hidden', 'true');
    await expect(dot).toBeEmptyDOMElement();
    await expect(dot).toHaveClass('absolute');
  },
};
