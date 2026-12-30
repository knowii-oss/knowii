import { useEffect } from 'react';
import type { ToastMessage } from '@knowii/common';
import {
  actionFailed,
  actionWorked,
  AppDataProvider,
  DEFAULT_TOAST_LIFE,
  MAX_VISIBLE_FAILURES,
  MAX_VISIBLE_TOASTS,
  useAppData,
} from '@knowii/common';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Dialog } from './Dialog';
import { Toaster } from './Toaster';

const closed = vi.fn();

function Page() {
  const { showToast } = useAppData();
  return (
    <Dialog open onClose={closed} title="New space group">
      <input aria-label="Name" defaultValue="Courses" />
      <button type="button" onClick={() => showToast({ severity: 'error', summary: 'We could not create the space group. Try again.' })}>
        Create
      </button>
    </Dialog>
  );
}

describe('a message beside an open dialog', () => {
  it('goes away with a press on its button, and the dialog stays with what the person wrote', async () => {
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <Toaster />
        <Page />
      </AppDataProvider>,
    );
    await user.click(screen.getByRole('button', { name: 'Create' }));

    await user.click(await screen.findByRole('button', { name: 'Dismiss notification' }));

    expect(screen.queryByRole('button', { name: 'Dismiss notification' })).toBeNull();
    expect(closed).not.toHaveBeenCalled();
    expect(screen.getByLabelText('Name')).toHaveValue('Courses');
  });
});

describe('a message about a failure', () => {
  const FAILURE = 'We could not save the post. Try again.';
  let showToast: (message: ToastMessage) => void = () => undefined;

  function Capture() {
    const { showToast: show } = useAppData();
    useEffect(() => {
      showToast = show;
    }, [show]);
    return null;
  }
  const say = (message: ToastMessage) => act(() => showToast(message));
  const texts = () =>
    within(screen.getByRole('region', { name: 'Status messages' }))
      .queryAllByRole('listitem')
      .map((item) => item.textContent);

  beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    render(
      <AppDataProvider>
        <Toaster />
        <Capture />
      </AppDataProvider>,
    );
  });
  afterEach(() => vi.useRealTimers());

  it('stays until the person closes it, also with a time, and a message about a success goes away', () => {
    say({ severity: 'error', summary: FAILURE, life: 10 });
    say({ severity: 'success', summary: 'Link copied' });

    act(() => vi.advanceTimersByTime(DEFAULT_TOAST_LIFE + 1));
    expect(texts()).toEqual([FAILURE]);
    act(() => vi.advanceTimersByTime(DEFAULT_TOAST_LIFE * 100));
    expect(texts()).toEqual([FAILURE]);

    act(() => screen.getByRole('button', { name: 'Dismiss notification' }).click());
    expect(texts()).toEqual([]);
  });

  it('goes when the same action works, and not when another one does', () => {
    actionFailed('put /posts/1', [FAILURE]);
    say({ severity: 'error', summary: FAILURE });

    act(() => actionWorked('put /posts/2'));
    expect(texts()).toEqual([FAILURE]);
    act(() => actionWorked('put /posts/1'));
    expect(texts()).toEqual([]);
  });

  it('goes when each action that failed with its words works', () => {
    actionFailed('put /posts/1', [FAILURE]);
    say({ severity: 'error', summary: FAILURE });
    actionFailed('put /posts/2', [FAILURE]);
    say({ severity: 'error', summary: FAILURE });
    expect(texts()).toEqual([FAILURE]);

    act(() => actionWorked('put /posts/2'));
    expect(texts()).toEqual([FAILURE]);
    act(() => actionWorked('put /posts/1'));
    expect(texts()).toEqual([]);
  });

  it('goes with the action that it names, when it has words of its own, or the words of the failure in its second line', () => {
    say({ severity: 'error', summary: 'The program did not move.', failedAction: 'put /order' });
    actionFailed('put /step', ['No answer']);
    say({ severity: 'error', summary: 'Step 1 is not marked.', detail: 'No answer' });
    expect(texts()).toHaveLength(2);

    act(() => actionWorked('put /order'));
    act(() => actionWorked('put /step'));
    expect(texts()).toEqual([]);
  });

  it('takes the place of the one of the try before, also with other words', () => {
    actionFailed('put /posts/1', [FAILURE]);
    say({ severity: 'error', summary: FAILURE });
    actionFailed('put /posts/1', ['Too many tries.']);
    say({ severity: 'error', summary: 'Too many tries.' });
    expect(texts()).toEqual(['Too many tries.']);
  });

  it('takes the place of the same one, and a screen reader says it one time for each failure', async () => {
    say({ severity: 'error', summary: FAILURE });
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(FAILURE));
    const first = screen.getByRole('alert');

    say({ severity: 'error', summary: FAILURE });

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(FAILURE));
    expect(screen.getByRole('alert')).not.toBe(first);
    expect(texts()).toEqual([FAILURE]);
  });

  it('shows its text at once, and the same text moves into the live region, so that a selection in it stays', async () => {
    say({ severity: 'error', summary: FAILURE, detail: 'Try again.' });
    const text = screen.getByText(FAILURE);
    expect(screen.getByRole('alert')).toBeEmptyDOMElement();
    document.getSelection()?.setBaseAndExtent(text.firstChild as Node, 3, text.firstChild as Node, 12);

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(`${FAILURE}Try again.`));
    expect(screen.getByRole('alert')).toContainElement(text);
    expect(screen.getAllByText(FAILURE)).toEqual([text]);
    expect(String(document.getSelection())).toBe('could not');
  });

  it('leaves no timer behind when the page goes away before its text is in the live region', () => {
    say({ severity: 'error', summary: FAILURE });
    say({ severity: 'success', summary: 'Link copied' });
    expect(vi.getTimerCount()).toBeGreaterThan(0);

    cleanup();

    expect(vi.getTimerCount()).toBe(0);
  });

  it('has a limit, the newest stay, and a message about a success pushes none away', () => {
    for (let index = 1; index <= MAX_VISIBLE_FAILURES + 1; index += 1) {
      say({ severity: 'error', summary: `Failure ${index}` });
    }
    expect(texts()).toEqual(['Failure 2', 'Failure 3', 'Failure 4']);

    for (let index = 1; index <= MAX_VISIBLE_TOASTS; index += 1) {
      say({ severity: 'success', summary: `Saved ${index}` });
    }
    expect(texts()).toEqual(['Failure 2', 'Failure 3', 'Failure 4', 'Saved 4', 'Saved 5']);
  });
});

