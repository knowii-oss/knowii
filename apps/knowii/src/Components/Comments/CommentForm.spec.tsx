import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider } from '@knowii/common';
import { describe, expect, it } from 'vitest';
import { Toaster } from '@/Components/ui';
import { typedText } from '@/typed-texts';
import { CommentForm } from './CommentForm';

const REFUSAL = 'We could not publish the comment. Try again.';

function renderForm() {
  let answer: (error: string | null) => void = () => undefined;
  const onSubmit = () => new Promise<string | null>((resolve) => (answer = resolve));
  // The page of the comments keeps it, and gives it again
  const text = typedText();
  const page = (isOpen: boolean) => (
    <AppDataProvider>
      <Toaster />
      {isOpen && <CommentForm communityCuid="c1" label="Write a comment" submitLabel="Comment" text={text} onSubmit={onSubmit} />}
    </AppDataProvider>
  );
  const { rerender } = render(page(true));
  return {
    text,
    leave: () => rerender(page(false)),
    comeBack: () => rerender(page(true)),
    answer: (error: string | null) => act(async () => answer(error)),
  };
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

const field = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Write a comment' });
const send = () => userEvent.click(screen.getByRole('button', { name: 'Comment' }));

describe('the text of a comment, when the person leaves the page and comes back (#1589)', () => {
  it('stays, and the browser asks before a reload loses it', async () => {
    const { leave, comeBack } = renderForm();
    await userEvent.type(field(), 'I agree');
    leave();
    comeBack();

    expect(field()).toHaveValue('I agree');
    expect(field()).not.toHaveFocus();
    expect(screen.getByRole('button', { name: 'Comment' })).toBeEnabled();
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(true);
  });

  it('is not offered a second time while it is on its way, nor after it is saved', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    expect(field()).toHaveValue('I agree');
    leave();
    comeBack();
    expect(field()).toHaveValue('');

    await answer(null);
    expect(field()).toHaveValue('');
  });

  it('comes back after a refusal that comes when the person is away', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    leave();
    await answer(REFUSAL);
    comeBack();

    expect(field()).toHaveValue('I agree');
  });

  it('comes back after a refusal that comes when the page is open again, before the words of since then', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    leave();
    comeBack();
    await userEvent.type(field(), 'One more thing');
    await answer(REFUSAL);

    expect(field()).toHaveValue('I agree\n\nOne more thing');
    expect(screen.getByText(REFUSAL)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Comment' })).toBeEnabled();
  });

  it('stays after a refusal that the person reads before they leave', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    await answer(REFUSAL);
    leave();
    comeBack();

    expect(field()).toHaveValue('I agree');
  });

  it.each([
    ['is there', false],
    ['left', true],
  ])('is what the person added while the comment went out, without the part that is saved: the person %s', async (_who, leaves) => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    await userEvent.type(field(), '{Enter}And one more');
    if (leaves) {
      leave();
    }
    await answer(null);
    if (!leaves) {
      expect(field()).toHaveValue('And one more');
      leave();
    }
    comeBack();
    expect(field()).toHaveValue('And one more');
  });
});
