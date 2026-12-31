import { StrictMode, useState } from 'react';
import { DialogPanel, DialogTitle, Transition } from '@headlessui/react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it } from 'vitest';
import { PanelRoot } from './PanelRoot';

const seen: string[] = [];
const says = (name: string) => () => {
  seen.push(`${name}: ${document.activeElement?.textContent ?? ''}, ${document.querySelectorAll('[role=dialog]').length} left`);
};

function Page({ hasSecond = false }: { hasSecond?: boolean }) {
  const [isOpen, setIsOpen] = useState(false);
  const [isAsking, setIsAsking] = useState(false);
  return (
    <>
      <button type="button" onClick={() => setIsOpen(true)}>
        Open
      </button>
      <Transition show={isOpen}>
        <PanelRoot onClose={() => setIsOpen(false)} onGone={says('window')}>
          <DialogPanel>
            <DialogTitle>A window</DialogTitle>
            <button type="button" onClick={() => (hasSecond ? setIsAsking(true) : setIsOpen(false))}>
              Close
            </button>
            <Transition show={isAsking}>
              <PanelRoot onClose={() => setIsAsking(false)} onGone={says('question')}>
                <DialogPanel>
                  <DialogTitle>A question</DialogTitle>
                  <button
                    type="button"
                    onClick={() => {
                      setIsAsking(false);
                      setIsOpen(false);
                    }}
                  >
                    Discard
                  </button>
                </DialogPanel>
              </PanelRoot>
            </Transition>
          </DialogPanel>
        </PanelRoot>
      </Transition>
    </>
  );
}

it('says that a window is gone once, after the focus is back, and not at its start', async () => {
  seen.length = 0;
  render(
    <StrictMode>
      <Page />
    </StrictMode>,
  );
  await userEvent.click(screen.getByRole('button', { name: 'Open' }));
  await screen.findByRole('dialog');
  await new Promise((done) => setTimeout(done, 50));
  expect(seen).toEqual([]);
  await userEvent.click(screen.getByRole('button', { name: 'Close' }));
  await waitFor(() => expect(seen).toEqual(['window: Open, 0 left']));
});

it('says it for each of two windows that close together', async () => {
  seen.length = 0;
  render(<Page hasSecond />);
  await userEvent.click(screen.getByRole('button', { name: 'Open' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Close' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
  await waitFor(() => expect(seen).toHaveLength(2));
  expect(seen.map((one) => one.split(':')[0]).sort()).toEqual(['question', 'window']);
  await waitFor(() => expect(screen.getByRole('button', { name: 'Open' })).toHaveFocus());
});

it('gives the opener a focus that is lost, also when the page itself can have it', async () => {
  document.body.tabIndex = -1;
  try {
    render(<Page />);
    await userEvent.click(screen.getByRole('button', { name: 'Open' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await new Promise((done) => setTimeout(done, 50));
    expect(screen.getByRole('button', { name: 'Open' })).toHaveFocus();
  } finally {
    document.body.removeAttribute('tabindex');
  }
});
