import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect } from 'storybook/test';
import { MarkedText } from './MarkedText';

/**
 * A text with the words that answer a question in marks: the title and the extract of a search result. The server sends the pieces, and each
 * one is plain text.
 *
 * Accessibility: a `mark` is bold and has a thick line under it, in the color of the text around it, so it shows without a color. With
 * the colors of the system it also has their mark. Put it in an element with `dir="auto"`.
 */
const meta = {
  component: MarkedText,
  args: {
    parts: [
      { text: 'My ', match: false },
      { text: 'weekly', match: true },
      { text: ' ', match: false },
      { text: 'review', match: true },
      { text: ' takes ten minutes', match: false },
    ],
  },
  render: (args) => (
    <p dir="auto" className="text-sm">
      <MarkedText {...args} />
    </p>
  ),
} satisfies Meta<typeof MarkedText>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    await expect(canvasElement).toHaveTextContent('My weekly review takes ten minutes');
    await expect([...canvasElement.querySelectorAll('mark')].map((mark) => mark.textContent)).toEqual(['weekly', 'review']);
    // Bold and underlined in the color of the text: in the accent, a match would look like a link (#1602)
    for (const mark of canvasElement.querySelectorAll('mark')) {
      await expect(mark).toHaveClass('bg-transparent', 'font-bold', 'text-inherit', 'underline', 'decoration-2');
      // The system makes the text black there: without its fill, nobody could read it on a black page
      await expect(mark).toHaveClass('forced-colors:bg-[Mark]');
      await expect(mark.className).not.toMatch(/secondary/);
    }
  },
};

export const InATitle: Story = {
  render: (args) => (
    <h3 dir="auto" className="text-base font-bold">
      <MarkedText {...args} />
    </h3>
  ),
};

/**
 * A text of a member that looks like HTML is a text
 */
export const WithSignsOfHtml: Story = {
  args: {
    parts: [
      { text: 'Write <b>one</b> ', match: false },
      { text: '<note>', match: true },
      { text: ' & more', match: false },
    ],
  },
  play: async ({ canvasElement }) => {
    await expect(canvasElement).toHaveTextContent('Write <b>one</b> <note> & more');
    await expect(canvasElement.querySelector('b')).toBeNull();
  },
};

export const RightToLeft: Story = {
  args: {
    parts: [
      { text: 'المراجعة ', match: false },
      { text: 'الأسبوعية', match: true },
      { text: ' للملاحظات', match: false },
    ],
  },
};

export const NoMatch: Story = {
  args: { parts: [{ text: 'The start of a text', match: false }] },
  play: async ({ canvasElement }) => {
    await expect(canvasElement.querySelector('mark')).toBeNull();
  },
};
