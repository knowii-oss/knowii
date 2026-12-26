import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { PageHeading } from './PageHeading';

/**
 * The title of a page: one per page, always on the screen, the first thing of the content, in one style. The path above it
 * says where the page is; on a phone, the path does not repeat the title (`titleInContent` of the layout).
 *
 * Not the title of a card or of a section (`CardHeader`), and not the title of a dialog.
 *
 * Accessibility: the only `h1` of the page. The headings of its parts start at `h2`, and no level is left out. A page that
 * moves the focus to its title gives it `tabIndex={-1}`.
 */
const meta = {
  component: PageHeading,
  args: { children: 'Notification settings' },
} satisfies Meta<typeof PageHeading>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('heading', { level: 1, name: 'Notification settings' })).toBeVisible();
  },
};

/**
 * On a page that fills a phone (a chat), the title is one small line there. From `md`, it is the title of every page
 */
export const Dense: Story = { args: { dense: true, children: 'Messages' } };

/**
 * A name that a person wrote: a long word breaks, and nothing is cut
 */
export const LongName: Story = {
  args: { dir: 'auto', children: 'The gardeners who grow old vegetables Donaudampfschifffahrtsgesellschaftskapitänsgarten' },
  decorators: [
    (Story) => (
      <div className="max-w-xs">
        <Story />
      </div>
    ),
  ],
};
