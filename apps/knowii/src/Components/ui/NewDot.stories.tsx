import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, userEvent, within } from 'storybook/test';
import { NEW_DOT_FILL_TOKEN, NewDot } from './NewDot';

/**
 * The mark of new content next to an item: a space of the navigation with content that the member did not see since
 * their last visit. Put it in a flex row (`className="shrink-0"`).
 *
 * The look: 8 px, solid accent (`secondary-text`: 3:1 or more against every surface of both themes), with a ring in
 * the color of the surface under it (`surface`: the page by default, or a raised surface such as a drawer). In forced colors the fill and the ring go: a border that fills the shape keeps the dot, in the
 * color of the text. The tooltip says "New since your last visit".
 *
 * Never a control, and never the only sign of a state: a color and a shape do not reach every person. Not a count
 * (`CountBadge`), not a presence (`Dot`) and not a state in words (`Badge`).
 *
 * Accessibility: the round shape is always hidden from screen readers. With `label`, the text sits next to it for
 * screen readers only and becomes a part of the name of the link around it (", New content"). The tooltip is for a
 * pointer: a screen reader does not read it. Without `label` the dot and its tooltip are hidden from screen readers:
 * the item must then say the same thing in words elsewhere.
 */
const meta = {
  component: NewDot,
} satisfies Meta<typeof NewDot>;

export default meta;
type Story = StoryObj<typeof meta>;

const rowClasses =
  'flex max-w-xs items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * The dot alone: decoration, with its tooltip and nothing for a screen reader
 */
export const Alone: Story = {
  play: async ({ canvasElement }) => {
    const shape = canvasElement.querySelector('.rounded-full');
    await expect(shape).toHaveAttribute('aria-hidden', 'true');
    await expect(shape).toBeEmptyDOMElement();
    // 8 px, a fill of 3:1 or more in both themes (the token that contrast.spec.ts checks), a ring in the color of the
    // page, and a border that keeps the shape in forced colors
    await expect(shape).toHaveClass(
      'size-2',
      `bg-${NEW_DOT_FILL_TOKEN}`,
      'ring-2',
      'ring-background',
      'forced-colors:border-4',
      'forced-colors:border-current',
    );
    const wrapper = canvasElement.querySelector('[title]');
    await expect(wrapper).toHaveAttribute('title', 'New since your last visit');
    // Without a label the tooltip is hidden too: it never becomes a part of the name of a link around the dot
    await expect(wrapper).toHaveAttribute('aria-hidden', 'true');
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
export const WithLabelInALink: Story = {
  args: { label: ', New content', className: 'shrink-0' },
  render: (args) => (
    <a href="#general" className={rowClasses}>
      <span className="min-w-0 grow truncate">General</span>
      <NewDot {...args} />
    </a>
  ),
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'General, New content' });
    // The shape itself stays hidden, and the tooltip is not a part of the name
    await expect(link.querySelector('.rounded-full')).toHaveAttribute('aria-hidden', 'true');
    await expect(link.querySelector('[title]')).toHaveAttribute('title', 'New since your last visit');
    await userEvent.tab();
    await expect(link).toHaveFocus();
  },
};

/**
 * In the current row of a navigation: the ring keeps the dot apart from the fill of the row
 */
export const InTheCurrentRow: Story = {
  args: { label: ', New content', className: 'shrink-0' },
  render: (args) => (
    <a href="#general" aria-current="page" className={`${rowClasses} bg-overlay/15 font-bold`}>
      <span className="min-w-0 grow truncate">General</span>
      <NewDot {...args} />
    </a>
  ),
  play: async ({ canvasElement }) => {
    const link = within(canvasElement).getByRole('link', { name: 'General, New content' });
    await expect(link).toHaveAttribute('aria-current', 'page');
    await expect(link.querySelector('.rounded-full')).toHaveClass('ring-background');
  },
};

/**
 * On a raised surface, such as the drawer of the navigation on a phone: the ring takes the color of that surface, in
 * both themes, so that the dot does not get a frame of another color
 */
export const InTheDrawer: Story = {
  args: { label: ', New content', className: 'shrink-0', surface: 'surface' },
  render: (args) => (
    <div className="max-w-xs rounded-xl bg-surface p-3">
      <a href="#general" className={rowClasses}>
        <span className="min-w-0 grow truncate">General</span>
        <NewDot {...args} />
      </a>
    </div>
  ),
  play: async ({ canvasElement }) => {
    const shape = within(canvasElement).getByRole('link', { name: 'General, New content' }).querySelector('.rounded-full');
    await expect(shape).toHaveClass('ring-surface');
    await expect(shape).not.toHaveClass('ring-background');
  },
};
