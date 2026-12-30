import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { SPACE_CONTENT_ID } from '@/Components/SkipLink';
import { RETURN_DELAY_MS } from '@/Components/ui/use-return-focus';
import { focusNewPage } from './page-title';

/*
 * The focus after a change of page. main.spec.tsx has the changes of page themselves
 */
afterEach(() => vi.useRealTimers());

describe('focusNewPage', () => {
  it('gives the focus to the title, or to the content of a page without one', () => {
    const { rerender } = render(
      <main>
        <h1>Plans</h1>
      </main>,
    );
    focusNewPage();
    expect(screen.getByRole('heading', { name: 'Plans' })).toHaveFocus();

    rerender(<main>No title</main>);
    focusNewPage();
    const main = screen.getByRole('main');
    expect(main).toHaveFocus();

    // For this one time: a click on a text of the page never gives it the focus
    main.blur();
    expect(main).not.toHaveAttribute('tabindex');
  });

  it('gives the focus to the title of the part that the address names (#1580)', () => {
    window.history.replaceState(null, '', '#team-title');
    render(
      <main>
        <h1>About the garden</h1>
        <h2>
          <span id="team-title">Team</span>
        </h2>
        <p id="not-a-title">Text</p>
      </main>,
    );
    focusNewPage();
    expect(screen.getByRole('heading', { name: 'Team' })).toHaveFocus();

    // Only a title: a text or an address without a place leaves the title of the page
    for (const hash of ['#not-a-title', '#nowhere']) {
      window.history.replaceState(null, '', hash);
      (document.activeElement as HTMLElement).blur();
      focusNewPage();
      expect(screen.getByRole('heading', { name: 'About the garden' })).toHaveFocus();
    }
    window.history.replaceState(null, '', window.location.pathname);
  });

  it('leaves the focus to a place that the new page chose', () => {
    render(
      <main>
        <h1>Sign in</h1>
        <input aria-label="Email" autoFocus />
      </main>,
    );
    focusNewPage();
    expect(screen.getByRole('textbox', { name: 'Email' })).toHaveFocus();
  });

  it('takes the focus from the navigation of the spaces, which is in the content of the page and stays', () => {
    render(
      <main>
        <a href="/plans">Plans</a>
        <div id={SPACE_CONTENT_ID}>
          <h1>Space plans</h1>
        </div>
      </main>,
    );
    screen.getByRole('link').focus();
    focusNewPage();
    expect(screen.getByRole('heading')).toHaveFocus();
  });

  it('waits for a menu that closes, and leaves the focus in a dialog that stays open', () => {
    vi.useFakeTimers();
    const { container } = render(
      <main>
        <h1>Plans</h1>
      </main>,
    );
    const title = screen.getByRole('heading');
    container.setAttribute('inert', '');
    focusNewPage();
    vi.advanceTimersByTime(RETURN_DELAY_MS);
    expect(title).not.toHaveFocus();
    container.removeAttribute('inert');
    vi.advanceTimersByTime(100);
    expect(title).toHaveFocus();

    title.blur();
    container.setAttribute('inert', '');
    focusNewPage();
    vi.advanceTimersByTime(1000);
    expect(title).not.toHaveFocus();
  });

  it('comes after a menu that is closing, which gives the focus back to its button', () => {
    vi.useFakeTimers();
    render(
      <main>
        <button>Spaces</button>
        <div id={SPACE_CONTENT_ID}>
          <h1>Plans</h1>
        </div>
      </main>,
    );
    // The menu, during its transition: the page is not inert any more
    const menu = document.body.appendChild(document.createElement('div'));
    menu.setAttribute('role', 'dialog');
    focusNewPage();
    // The menu is gone: Headless UI gives the focus back
    vi.advanceTimersByTime(RETURN_DELAY_MS - 50);
    menu.remove();
    screen.getByRole('button', { name: 'Spaces' }).focus();
    vi.advanceTimersByTime(100);
    expect(screen.getByRole('heading')).toHaveFocus();
  });

  it('does nothing for a page that the person left meanwhile', () => {
    vi.useFakeTimers();
    const { container } = render(
      <main>
        <h1>Plans</h1>
      </main>,
    );
    container.setAttribute('inert', '');
    const stop = focusNewPage();
    stop();
    container.removeAttribute('inert');
    vi.advanceTimersByTime(1000);
    expect(screen.getByRole('heading')).not.toHaveFocus();
  });
});
