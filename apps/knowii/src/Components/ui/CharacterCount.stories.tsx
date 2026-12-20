import type { Meta, StoryObj } from '@storybook/react-vite';
import { useState } from 'react';
import { expect, userEvent, within } from 'storybook/test';
import { CharacterCount } from './CharacterCount';
import { InputLabel } from './InputLabel';
import { TextInput } from './TextInput';

/**
 * The count of the characters of a field and its limit, under the field: "12 / 100". Use it on a text field with a
 * limit that a person can reach (a title, a short text, an image description), with the limit from the constants.
 *
 * Accessibility: the field names the count in `aria-describedby`, so a screen reader reads "12 of 100 characters" with
 * the field. Typing does not speak at each key: only from 90 % of the limit, a polite live text says the characters
 * left. Over the limit (a pasted text, a value of the server), the count says "too long" in words, not only in color.
 */
const meta = {
  component: CharacterCount,
  args: { id: 'count', length: 12, max: 100 },
} satisfies Meta<typeof CharacterCount>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    const count = canvasElement.querySelector('#count');
    await expect(count).toHaveTextContent('12 / 100');
    await expect(within(canvasElement).getByText('12 of 100 characters.')).toHaveClass('sr-only');
    // Far from the limit: nothing is said while typing
    await expect(canvasElement.querySelector('[aria-live="polite"]')).toBeEmptyDOMElement();
  },
};

export const NearTheLimit: Story = {
  args: { length: 92 },
  play: async ({ canvasElement }) => {
    await expect(canvasElement.querySelector('[aria-live="polite"]')).toHaveTextContent('8 characters left');
  },
};

export const OverTheLimit: Story = {
  args: { length: 103 },
  play: async ({ canvasElement }) => {
    const count = canvasElement.querySelector('#count');
    await expect(count).toHaveTextContent('103 / 100 (too long)');
    await expect(count).toHaveClass('text-danger-text');
    await expect(canvasElement.querySelector('[aria-live="polite"]')).toHaveTextContent('3 characters too many');
  },
};

/**
 * Under a field: the field is described by the count, and the count follows the text
 */
export const UnderAField: Story = {
  render: function UnderAField(args) {
    const [value, setValue] = useState('');
    return (
      <div className="max-w-sm">
        <InputLabel htmlFor="story-title">Title</InputLabel>
        <TextInput
          id="story-title"
          wrapperClassName="mt-1"
          value={value}
          maxLength={args.max}
          aria-describedby="story-title-count"
          onChange={(event) => setValue(event.target.value)}
        />
        <CharacterCount id="story-title-count" length={value.length} max={args.max} className="mt-1" />
      </div>
    );
  },
  args: { max: 20 },
  play: async ({ canvasElement }) => {
    const field = within(canvasElement).getByRole('textbox', { name: 'Title' });
    await expect(field).toHaveAccessibleDescription('0 of 20 characters.');
    await userEvent.type(field, 'Hello');
    await expect(canvasElement.querySelector('#story-title-count')).toHaveTextContent('5 / 20');
  },
};
