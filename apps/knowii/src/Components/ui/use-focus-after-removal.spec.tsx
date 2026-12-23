import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ConfirmDialog } from './ConfirmDialog';
import { neighbourOf, useFocusAfterRemoval } from './use-focus-after-removal';
import { RETURN_DELAY_MS } from './use-return-focus';

// `gone`: the name that another person removed
function Harness({ initial, gone }: { initial: string[]; gone?: string }) {
  const [kept, setNames] = useState(initial);
  const names = kept.filter((name) => name !== gone);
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
    // The look for a lost focus comes after: the focus is not lost, so it stays
    await new Promise((resolve) => setTimeout(resolve, 2 * RETURN_DELAY_MS));
    expect(screen.getByRole('button', { name: 'Remove Ada' })).toHaveFocus();
  });

  it('forgets a removal once it moved the focus: "Cancel" on a later question goes back to its button', async () => {
    render(<Harness initial={['Ada', 'Bob', 'Cleo']} />);

    await answer('Ada', 'Remove');
    await waitFor(() => expect(screen.getByRole('listitem', { name: 'Bob' })).toHaveFocus());
    await answer('Cleo', 'Cancel');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Remove Cleo' })).toHaveFocus());
  });

  it('gives the focus to the title when the next row goes too while the question closes', async () => {
    const initial = ['Ada', 'Bob', 'Cleo'];
    const { rerender } = render(<Harness initial={initial} />);
    await userEvent.click(screen.getByRole('button', { name: 'Remove Bob' }));

    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Remove' }));
    rerender(<Harness initial={initial} gone="Cleo" />);
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Names' })).toHaveFocus());
  });

  it('gives the focus to the title after "Cancel" when another person removed the row meanwhile', async () => {
    const initial = ['Ada', 'Bob'];
    const { rerender } = render(<Harness initial={initial} />);
    await userEvent.click(screen.getByRole('button', { name: 'Remove Ada' }));
    const dialog = await screen.findByRole('dialog');

    rerender(<Harness initial={initial} gone="Ada" />);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Names' })).toHaveFocus());
  });
});

describe('neighbourOf (#1577)', () => {
  it('knows no neighbour of a key that is not in the list', () => {
    expect(neighbourOf(['Ada', 'Bob'], 'Cleo')).toBeUndefined();
    expect(neighbourOf([], 'Cleo')).toBeUndefined();
  });
});
