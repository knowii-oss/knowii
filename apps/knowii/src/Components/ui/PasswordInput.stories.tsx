import { useId, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, fn, userEvent, within } from 'storybook/test';
import type { PasswordInputProps } from './PasswordInput';
import { PasswordInput } from './PasswordInput';

const ERROR_TEXT = 'Enter a password of 12 characters or more.';

/**
 * The field with its label and its value, as a form shows it. With `invalid`, the error text is linked with
 * `aria-describedby`. The field is controlled here; `WithStrengthWithoutValue` shows a field without a value prop.
 */
function LabelledPasswordInput({ label = 'Password', value: valueAtStart, onChange, ...args }: PasswordInputProps & { label?: string }) {
  const id = useId();
  const errorId = `${id}-error`;
  const [value, setValue] = useState(valueAtStart ?? '');
  return (
    <div className="flex max-w-md flex-col gap-1">
      <label htmlFor={id} className="text-sm font-bold">
        {label}
      </label>
      <PasswordInput
        {...args}
        id={id}
        value={value}
        onChange={(event) => {
          setValue(event.target.value);
          onChange?.(event);
        }}
        {...(args.invalid ? { 'aria-describedby': errorId } : {})}
      />
      {args.invalid && (
        <p id={errorId} className="text-sm text-danger-text">
          {ERROR_TEXT}
        </p>
      )}
    </div>
  );
}

/**
 * A field for a password, with a button that shows and hides it. `showStrength` shows a rough strength hint under the
 * field while the member types (the server checks the real rules): under 12 characters it says the weakest level, because
 * the server refuses a shorter new password. Give it a label (`<label htmlFor>`) and the
 * `autoComplete` of the form ("current-password" or "new-password").
 *
 * Accessibility: the name comes from the label; `invalid` sets `aria-invalid`. The button is a toggle button named
 * "Show password": its name stays, and `aria-pressed` carries the state. It controls the field (`aria-controls`). The
 * strength hint is a polite live region, in the page (empty) before its first text, and linked to the field with
 * `aria-describedby`, after the description of the form. It works with and without a `value` prop.
 */
const meta = {
  component: PasswordInput,
  render: (args) => <LabelledPasswordInput {...args} />,
  args: {
    autoComplete: 'current-password',
    onChange: fn(),
  },
} satisfies Meta<typeof PasswordInput>;

export default meta;
type Story = StoryObj<typeof meta>;

/**
 * The keyboard path: type the password, Tab to the button, Enter shows the password, Enter again hides it
 */
export const Default: Story = {
  play: async ({ args, canvasElement }) => {
    const canvas = within(canvasElement);
    const input = canvas.getByLabelText('Password');
    await expect(input).toHaveAttribute('type', 'password');
    await userEvent.tab();
    await expect(input).toHaveFocus();
    await userEvent.keyboard('Basil2026');
    await expect(input).toHaveValue('Basil2026');
    await expect(args.onChange).toHaveBeenCalledTimes(9);

    await userEvent.tab();
    const show = canvas.getByRole('button', { name: 'Show password' });
    await expect(show).toHaveFocus();
    await expect(show).toHaveAttribute('aria-pressed', 'false');
    await expect(show).toHaveAttribute('aria-controls', input.id);
    await userEvent.keyboard('{Enter}');
    await expect(input).toHaveAttribute('type', 'text');
    // The name stays: the state is in aria-pressed only
    await expect(show).toHaveFocus();
    await expect(show).toHaveAccessibleName('Show password');
    await expect(show).toHaveAttribute('aria-pressed', 'true');
    await userEvent.keyboard('{Enter}');
    await expect(input).toHaveAttribute('type', 'password');
    await expect(show).toHaveAttribute('aria-pressed', 'false');
  },
};

export const Visible: Story = {
  args: { value: 'Basil2026' },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await userEvent.click(canvas.getByRole('button', { name: 'Show password' }));
    await expect(canvas.getByRole('textbox', { name: 'Password' })).toHaveValue('Basil2026');
  },
};

