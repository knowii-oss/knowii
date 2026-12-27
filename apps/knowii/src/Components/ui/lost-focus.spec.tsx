import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { focusWentAway } from './lost-focus';

function Page({ hasSteps }: { hasSteps: boolean }) {
  return (
    <main>
      <h1 tabIndex={-1}>A lesson</h1>
      <p>Take one idea at a time.</p>
      {hasSteps && <button type="button">Mark as done</button>}
    </main>
  );
}

describe('focusWentAway', () => {
  afterEach(cleanup);

  it('is true when the element with the focus is gone, until something else has the focus', () => {
    const { rerender } = render(<Page hasSteps />);
    screen.getByRole('button').focus();
    expect(focusWentAway()).toBe(false);

    rerender(<Page hasSteps={false} />);
    expect(focusWentAway()).toBe(true);

    screen.getByRole('heading').focus();
    expect(focusWentAway()).toBe(false);
  });

  it('is false for a person who only reads, also after they pressed a control and then the text', async () => {
    const { rerender } = render(<Page hasSteps />);
    await userEvent.click(screen.getByRole('button'));
    await userEvent.click(screen.getByText('Take one idea at a time.'));
    expect(document.body).toHaveFocus();

    rerender(<Page hasSteps={false} />);
    expect(focusWentAway()).toBe(false);
  });
});
