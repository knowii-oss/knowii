import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { FormattingHelp } from './FormattingHelp';

/**
 * What a person types, and what the others read: the help of `MarkdownEditor`, behind its button "Formatting help" (#1581). Use it where
 * a text explains how to format, and never write the marks in a hint or in a label.
 *
 * Accessibility: a table with the name "Formatting help" and two named columns.
 */
const meta = {
  component: FormattingHelp,
} satisfies Meta<typeof FormattingHelp>;

export default meta;

type Story = StoryObj<typeof meta>;

/**
 * A post or a comment: a name after "@" and the address of a video have their rows
 */
export const Default: Story = {
  args: { mentions: true, videos: true },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getAllByRole('row')).toHaveLength(9);
    await expect(canvas.getByRole('row', { name: /^@ada/ })).toBeVisible();
  },
};

/**
 * The text of a lock screen: no name and no video
 */
export const MarksOnly: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getAllByRole('row')).toHaveLength(7);
    await expect(canvas.queryByRole('row', { name: /video/ })).toBeNull();
  },
};

/**
 * A question of a quiz: a field without buttons and without a preview
 */
export const PlainField: Story = {
  args: { plain: true },
  play: async ({ canvasElement }) => {
    await expect(canvasElement).not.toHaveTextContent('Preview');
  },
};
