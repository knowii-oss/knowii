import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { describe, expect, it, vi } from 'vitest';
import { Toaster } from '@/Components/ui';
import { typedText } from '@/typed-texts';
import { CommentForm } from './CommentForm';

const REFUSAL = 'We could not publish the comment. Try again.';

function renderForm() {
  const answers: ((error: string | null) => void)[] = [];
  const onSubmit = () => new Promise<string | null>((resolve) => answers.push(resolve));
  // The page of the comments keeps it, and gives it again
  const text = typedText();
  const page = (isOpen: boolean) => (
    <AppDataProvider>
      <Toaster />
      {isOpen && (
        <CommentForm readers={null} communityCuid="c1" label="Write a comment" submitLabel="Comment" text={text} onSubmit={onSubmit} />
      )}
    </AppDataProvider>
  );
  const { rerender } = render(page(true));
  return {
    text,
    leave: () => rerender(page(false)),
    comeBack: () => rerender(page(true)),
    /** The answer of the server to the last comment, or to the one of this number */
    answer: (error: string | null, at = answers.length - 1) => act(async () => answers[at]?.(error)),
  };
}

describe('a comment that the server refuses (#1595)', () => {
  it('says it at the field, and in no message, while the person is there', async () => {
    const { answer } = renderForm();
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'I agree');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');

    await answer(REFUSAL);

    expect(screen.getAllByText(REFUSAL)).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Dismiss notification' })).toBeNull();
    // In the window, also in a low one: it is under the box
    expect(shown.mock.contexts.at(-1)).toBe(screen.getByText(REFUSAL));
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

it('opens an edit with the caret after the text, and with its buttons in the window (#1581)', async () => {
  const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
  render(
    <AppDataProvider>
      <CommentForm
        readers={null}
        communityCuid="c1"
        label="Edit the comment"
        submitLabel="Save"
        initialBody="I agree"
        autoFocus
        onSubmit={vi.fn()}
        onCancel={vi.fn()}
      />
    </AppDataProvider>,
  );
  const text = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Edit the comment' });
  await waitFor(() => expect(text).toHaveFocus());
  expect([text.selectionStart, text.selectionEnd]).toEqual([7, 7]);
  expect(shown.mock.contexts).toEqual([screen.getByRole('form', { name: 'Edit the comment' }), text]);
});

const field = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Write a comment' });
const send = () => userEvent.click(screen.getByRole('button', { name: 'Comment' }));

it('says why the server refused a comment, beside who reads it (#1581)', async () => {
  render(
    <AppDataProvider>
      <CommentForm
        readers={{ who: 'internet', community: 'Garden', anyoneCanJoin: false, free: null }}
        communityCuid="c1"
        label="Write a comment"
        submitLabel="Comment"
        onSubmit={() => Promise.resolve('Write less.')}
      />
    </AppDataProvider>,
  );
  await userEvent.type(field(), 'New words');
  await send();
  const both = 'Write less. Anyone on the internet can read this, with your name.';
  await waitFor(() => expect(field()).toHaveAccessibleDescription(both));
  expect(field()).toHaveValue('New words');
});

it('does not send a reply that is only the name of the person, with Ctrl+Enter either, and says why (#1581)', async () => {
  const onSubmit = vi.fn(() => Promise.resolve(null));
  render(
    <AppDataProvider>
      <CommentForm
        readers={null}
        communityCuid="c1"
        label="Reply to Ada"
        submitLabel="Reply"
        initialBody="@ada "
        startsWithName
        onSubmit={onSubmit}
      />
    </AppDataProvider>,
  );
  const text = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Reply to Ada' });
  await userEvent.type(text, '{Control>}{Enter}{/Control}');
  expect(await screen.findByRole('alert')).toHaveTextContent('Write something after the name');
  expect(text).toHaveFocus();
  expect(onSubmit).not.toHaveBeenCalled();

  await userEvent.type(text, 'Me too');
  expect(screen.queryByRole('alert')).toBeNull();
  await userEvent.type(text, '{Control>}{Enter}{/Control}');
  await waitFor(() => expect(onSubmit).toHaveBeenCalledExactlyOnceWith({ body: '@ada Me too' }));
});

describe('a reply that the person closes (#1581)', () => {
  const show = () => {
    const onCancel = vi.fn();
    render(
      <AppDataProvider>
        <CommentForm readers={null} communityCuid="c1" label="Reply to Ada" submitLabel="Reply" onSubmit={vi.fn()} onCancel={onCancel} />
      </AppDataProvider>,
    );
    return { onCancel, text: screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Reply to Ada' }) };
  };

  it.each([
    ['isComposing', { isComposing: true }],
    ['the key code 229', { keyCode: 229 }],
  ])('leaves Escape to an input method that composes a word: %s', async (_case, composing) => {
    const { onCancel, text } = show();
    fireEvent.keyDown(text, { key: 'Escape', ...composing });
    expect(onCancel).not.toHaveBeenCalled();
    fireEvent.keyDown(text, { key: 'Escape' });
    expect(onCancel).toHaveBeenCalledOnce();
  });

  it('keeps the words after "Keep writing", also when the person pressed "Discard" just before', async () => {
    const { onCancel, text } = show();
    await userEvent.type(text, 'Me too');
    const cancel = screen.getByRole('button', { name: 'Cancel' });
    fireEvent.click(cancel);
    fireEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    fireEvent.click(cancel);
    fireEvent.click(await screen.findByRole('button', { name: 'Keep writing' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await act(() => new Promise((resolve) => setTimeout(resolve, 20)));
    expect(onCancel).not.toHaveBeenCalled();
    expect(text).toHaveValue('Me too');
  });
});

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

  it('is there again when the comment before it is saved: the next one is kept too', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    await answer(null);
    await userEvent.type(field(), 'A second one');
    leave();
    comeBack();

    expect(field()).toHaveValue('A second one');
  });

  it('is only what the person wrote since then, when a comment is saved while the page is open again', async () => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await send();
    leave();
    comeBack();
    await userEvent.type(field(), 'One more thing');
    await answer(null);

    expect(field()).toHaveValue('One more thing');
  });

  it.each([
    ['saved', null, 'First words'],
    ['refused', 'Too many comments. Wait a moment.', 'First words\n\nSecond words'],
  ])('holds a refused comment also when a second one is on its way, which is %s', async (_end, error, left) => {
    const { leave, comeBack, answer } = renderForm();
    await userEvent.type(field(), 'First words');
    await send();
    leave();
    comeBack();
    await userEvent.type(field(), 'Second words');
    await send();
    await answer(REFUSAL, 0);
    await answer(error, 1);

    expect(field()).toHaveValue(left);
    leave();
    comeBack();
    expect(field()).toHaveValue(left);
  });

  it.each([
    ['is in the words', null, 'Look:\n![A beach](/storage/uploads/a.webp)\n'],
    ['never takes the place of what the person wrote since then', 'New words', 'New words'],
  ])('an image that arrives after the person left %s', async (_case, since, left) => {
    URL.createObjectURL = vi.fn(() => 'blob:a');
    URL.revokeObjectURL = vi.fn();
    let end: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockReturnValue(
      new Promise((resolve) => {
        end = () => resolve({ ok: true, message: '', data: { url: '/storage/uploads/a.webp' } } as never);
      }),
    );
    const { text, leave, comeBack } = renderForm();
    await userEvent.type(field(), 'Look:');
    await userEvent.upload(document.querySelector('input[type=file]') as HTMLInputElement, new File(['a'], 'a.png', { type: 'image/png' }));
    await userEvent.type(screen.getByRole('textbox', { name: /describ|alt/i }), 'A beach');
    await userEvent.click(screen.getByRole('button', { name: /^Insert/ }));
    leave();
    if (since) {
      text.set(since);
    }
    await act(async () => end());
    comeBack();

    expect(field()).toHaveValue(left);
  });
});

describe('the buttons of a comment, in the box of its text (#1581)', () => {
  it('send from the preview, and the box then shows the text again, with the focus in it', async () => {
    vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('<p>I agree</p>');
    const { answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await send();
    await answer(null);

    expect(field()).toBeVisible();
    expect(field()).toHaveValue('');
    expect(field()).toHaveFocus();
  });

  it('keep the text that the server refuses, and show it again with the error', async () => {
    vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('<p>I agree</p>');
    const { answer } = renderForm();
    await userEvent.type(field(), 'I agree');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await send();
    await answer(REFUSAL);

    expect(field()).toBeVisible();
    expect(field()).toHaveValue('I agree');
    expect(field()).toHaveAccessibleDescription(REFUSAL);
  });

  it('come after the text, and are as high as a finger needs', () => {
    render(
      <AppDataProvider>
        <CommentForm
          readers={null}
          communityCuid="c1"
          label="Reply"
          submitLabel="Reply"
          initialBody="@ada "
          onSubmit={vi.fn()}
          onCancel={vi.fn()}
        />
      </AppDataProvider>,
    );
    const text = screen.getByRole('textbox', { name: 'Reply' });
    for (const name of ['Cancel', 'Reply']) {
      const button = screen.getByRole('button', { name });
      expect(text.compareDocumentPosition(button)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
      expect(button).toHaveClass('max-md:h-11');
    }
  });
});
