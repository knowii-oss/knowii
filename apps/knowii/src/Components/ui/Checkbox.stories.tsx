import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, fn, userEvent, within } from 'storybook/test';
import type { CheckboxProps } from './Checkbox';
import { Checkbox } from './Checkbox';

/**
 * The checkbox inside its label, as a form shows it: a click on the text toggles it too.
 */
function LabelledCheckbox({ label = 'Remember me', ...args }: CheckboxProps & { label?: string }) {
  return (
    <label className="flex max-w-md cursor-pointer items-start gap-3">
      <Checkbox {...args} />
      <span>{label}</span>
    </label>
  );
}

/**
 * A native checkbox with the Knowii look, for one choice that is on or off. Put it in a `<label>`, or give it an `id`
 * and a `<label htmlFor>`. It is 24 px: the minimum target size (WCAG 2.5.8).
 *
 * Accessibility: the name comes from the label. Space toggles it.
 */
const meta = {
  component: Checkbox,
  render: (args) => <LabelledCheckbox {...args} />,
  args: {
    onChange: fn(),
  },
} satisfies Meta<typeof Checkbox>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Unchecked: Story = {
  play: async ({ args, canvasElement }) => {
    const checkbox = within(canvasElement).getByRole('checkbox', { name: 'Remember me' });
    await userEvent.tab();
    await expect(checkbox).toHaveFocus();
    await userEvent.keyboard(' ');
    await expect(checkbox).toBeChecked();
    await expect(args.onChange).toHaveBeenCalledOnce();
  },
};

export const Checked: Story = {
  args: { defaultChecked: true },
};

/**
 * A contrast theme of the system (forced colors) takes the fill of the box away: the check has the color of the text of
 * the theme, so it shows on a light theme too. Look at it with "Emulate forced colors" of the browser.
 */
export const CheckedInForcedColors: Story = {
  args: { defaultChecked: true },
};

/**
 * The checkbox above a group, while only some of the group are chosen. A click chooses them all.
 */
export const Partial: Story = {
  args: { partial: true, checked: false, label: 'All 12 lessons' } as Story['args'] & { label: string },
  play: async ({ args, canvasElement }) => {
    const checkbox = within(canvasElement).getByRole('checkbox', { name: 'All 12 lessons' });
    await expect(checkbox).toBePartiallyChecked();
    await userEvent.click(checkbox);
    await expect(args.onChange).toHaveBeenCalledOnce();
    // The choice did not change, so the state is the same
    await expect(checkbox).toBePartiallyChecked();
  },
};

export const Disabled: Story = {
  args: { disabled: true },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('checkbox', { name: 'Remember me' })).toBeDisabled();
  },
};

export const DisabledChecked: Story = {
  args: { disabled: true, defaultChecked: true },
  play: async ({ canvasElement }) => {
    // In forced colors, the check is dimmed like the box
    await expect(canvasElement.querySelector('svg')).toHaveClass('forced-colors:peer-disabled:opacity-60');
  },
};

export const LongText: Story = {
  render: (args) => (
    <LabelledCheckbox
      {...args}
      label="Send me an email when a member replies to one of my posts, mentions me, or adds me to a new space of the community"
    />
  ),
};
