import { useState } from 'react';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { LoadError } from './LoadError';

describe('LoadError (#1588)', () => {
  let answer: () => void = () => undefined;

  function Members() {
    const [state, setState] = useState<'failed' | 'retrying' | 'ready'>('failed');
    answer = () => setState('ready');
    return (
      <>
        <h2 tabIndex={-1}>Members</h2>
        <input aria-label="Search" />
        {state === 'ready' ? (
          <p>Ada</p>
        ) : (
          <LoadError
            message="The members did not load."
            retrying={state === 'retrying'}
            onRetry={() => setState('retrying')}
            focusAfterLoad={() => screen.getByRole('heading')}
          />
        )}
      </>
    );
  }
  // The focus moves in a task after the render
  const listComes = async () => {
    act(() => answer());
    await act(() => new Promise((resolve) => setTimeout(resolve, 5)));
  };

  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
  });

  it('keeps the focus on "Try again" during the new try, then gives it to the title of the list', async () => {
    render(<Members />);
    const button = screen.getByRole('button', { name: 'Try again' });
    await userEvent.click(button);
    expect(button).toHaveFocus();
    expect(button).toHaveAttribute('aria-busy', 'true');

    await listComes();
    expect(screen.getByText('Ada')).toBeInTheDocument();
    expect(screen.getByRole('heading')).toHaveFocus();
  });

  it('leaves the focus in the field where the person went during the new try', async () => {
    render(<Members />);
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await userEvent.click(screen.getByRole('textbox', { name: 'Search' }));

    await listComes();
    expect(screen.getByText('Ada')).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Search' })).toHaveFocus();
  });
});
