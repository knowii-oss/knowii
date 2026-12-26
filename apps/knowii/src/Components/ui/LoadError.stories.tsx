import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { expect, fn, userEvent, waitFor, within } from 'storybook/test';
import { LoadError } from './LoadError';

/**
 * The place of a list that did not load, with "Try again". Show it in place of the list, never the text of an empty list:
 * "No members yet" is a fact, and a failed request does not know it.
 *
 * Not for a list that is already on the screen: it stays, and a toast says that the new load failed. Not for the first load
 * (`Skeleton`).
 *
 * Accessibility: the message is an alert, said again when the next try fails too. It describes the button, for a page with
 * several lists. The button keeps the focus while the try runs. When the list comes, `focusAfterLoad` gets the focus.
 */
const meta = {
  component: LoadError,
  args: {
    message: 'The members did not load.',
    onRetry: fn(),
    focusAfterLoad: () => null,
  },
} satisfies Meta<typeof LoadError>;

export default meta;
type Story = StoryObj<typeof meta>;

export const Failed: Story = {
  play: async ({ args, canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByRole('alert')).toHaveTextContent('The members did not load.');
    const button = canvas.getByRole('button', { name: 'Try again' });
    await expect(button).toHaveAccessibleDescription('The members did not load.');
    await userEvent.click(button);
    await expect(args.onRetry).toHaveBeenCalledTimes(1);
  },
};

export const Retrying: Story = {
  args: { retrying: true },
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByRole('alert')).toHaveTextContent('Loading again.');
    await expect(canvas.getByRole('button', { name: /Try again/ })).toHaveAttribute('aria-busy', 'true');
  },
};

function MembersThatCome() {
  const [failed, setFailed] = useState(true);
  return (
    <section>
      <h2 id="load-error-title" tabIndex={-1}>
        Members
      </h2>
      {failed ? (
        <LoadError
          message="The members did not load."
          onRetry={() => setFailed(false)}
          focusAfterLoad={() => document.getElementById('load-error-title')}
        />
      ) : (
        <p>Ada</p>
      )}
    </section>
  );
}

/**
 * The list comes: the title of the list gets the focus of the button that goes away
 */
export const ThenTheList: Story = {
  render: () => <MembersThatCome />,
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await userEvent.click(canvas.getByRole('button', { name: 'Try again' }));
    await expect(canvas.getByText('Ada')).toBeInTheDocument();
    await waitFor(() => expect(canvas.getByRole('heading', { name: 'Members' })).toHaveFocus());
  },
};
