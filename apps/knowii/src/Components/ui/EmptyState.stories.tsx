import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, within } from 'storybook/test';
import { FaRegComments } from 'react-icons/fa6';
import { Button } from './Button';
import { EmptyState } from './EmptyState';

/**
 * What a list or a page shows when it has nothing yet: what will be here, and what to do first. The action is
 * optional: show it only when the member can do it. The first action is in the box, and not a second time in the
 * header of the list.
 *
 * `size="inline"` is the form for a small list in a card or in a form.
 *
 * Accessibility: the icon is hidden from screen readers. The title is text, not a heading: the page keeps its own
 * heading levels. `titleAs` makes it a heading where the empty place is the main part of the page.
 */
const meta = {
  component: EmptyState,
  args: {
    icon: <FaRegComments />,
    title: 'No posts yet',
    description: 'The posts of the members will show here. Write the first one.',
    action: <Button>Write a post</Button>,
  },
} satisfies Meta<typeof EmptyState>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Default: Story = {
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByText('No posts yet')).toBeInTheDocument();
    await expect(canvas.getByRole('button', { name: 'Write a post' })).toBeInTheDocument();
    await expect(canvasElement.querySelector('[aria-hidden="true"]')).not.toBeNull();
  },
};

export const WithEmoji: Story = {
  args: { icon: '💬' },
};

export const WithoutIcon: Story = {
  args: { icon: undefined },
};

export const WithoutAction: Story = {
  args: { action: undefined, description: 'The posts of the members will show here.' },
};

export const TitleOnly: Story = {
  args: { icon: undefined, description: undefined, action: undefined, title: 'Nothing here' },
};

export const LongText: Story = {
  args: {
    title: 'No resources in this collection yet, and no member has suggested one this month',
    description:
      'Resources are links, books, videos and courses that the members share with the community. Each resource has a ' +
      'title, a short description and tags, so that the other members find it again. Add the first one, or ask the ' +
      'members of the community to share what they read and watch.',
  },
};

export const HeadingTitle: Story = {
  args: {
    titleAs: 'h2',
    title: 'Start with a first space',
    description: 'A space is where things happen.',
    action: <Button>Add your first space</Button>,
  },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('heading', { level: 2, name: 'Start with a first space' })).toBeInTheDocument();
  },
};

export const Inline: Story = {
  args: { size: 'inline', icon: undefined, title: 'No invitations are waiting.', description: undefined, action: undefined },
};

export const InlineWithDescription: Story = {
  args: {
    size: 'inline',
    icon: undefined,
    title: 'No tags yet',
    description: 'A tag groups members, for example "Mentor".',
    action: undefined,
  },
};

export const InlineWithAction: Story = {
  args: {
    size: 'inline',
    icon: undefined,
    title: 'No tags yet',
    description: 'A tag groups members, for example "Mentor".',
    action: <Button size="sm">New tag</Button>,
  },
  play: async ({ canvasElement }) => {
    await expect(within(canvasElement).getByRole('button', { name: 'New tag' })).toBeInTheDocument();
  },
};

export const InlineLongText: Story = {
  args: {
    size: 'inline',
    icon: undefined,
    title: 'No resources in this collection yet, and no member has suggested one this month',
    description:
      'Resources are links, books, videos and courses that the members share with the community. Each resource has a ' +
      'title, a short description and tags, so that the other members find it again.',
    action: undefined,
  },
};