/*
 * jsdom has no layout: the test gives each element its place
 */
describe('the place of a message', () => {
  const place = (element: Element, top: number, height: number, left = 0, width = 360) =>
    vi.spyOn(element, 'getBoundingClientRect').mockImplementation(() => {
      const moved = element.tagName === 'LI' ? Number.parseFloat(region().style.translate.split(' ')[1] ?? '0') : 0;
      return new DOMRect(left, top + moved, width, height);
    });
  const region = () => screen.getByRole('region', { name: 'Status messages' });

  function Form() {
    const { showToast } = useAppData();
    return (
      <>
        <form id="names" onSubmit={(event) => event.preventDefault()}>
          <input aria-label="Name" />
        </form>
        {/* As in a dialog: the button is outside its form */}
        <button type="submit" form="names" onClick={() => showToast({ severity: 'error', summary: 'We could not save it. Try again.' })}>
          Save
        </button>
        <button type="button">Another</button>
      </>
    );
  }

  it('is off the button that the person pressed, and off the one that sends the field with the focus', async () => {
    vi.stubGlobal('innerHeight', 740);
    render(
      <AppDataProvider>
        <Toaster />
        <Form />
      </AppDataProvider>,
    );
    const save = screen.getByRole('button', { name: 'Save' });
    place(save, 680, 40);
    place(screen.getByLabelText('Name'), 100, 40);

    await userEvent.click(save);
    const message = (await screen.findByText('We could not save it. Try again.')).closest('li') as HTMLElement;
    place(message, 650, 74);
    act(() => save.focus());
    act(() => void document.dispatchEvent(new Event('scroll')));
    expect(region().style.translate).toBe('0px -52px');

    act(() => screen.getByLabelText('Name').focus());
    expect(region().style.translate).toBe('0px -632px');

    // The page scrolls and the button is not under the message any more
    place(save, 300, 40);
    act(() => void document.dispatchEvent(new Event('scroll')));
    expect(region().style.translate).toBe('');

    // The focus is in the field, and the button of its form comes under the message
    act(() => screen.getByLabelText('Name').focus());
    expect(region().style.translate).toBe('');
    place(save, 680, 40);
    act(() => void document.dispatchEvent(new Event('scroll')));
    expect(region().style.translate).toBe('0px -632px');

    // The focus comes to a control under the message: the message is away at once
    const other = screen.getByRole('button', { name: 'Another' });
    place(other, 100, 40);
    act(() => other.focus());
    expect(region().style.translate).toBe('');
    act(() => save.focus());
    expect(region().style.translate).toBe('0px -52px');
    vi.unstubAllGlobals();
  });
});
