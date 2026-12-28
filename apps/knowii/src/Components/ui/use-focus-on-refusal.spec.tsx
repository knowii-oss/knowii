import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Collapsible } from './Collapsible';
import { focusFirstError, useFocusOnRefusal } from './use-focus-on-refusal';

const inView = vi.fn();

beforeEach(() => {
  Element.prototype.scrollIntoView = inView;
});
afterEach(() => {
  inView.mockClear();
});

function fieldsOf(html: string): HTMLElement {
  const form = document.createElement('form');
  form.innerHTML = html;
  document.body.replaceChildren(form);
  return form;
}
const byId = (id: string) => document.getElementById(id);

describe('focusFirstError', () => {
  afterEach(() => document.body.replaceChildren());

  it('gives the focus to the first field with an error, in the order of the page, and scrolls it to the middle', () => {
    focusFirstError(fieldsOf('<input id="a"><input id="b" aria-invalid="true"><textarea id="c" aria-invalid="true"></textarea>'));

    expect(byId('b')).toHaveFocus();
    expect(inView.mock.contexts).toEqual([byId('b')]);
    expect(inView).toHaveBeenCalledWith({ block: 'center' });
  });

  it('passes a disabled field: it cannot have the focus', () => {
    focusFirstError(fieldsOf('<input id="a" disabled aria-invalid="true"><input id="b" aria-invalid="true">'));

    expect(byId('b')).toHaveFocus();
  });

  it('passes a control that the keyboard cannot reach', () => {
    focusFirstError(fieldsOf('<div data-invalid="true"><button id="a" tabindex="-1"></button><button id="b"></button></div>'));

    expect(byId('b')).toHaveFocus();
  });

  it('passes a field that stays hidden', () => {
    const fields = fieldsOf('<textarea id="a" aria-invalid="true"></textarea><input id="b" aria-invalid="true">');
    // jsdom measures nothing
    Object.assign(byId('a') as HTMLElement, { checkVisibility: () => false });
    Object.assign(byId('b') as HTMLElement, { checkVisibility: () => true });

    focusFirstError(fields);

    expect(byId('b')).toHaveFocus();
  });

  it('moves the screen once: the focus itself does not scroll', () => {
    const fields = fieldsOf('<input id="a" aria-invalid="true">');
    const focus = vi.spyOn(byId('a') as HTMLElement, 'focus');

    focusFirstError(fields);

    expect(focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
  });

  it.each<[string, string]>([
    ['the field of the group with the error', '<input id="x"><input id="target" aria-invalid="true">'],
    ['the choice of the group', '<input type="radio" name="r" id="x"><input type="radio" name="r" id="target" checked>'],
    ['its first control', '<button id="x" disabled></button><input type="checkbox" id="target"><input type="checkbox">'],
  ])('for a group with an error, gives the focus to %s', (_name, html) => {
    focusFirstError(fieldsOf(`<input id="first"><fieldset data-invalid="true">${html}</fieldset>`));

    expect(byId('target')).toHaveFocus();
  });

  it('opens the closed section that holds the field', () => {
    render(
      <form data-testid="form">
        <Collapsible title="Social links">
          <input aria-label="GitHub" aria-invalid="true" />
        </Collapsible>
      </form>,
    );
    const field = screen.getByLabelText('GitHub');
    expect(field.closest('details')).not.toHaveAttribute('open');

    focusFirstError(screen.getByTestId('form'));

    expect(field.closest('details')).toHaveAttribute('open');
    expect(field).toHaveFocus();
  });

  it('moves nothing when no field has an error', () => {
    fieldsOf('<input id="a">');
    byId('a')?.focus();

    focusFirstError(document.querySelector('form'));
    focusFirstError(null);

    expect(byId('a')).toHaveFocus();
    expect(inView).not.toHaveBeenCalled();
  });
});

describe('useFocusOnRefusal', () => {
  let finish: () => void = () => undefined;
  let refuse: () => void = () => undefined;
  let giveError: () => void = () => undefined;

  function Form() {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(false);
    const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy });
    const save = () => {
      setBusy(true);
      finish = () => {
        setError(true);
        refused();
      };
    };
    refuse = refused;
    giveError = () => setError(true);
    return (
      <form ref={fields}>
        <input aria-label="Name" disabled={busy} aria-invalid={error || undefined} />
        <input aria-label="Other" onChange={() => setError(true)} />
        <button type="button" onClick={save}>
          Save
        </button>
        <button type="button" onClick={() => setBusy(false)}>
          End
        </button>
      </form>
    );
  }

  it('waits for the end of the save: the fields are disabled until then', async () => {
    render(<Form />);
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    act(() => finish());
    expect(screen.getByLabelText('Name')).not.toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'End' }));

    await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
  });

  it('gives the focus after each refusal, also with the same error', async () => {
    render(<Form />);
    for (let time = 1; time <= 2; time++) {
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
      act(() => finish());
      await userEvent.click(screen.getByRole('button', { name: 'End' }));

      await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
      expect(inView).toHaveBeenCalledTimes(time);
    }
  });

  it('finds an error that the form gives just after the refusal, in a later render', async () => {
    render(<Form />);

    act(() => refuse());
    act(() => giveError());

    await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
  });

  it('leaves the focus where the person types when an error comes without a refusal', async () => {
    render(<Form />);

    await userEvent.type(screen.getByLabelText('Other'), 'abc');

    expect(screen.getByLabelText('Name')).toBeInvalid();
    expect(screen.getByLabelText('Other')).toHaveFocus();
  });
});
