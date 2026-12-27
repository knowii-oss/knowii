import type { ComponentProps } from 'react';
import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, userEvent, within } from 'storybook/test';
import { StepList } from './StepList';

/**
 * A path of steps to open one after the other: what each one is, how long it takes, and whether the person can open it. The
 * steps that a person can leave out are folded under the others.
 *
 * Not a list of what is done (`Checklist`), not the parts of one form (`Stepper`), and not a navigation (`NavItem`).
 *
 * Accessibility: an ordered list, named by the heading above it, so a screen reader gives the place of each step. The title
 * is the one link of a step, and the whole row is its target. With `onMark`, the number is a button with its own name. A closed step is text, never a disabled control: a lock and
 * words say it. An open row ends with a chevron, or with an arrow when it leaves the application. The numbers and these
 * shapes are hidden from screen readers. The optional steps are in a native `<details>`.
 */
const meta = {
  component: StepList,
  render: (args: ComponentProps<typeof StepList>) => (
    <section className="flex max-w-3xl flex-col gap-3">
      <h2 id="garden-steps" className="text-xl font-extrabold">
        Steps
      </h2>
      <StepList {...args} />
    </section>
  ),
  args: {
    'aria-labelledby': 'garden-steps',
    items: [
      { id: 'tools', title: 'Choose your tools', about: 'Lesson, 10 min', href: '#tools' },
      { id: 'soil', title: 'Prepare the soil', about: 'Page, 15 min', href: '#soil' },
      { id: 'sow', title: 'Watch how to sow', about: 'example.com, 5 min', href: 'https://example.com/sow', external: true },
    ],
  },
} satisfies Meta<typeof StepList>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Open: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const list = canvas.getByRole('list', { name: 'Steps' });
    await expect(list.tagName).toBe('OL');
    await expect(within(list).getAllByRole('listitem')).toHaveLength(3);
    await userEvent.tab();
    await expect(canvas.getByRole('link', { name: 'Choose your tools' })).toHaveFocus();

    const external = canvas.getByRole('link', { name: 'Watch how to sow (opens in a new tab)' });
    await expect(external).toHaveAttribute('target', '_blank');
    await expect(external).toHaveAttribute('rel', 'noopener noreferrer');
  },
};

/**
 * A label says one fact about a step, after what it is. It has a border, so it needs no color
 */
export const WithLabels: Story = {
  args: {
    items: meta.args.items.map((item) => (item.external ? item : { ...item, label: 'Free preview' })),
  },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getAllByText('Free preview')).toHaveLength(2);
  },
};

/**
 * A closed step keeps its place. It has the title that the page gives, or words that say what it is
 */
export const WithClosedSteps: Story = {
  args: {
    items: [
      ...meta.args.items,
      { id: 'greenhouse', title: 'Visit the greenhouse', about: 'Page, 20 min', closedNote: 'Not open for you yet' },
      { id: 'secret', title: 'Lesson, not open for you yet' },
      {
        id: 'club',
        title: 'Swap seeds with the club',
        about: 'Page, 5 min',
        closedNote: 'It is in Seed club',
        closedAside: 'not open for you yet',
        wayIn: { label: 'How to get access', of: 'Seed club', href: '#club' },
      },
      // Closed for the same reason as the step before: the words show once
      { id: 'market', title: 'Bring seeds to the market', about: 'Page, 5 min', closedAside: 'not open for you yet' },
    ],
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.queryByRole('link', { name: 'Visit the greenhouse' })).toBeNull();
    await expect(canvas.getByText('Lesson, not open for you yet')).toBeVisible();
    await expect(canvas.getByRole('link', { name: 'How to get access: Seed club' })).toBeVisible();
  },
};

/**
 * The browser opens the fold with Enter and Space too; the test runner (jsdom) does not, so the play function clicks
 */
export const WithOptionalSteps: Story = {
  args: {
    optionalItems: [
      { id: 'balcony', title: 'Grow on a balcony', about: 'Page, 10 min', href: '#balcony', note: 'Only if you have no garden' },
      { id: 'compost', title: 'Make your own compost', about: 'Page', href: '#compost' },
    ],
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const summary = canvas.getByText('Optional (2)');
    await expect(canvas.getByText('Grow on a balcony')).not.toBeVisible();
    await userEvent.click(summary);
    await expect(canvas.getByRole('link', { name: 'Grow on a balcony' })).toBeVisible();
    await expect(canvas.getByText('Only if you have no garden')).toBeVisible();
    await expect(canvas.getByRole('list', { name: 'Optional (2)' })).toBeVisible();
  },
};

/**
 * A person who follows the path marks each step at its number, and takes it back at the same place
 */
export const Followed: Story = {
  render: function Render(args) {
    const [done, setDone] = useState<string[]>(['tools']);
    const items = args.items.map((item) => ({
      ...item,
      done: done.includes(item.id),
      isNew: item.id === 'sow',
      onMark: (marked: boolean) => setDone(marked ? [...done, item.id] : done.filter((id) => id !== item.id)),
    }));
    const next = items.find((item) => !item.done)?.id;
    return (
      <section className="flex max-w-3xl flex-col gap-3">
        <h2 id="garden-steps" className="text-xl font-extrabold">
          Steps
        </h2>
        <StepList {...args} items={items.map((item) => ({ ...item, isNext: item.id === next }))} />
      </section>
    );
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByRole('button', { name: 'Undo: Choose your tools' })).toBeVisible();
    await userEvent.click(canvas.getByRole('button', { name: 'Mark as done: Prepare the soil' }));
    await expect(canvas.getByRole('button', { name: 'Undo: Prepare the soil' })).toHaveFocus();
    await expect(canvas.getByRole('link', { name: /Watch how to sow/ }).closest('li')).toHaveAttribute('aria-current', 'step');
  },
};

/**
 * The second list of a path: its numbers continue those of the first one
 */
export const Continued: Story = {
  args: { start: 4 },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('list', { name: 'Steps' })).toHaveAttribute('start', '4');
    await expect(within(canvasElement).getByText('6')).toBeVisible();
  },
};

export const LongText: Story = {
  args: {
    items: [
      {
        id: 'long',
        title: 'Prepare the soil of a small vegetable garden before the first warm days, with the tools that you already have at home',
        about: 'Lesson, 1 h 30 min',
        href: '#long',
      },
      {
        id: 'word',
        title: 'Averyveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryveryverylongword',
        closedNote: 'Not open for you yet',
      },
    ],
  },
};
