import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ConfirmDialog } from './ConfirmDialog';
import { neighbourOf, useFocusAfterRemoval } from './use-focus-after-removal';

function Harness({ initial }: { initial: string[] }) {
  const [names, setNames] = useState(initial);
  const [asking, setAsking] = useState<string | null>(null);
  const focus = useFocusAfterRemoval(() => document.getElementById('names-title'));
  return (
    <>
      <h2 id="names-title" tabIndex={-1}>
        Names
      </h2>
      <ul>
        {names.map((name) => (
          <li key={name} {...focus.rowProps(name)} aria-label={name}>
            <button type="button" onClick={() => setAsking(name)}>{`Remove ${name}`}</button>
          </li>
        ))}
      </ul>
      <ConfirmDialog
        open={asking !== null}
        onClose={() => setAsking(null)}
        onAfterClose={focus.onAfterClose}
        title="Remove it?"
        confirmLabel="Remove"
        onConfirm={() => {
          focus.removed(neighbourOf(names, asking ?? ''));
          setNames((current) => current.filter((name) => name !== asking));
          setAsking(null);
        }}
      />
    </>
  );
}

async function answer(name: string, button: string) {
  await userEvent.click(screen.getByRole('button', { name: `Remove ${name}` }));
  await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: button }));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
}

describe('useFocusAfterRemoval (#1577)', () => {
  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
  });

  it('gives the focus to the next row, then to the row before, then to the title', async () => {
    render(<Harness initial={['Ada', 'Bob', 'Cleo']} />);

    await answer('Bob', 'Remove');
    await waitFor(() => expect(screen.getByRole('listitem', { name: 'Cleo' })).toHaveFocus());
    await answer('Cleo', 'Remove');
    await waitFor(() => expect(screen.getByRole('listitem', { name: 'Ada' })).toHaveFocus());
    await answer('Ada', 'Remove');
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Names' })).toHaveFocus());
  });

  it('leaves the focus on the button of the row after "Cancel"', async () => {
    render(<Harness initial={['Ada', 'Bob']} />);

    await answer('Ada', 'Cancel');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Remove Ada' })).toHaveFocus());
  });
});