/**
 * The strength hint shows once the member types, and changes with the password
 */
export const WithStrength: Story = {
  args: { showStrength: true, autoComplete: 'new-password' },
  render: (args) => <LabelledPasswordInput {...args} label="New password" />,
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const input = canvas.getByLabelText('New password');
    await expect(input).not.toHaveAttribute('aria-describedby');
    await expect(canvas.queryByText('Too simple')).toBeNull();
    // The live region is in the page before its first text
    const region = canvasElement.querySelector('[aria-live="polite"]');
    await expect(region).toBeEmptyDOMElement();

    await userEvent.type(input, 'basil');
    await expect(input).toHaveAccessibleDescription('Too simple');
    await expect(canvas.getByText('Too simple').closest('[aria-live]')).toBe(region);
    await userEvent.type(input, '26garden');
    await expect(input).toHaveAccessibleDescription('Average complexity');
    await userEvent.type(input, 'X');
    await expect(input).toHaveAccessibleDescription('Complex password');
  },
};

/**
 * A field without a `value` prop, as a form of react-hook-form gives it (`register`): the strength hint works the same
 */
export const WithStrengthWithoutValue: Story = {
  args: { showStrength: true, autoComplete: 'new-password' },
  render: ({ value: _value, ...args }) => (
    <div className="flex max-w-md flex-col gap-1">
      <label htmlFor="garden-password" className="text-sm font-bold">
        New password
      </label>
      <PasswordInput {...args} id="garden-password" />
    </div>
  ),
  play: async ({ args, canvasElement }) => {
    const input = within(canvasElement).getByLabelText('New password');
    await userEvent.type(input, 'basil26garden');
    await expect(input).toHaveValue('basil26garden');
    await expect(args.onChange).toHaveBeenCalledTimes(13);
    await expect(input).toHaveAccessibleDescription('Average complexity');
  },
};

export const WeakPassword: Story = {
  args: { showStrength: true, value: 'basil', autoComplete: 'new-password' },
};

export const MediumPassword: Story = {
  args: { showStrength: true, value: 'basil26garden', autoComplete: 'new-password' },
};

export const StrongPassword: Story = {
  args: { showStrength: true, value: 'Basil26Garden', autoComplete: 'new-password' },
  play: async ({ canvasElement }) => {
    // The bar keeps a fill in forced colors
    await expect(canvasElement.querySelector('.bg-success')).toHaveClass('forced-colors:bg-[CanvasText]');
  },
};

export const CustomStrengthLabels: Story = {
  args: {
    showStrength: true,
    value: 'Basil26Garden',
    autoComplete: 'new-password',
    strengthLabels: { weak: 'Weak', medium: 'Fair', strong: 'Strong' },
  },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByLabelText('Password')).toHaveAccessibleDescription('Strong');
  },
};

/**
 * The error of the form and the strength hint: the field is described by both
 */
export const WithError: Story = {
  args: { invalid: true, showStrength: true, value: 'basil', autoComplete: 'new-password' },
  play: async ({ canvasElement }) => {
    const input = within(canvasElement).getByLabelText('Password');
    await expect(input).toHaveAttribute('aria-invalid', 'true');
    await expect(input).toHaveAccessibleDescription(`${ERROR_TEXT} Too simple`);
  },
};

export const Disabled: Story = {
  args: { disabled: true, value: 'Basil2026' },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByLabelText('Password')).toBeDisabled();
    await expect(canvas.getByRole('button', { name: 'Show password' })).toBeDisabled();
  },
};

export const Small: Story = {
  args: { size: 'sm' },
};

export const Large: Story = {
  args: { size: 'lg' },
};

export const LongText: Story = {
  args: {
    showStrength: true,
    autoComplete: 'new-password',
    value: 'Tomatoes, peppers and beans grow well in the sun of the south wall of the old garden 2026',
  },
};
