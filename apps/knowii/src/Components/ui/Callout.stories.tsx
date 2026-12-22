import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { Callout } from './Callout';

/**
 * A boxed note in a form or a card: what the person must know about a choice before they go on. Use `warning` for a
 * choice that works and has a result that the person may not expect.
 *
 * Not the error of a field (`InputError`), not the status of a save (`SaveStatus`), and not a message that goes away (a
 * toast).
 *
 * Accessibility: plain text without a role; the icon is hidden from screen readers. The color says nothing by itself:
 * write the text so that it stands alone. When a choice makes the note come and go, put it in a `role="status"` that
 * stays in the page, and name its `id` in `aria-describedby` of the field.
 */
const meta = {
  component: Callout,
  args: {
    children: <p>Members see this text on the public page.</p>,
  },
} satisfies Meta<typeof Callout>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Neutral: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByText('Members see this text on the public page.')).toBeInTheDocument();
    await expect(canvas.queryByRole('img')).toBeNull();
    await expect(canvas.queryByRole('alert')).toBeNull();
  },
};

export const Warning: Story = {
  args: { tone: 'warning', children: <p>Some new members cannot read this space.</p> },
  play: async ({ canvasElement }) => {
    await expect(canvasElement.querySelector('svg')).toHaveAttribute('aria-hidden', 'true');
  },
};

export const WithTitle: Story = {
  args: { tone: 'warning', title: 'This space has no reader yet', children: <p>Choose an access group that opens it.</p> },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByText('This space has no reader yet')).toBeInTheDocument();
  },
};

export const DescribesAField: Story = {
  render: (args) => (
    <div className="flex flex-col gap-3">
      <label htmlFor="callout-field">Garden</label>
      <input id="callout-field" aria-describedby="callout-note" className="rounded border border-border-strong bg-well p-2" />
      <div role="status">
        <Callout {...args} id="callout-note" />
      </div>
    </div>
  ),
  args: { tone: 'warning', children: <p>This garden is closed in winter.</p> },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('textbox', { name: 'Garden' })).toHaveAccessibleDescription(
      'This garden is closed in winter.',
    );
  },
};

export const LongText: Story = {
  args: {
    tone: 'warning',
    children: (
      <>
        <p>
          Some members cannot read The Very Long Name Of A Space That Keeps Going On And On Without Any Break At All, and they land on the
          home.
        </p>
        <p>Averyveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryverylongword</p>
      </>
    ),
  },
};
