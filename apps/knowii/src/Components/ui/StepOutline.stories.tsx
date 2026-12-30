import type { ComponentProps } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, userEvent, within } from 'storybook/test';
import { currentItemClasses } from './current-item';
import { StepOutline } from './StepOutline';

/**
 * Where a person is in a path, beside or above the page of one of its steps: short rows, with the open step marked. A press on a
 * row goes to that step.
 *
 * Not the path on its own page, with what each step is and its marks (`StepList`), and not the parts of one form (`Stepper`).
 *
 * Accessibility: an ordered list of links, in a `<nav>` with a name. The open step has `aria-current="page"`. The whole row is
 * the target, 44 px high. A closed step is text, never a disabled control. The numbers and the shapes are hidden from screen
 * readers: words say "done".
 */
const meta = {
  component: StepOutline,
  render: (args: ComponentProps<typeof StepOutline>) => (
    <nav aria-label="Steps of the garden" className="max-w-80">
      <StepOutline {...args} />
    </nav>
  ),
  args: {
    currentId: 'soil',
    items: [
      { id: 'tools', title: 'Choose your tools', about: '10 min', href: '#tools', done: true },
      { id: 'soil', title: 'Prepare the soil', about: '15 min', href: '#soil' },
      { id: 'sow', title: 'Watch how to sow', about: '5 min', href: 'https://example.com/sow', external: true },
      { id: 'water', title: 'Water the garden', href: '#water' },
    ],
  },
} satisfies Meta<typeof StepOutline>;

export default meta;
type Story = StoryObj<typeof meta>;

export const OnAStep: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    const current = canvas.getByRole('link', { name: 'Prepare the soil' });
    await expect(current).toHaveAttribute('aria-current', 'page');
    // The sign of the open step is a bar, not only its fill (#1602)
    await expect(current.closest('.relative')).toHaveClass(...currentItemClasses.split(' '));
    await expect(canvas.getByRole('link', { name: 'Choose your tools (done)' })).not.toHaveAttribute('aria-current');
    const external = canvas.getByRole('link', { name: 'Watch how to sow (opens in a new tab)' });
    await expect(external).toHaveAttribute('target', '_blank');
    await expect(external).toHaveAttribute('rel', 'noopener noreferrer');
  },
};

/**
 * A closed step keeps its place. With a title that the managers wrote, a line says that it is closed. Without one, the type is all
 * that the row says: never the title of the page
 */
export const WithClosedSteps: Story = {
  args: {
    items: [
      ...meta.args.items,
      { id: 'greenhouse', title: 'Visit the greenhouse', about: '20 min', closedNote: 'Not open for you yet' },
      { id: 'secret', title: 'Lesson, not open for you yet', about: '10 min' },
    ],
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.queryByRole('link', { name: /greenhouse|Lesson/ })).toBeNull();
    await expect(canvas.getByText('Lesson, not open for you yet')).toBeVisible();
    await expect(canvas.getAllByText('Not open for you yet')).toHaveLength(1);
  },
};

export const WithOptionalSteps: Story = {
  args: {
    optionalItems: [{ id: 'balcony', title: 'Grow on a balcony', about: '10 min', href: '#balcony' }],
  },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByText('Grow on a balcony')).not.toBeVisible();
    await userEvent.click(canvas.getByText('Optional (1)'));
    await expect(canvas.getByRole('link', { name: 'Grow on a balcony' })).toBeVisible();
  },
};

/**
 * The person is on an optional step: the fold is open
 */
export const OnAnOptionalStep: Story = {
  args: { ...WithOptionalSteps.args, currentId: 'balcony' },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('link', { name: 'Grow on a balcony' })).toHaveAttribute('aria-current', 'page');
  },
};

export const LongText: Story = {
  args: {
    currentId: 'long',
    items: [
      {
        id: 'long',
        title: 'Prepare the soil of a small vegetable garden before the first warm days, with the tools that you already have at home',
        about: '1 h 30 min',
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
