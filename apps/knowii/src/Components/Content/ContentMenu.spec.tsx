import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ReportActions, ReportTarget } from '@/Components/Reports/report-context';
import { ReportContext } from '@/Components/Reports/report-context';
import { menuButton, menuEntries } from '@/test-utils/content-menu';
import type { ContentMenuProps } from './ContentMenu';
import { ContentMenu, contentMenuButton } from './ContentMenu';

const target: ReportTarget = { kind: 'comment', cuid: 'k1', author: { name: 'Bruno', username: 'bruno' } };
const report = vi.fn<ReportActions['report']>();
const copy = vi.fn();
const edit = vi.fn();
const remove = vi.fn();
const item = 'the comment by Bruno';

function show(props: Partial<ContentMenuProps> = {}, canReport = true) {
  return render(
    <ReportContext.Provider value={{ canReport: () => canReport, report }}>
      <main id="item">
        <ContentMenu
          label={`More actions for ${item}`}
          actions={[
            { label: 'Copy the link', icon: null, onSelect: copy },
            { label: 'Edit', icon: null, onSelect: edit },
          ]}
          report={target}
          onDelete={remove}
          {...props}
        />
      </main>
    </ReportContext.Provider>,
  );
}

describe('the one menu of an item (#1584)', () => {
  beforeEach(() => vi.clearAllMocks());

  it('holds the actions in their order, then the report, then a line and "Delete"', async () => {
    show();
    expect(await menuEntries(item)).toEqual(['Copy the link', 'Edit', 'Report this comment', 'Delete']);

    await userEvent.click(menuButton(item));
    const line = await screen.findByRole('separator');
    // Only its icon is red: on the active entry, the word would be too weak in that color (#1602)
    const last = screen.getByRole('menuitem', { name: 'Delete' });
    expect(last).toHaveClass('text-primary');
    expect(last).not.toHaveClass('text-danger-text');
    expect(last.querySelector('svg')).toHaveClass('text-danger-text');
    expect(line.compareDocumentPosition(screen.getByRole('menuitem', { name: 'Delete' }))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(line.compareDocumentPosition(screen.getByRole('menuitem', { name: 'Report this comment' }))).toBe(
      Node.DOCUMENT_POSITION_PRECEDING,
    );
  });

  it('leaves out what is not for this reader', async () => {
    show({ actions: [false, { label: 'Edit', icon: null, onSelect: edit }], onDelete: undefined }, false);
    expect(await menuEntries(item)).toEqual(['Edit']);
  });

  it('has no line above "Delete" when it is the only entry', async () => {
    show({ actions: [], report: undefined });
    await userEvent.click(menuButton(item));
    expect(await screen.findByRole('menuitem', { name: 'Delete' })).toBeInTheDocument();
    expect(screen.queryByRole('separator')).toBeNull();
  });

  it('shows nothing without an entry', () => {
    show({ actions: [false], onDelete: undefined }, false);
    expect(screen.queryByRole('button')).toBeNull();
    expect(contentMenuButton(document.getElementById('item'))).toBeNull();
  });

  it('works with the keyboard alone, and the focus comes back to its button', async () => {
    show();
    const button = menuButton(item);
    expect(contentMenuButton(document.getElementById('item'))).toBe(button);
    button.focus();

    await userEvent.keyboard('{Enter}');
    await screen.findByRole('menu');
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(button).toHaveFocus());

    await userEvent.keyboard('{Enter}');
    await screen.findByRole('menu');
    await userEvent.keyboard('{End}{Enter}');
    expect(remove).toHaveBeenCalledOnce();
    await waitFor(() => expect(button).toHaveFocus());
  });

  it('gives its button to the report, so that the focus comes back to it after the dialog', async () => {
    show();
    await userEvent.click(menuButton(item));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Report this comment' }));
    expect(report).toHaveBeenCalledExactlyOnceWith(target, menuButton(item));
  });

  it('has no automated violation (axe), open', async () => {
    show();
    await userEvent.click(menuButton(item));
    await screen.findByRole('menu');
    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});
