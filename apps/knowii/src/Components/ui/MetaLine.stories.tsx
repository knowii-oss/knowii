import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect } from 'storybook/test';
import { MetaLine } from './MetaLine';
import { RelativeTime } from './RelativeTime';

/**
 * The small facts about an item on one line, with " · " between them: the date, "edited", the space. Each child is one
 * fact. A false or null child is left out, with its separator.
 *
 * Accessibility: plain text, read in the order of the facts.
 */
const meta = {
  component: MetaLine,
  args: { children: null },
} satisfies Meta<typeof MetaLine>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Facts: Story = {
  render: () => (
    <MetaLine>
      <RelativeTime date={new Date(Date.now() - 3 * 60 * 60 * 1000)} />
      edited
      <span>Questions</span>
    </MetaLine>
  ),
};

/**
 * A fact that is not true has no separator
 */
export const WithoutAFact: Story = {
  render: () => (
    <MetaLine>
      <span>2 days ago</span>
      {false}
      <span>Questions</span>
    </MetaLine>
  ),
  play: async ({ canvasElement }) => {
    await expect(canvasElement.querySelector('[data-slot="meta-line"]')).toHaveTextContent(/^2 days ago · Questions$/);
  },
};
