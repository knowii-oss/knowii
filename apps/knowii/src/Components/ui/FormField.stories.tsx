import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { FaAt, FaLock } from 'react-icons/fa';
import { FormField } from './FormField';
import { PasswordInput } from './PasswordInput';
import { Textarea } from './Textarea';
import { TextInput } from './TextInput';

/**
 * One field of a form: the label, the control, the hint and the error. The field gives the control its id, its state and
 * its description, so the control says that it is invalid and why. Spread them on the control:
 *
 * ```tsx
 * <FormField id="email" label="Email" error={form.errors.email}>
 *   {(field) => <TextInput {...field} type="email" autoComplete="email" />}
 * </FormField>
 * ```
 *
 * For a `TextInput`, a `PasswordInput` or a `Textarea`. A check box has its label beside it, and a group of controls is a
 * `fieldset`: neither uses this block. After a refused submit, `useFocusOnRefusal` gives the focus to the first field with
 * an error.
 *
 * Accessibility: `aria-invalid` marks the field with an error, and `aria-describedby` names the hint, then the error. A
 * screen reader says the error when it shows, and again when the focus comes back to the field.
 */
const meta = {
  component: FormField,
  args: {
    id: 'story-field',
    label: 'Email',
    children: (field) => <TextInput {...field} type="email" icon={<FaAt />} defaultValue="ada@example.com" />,
  },
  decorators: [
    (Story) => (
      <div className="max-w-md">
        <Story />
      </div>
    ),
  ],
} satisfies Meta<typeof FormField>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {};

export const WithHint: Story = {
  args: { hint: 'We send a link to this address.' },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByLabelText('Email')).toHaveAccessibleDescription('We send a link to this address.');
  },
};

/**
 * The hint stays with the error: it often says what the field takes
 */
export const WithError: Story = {
  args: { hint: 'We send a link to this address.', error: 'Enter a valid email address.' },
  play: async ({ canvasElement }) => {
    const input = within(canvasElement).getByLabelText('Email');
    await expect(input).toBeInvalid();
    await expect(input).toHaveAccessibleDescription('We send a link to this address. Enter a valid email address.');
  },
};

export const Password: Story = {
  args: {
    label: 'Password',
    hint: 'Use a password that you use nowhere else.',
    children: (field) => <PasswordInput {...field} icon={<FaLock />} showStrength autoComplete="new-password" />,
  },
};

export const LongText: Story = {
  args: { label: 'Bio', children: (field) => <Textarea {...field} rows={4} defaultValue="I write about notes." /> },
};
