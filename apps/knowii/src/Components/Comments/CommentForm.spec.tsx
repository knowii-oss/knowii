import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider } from '@knowii/common';
import { describe, expect, it } from 'vitest';
import { Toaster } from '@/Components/ui';
import { CommentForm } from './CommentForm';

const REFUSAL = 'We could not publish the comment. Try again.';

function renderForm() {
  let answer: (error: string | null) => void = () => undefined;
  const onSubmit = () => new Promise<string | null>((resolve) => (answer = resolve));
  const page = (isOpen: boolean) => (
    <AppDataProvider>
      <Toaster />
      {isOpen && <CommentForm communityCuid="c1" label="Write a comment" submitLabel="Comment" onSubmit={onSubmit} />}
    </AppDataProvider>
  );
  const { rerender } = render(page(true));
  return { leave: () => rerender(page(false)), answer: (error: string | null) => act(async () => answer(error)) };
}

describe('a comment that the server refuses (#1595)', () => {
  it('says it at the field, and in no message, while the person is there', async () => {
    const { answer } = renderForm();
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'I agree');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    await answer(REFUSAL);

    expect(screen.getAllByText(REFUSAL)).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Dismiss notification' })).toBeNull();
  });

  it('says it in a message when the person left the page before the answer', async () => {
    const { leave, answer } = renderForm();
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'I agree');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    leave();

    await answer(REFUSAL);

    expect(await screen.findByText(REFUSAL)).toBeInTheDocument();
  });
});
