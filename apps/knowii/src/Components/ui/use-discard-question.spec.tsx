import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vitest';
import { useDiscardQuestion } from './use-discard-question';

function Form({ hasWords, onLeave }: { hasWords: boolean; onLeave: () => void }) {
  const { leave, question } = useDiscardQuestion(hasWords, onLeave);
  return (
    <>
      <button type="button" onClick={leave}>
        Cancel
      </button>
      {question}
    </>
  );
}

it('leaves at once without words', async () => {
  const onLeave = vi.fn();
  render(<Form hasWords={false} onLeave={onLeave} />);
  await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  expect(onLeave).toHaveBeenCalledOnce();
  expect(screen.queryByRole('dialog')).toBeNull();
});

it('leaves after "Discard" once the question gave the focus back, so that the form can move it', async () => {
  const focused: (Element | null)[] = [];
  render(<Form hasWords onLeave={() => focused.push(document.activeElement)} />);
  const cancel = screen.getByRole('button', { name: 'Cancel' });
  await userEvent.click(cancel);
  await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
  await waitFor(() => expect(focused).toEqual([cancel]));
  expect(screen.queryByRole('dialog')).toBeNull();
});
