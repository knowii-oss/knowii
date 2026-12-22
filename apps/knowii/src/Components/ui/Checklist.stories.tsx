import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { Checklist } from './Checklist';

/**
 * An ordered list of steps that are done or to do, for example the first steps of a new member. The person does not tick
 * a step here: the page knows what is done.
 *
 * Not the progress of a form with several parts (`Stepper`) and not a choice (`Checkbox`).
 *
 * Accessibility: each step starts with "Done:" or "To do:" for screen readers. The icon is hidden from them, and it has
 * two shapes, so the state is never a color alone. A done step keeps its link. The page gives the list its heading.
 */
const meta = {
  component: Checklist,
  args: {
    items: [
      { id: 'tools', label: 'Choose your tools', done: true, href: '#tools', help: 'A spade and a watering can are enough.' },
      { id: 'soil', label: 'Prepare the soil', done: false, href: '#soil', help: 'Remove the stones first.' },
      { id: 'seeds', label: 'Plant the first seeds', done: false, help: 'Wait for a warm day.' },
    ],
  },
} satisfies Meta<typeof Checklist>;

export default meta;
type Story = StoryObj<typeof meta>;

export const SomeDone: Story = {
  play: async ({ canvasElement }) => {
    const items = within(canvasElement).getAllByRole('listitem');
    await expect(items).toHaveLength(3);
    await expect(items[0]).toHaveTextContent('Done: Choose your tools');
    await expect(items[1]).toHaveTextContent('To do: Prepare the soil');
    // A done step keeps its link; a step without a page is text
    await expect(within(canvasElement).getAllByRole('link')).toHaveLength(2);
    for (const icon of canvasElement.querySelectorAll('svg')) {
      await expect(icon).toHaveAttribute('aria-hidden', 'true');
      // In forced colors, the icon has the color of the text of the theme
      await expect(icon).toHaveClass('forced-colors:text-[CanvasText]');
    }
  },
};

export const NoneDone: Story = {
  args: { items: meta.args.items.map((item) => ({ ...item, done: false })) },
};

export const AllDone: Story = {
  args: { items: meta.args.items.map((item) => ({ ...item, done: true })) },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).queryByText('To do:')).toBeNull();
  },
};

export const WithoutHelp: Story = {
  args: {
    items: [
      { id: 'tools', label: 'Choose your tools', done: true },
      { id: 'soil', label: 'Prepare the soil', done: false },
    ],
  },
};

export const LongText: Story = {
  args: {
    items: [
      {
        id: 'long',
        label: 'Read The Very Long Name Of A Place That Keeps Going On And On Without Any Break At All',
        done: false,
        href: '#long',
        help: 'Averyveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryverylongword',
      },
    ],
  },
};
