import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { StepListItem } from './StepList';
import { StepList } from './StepList';
import { badgesWith } from '../../test-utils/badges';
import type { ToolkitLinkProps } from './ToolkitContext';
import { ToolkitProvider } from './ToolkitContext';

const open = (id: string): StepListItem => ({ id, title: `Step ${id}`, href: `/${id}` });

function show(props: Partial<Parameters<typeof StepList>[0]>) {
  return render(
    <>
      <h2 id="heading">Steps</h2>
      <StepList items={[open('a')]} aria-labelledby="heading" {...props} />
    </>,
  );
}

describe('StepList', () => {
  it('gives a number to each step to do, a lock in place of the number of a closed one, and none to an optional one', () => {
    show({ items: [open('a'), { id: 'b', title: 'Closed' }, open('c')], optionalItems: [open('d')] });

    const marks = screen.getAllByRole('listitem', { hidden: true }).map((row) => row.querySelector('span[aria-hidden="true"]'));
    expect(marks.map((mark) => mark?.textContent)).toEqual(['1', '', '3', '']);
    expect(marks.map((mark) => mark?.querySelector('svg') !== null)).toEqual([false, true, false, false]);
  });

  it('ends an open row with a chevron, a row that leaves the application with an arrow, and a closed one with nothing', () => {
    show({ items: [open('a'), { ...open('b'), href: 'https://example.com', external: true }, { id: 'c', title: 'Closed' }] });

    const shapes = screen.getAllByRole('listitem').map((row) => row.lastElementChild?.querySelector('path')?.getAttribute('d') ?? null);
    expect(shapes[0]).toBeTruthy();
    expect(shapes[1]).toBeTruthy();
    expect(shapes[1]).not.toBe(shapes[0]);
    expect(shapes[2]).toBeNull();
  });

  it('gives a text of a person its direction on the text, never on the line', () => {
    show({
      items: [
        { ...open('a'), note: 'رشته' },
        { id: 'b', title: 'مغلق', wayIn: { label: 'How to get access', of: 'نادي', href: '/x' } },
      ],
    });

    for (const text of ['Step a', 'رشته', 'مغلق', 'نادي']) {
      expect(screen.getByText(text).closest('[dir="auto"]')?.tagName).not.toBe('P');
      expect(screen.getByText(text).closest('[dir="auto"]')).not.toBeNull();
    }
  });

  it('has one link in an open step, whose name is the title, and none in a closed step', () => {
    show({
      items: [
        { ...open('a'), about: 'Lesson, 10 min' },
        { id: 'b', title: 'Closed', about: 'Page', closedNote: 'Not open for you yet' },
      ],
    });

    const [first, second] = screen.getAllByRole('listitem') as [HTMLElement, HTMLElement];
    expect(within(first).getAllByRole('link')).toHaveLength(1);
    expect(within(first).getByRole('link', { name: 'Step a' })).toHaveAttribute('href', '/a');
    expect(within(second).queryByRole('link')).toBeNull();
    expect(second.querySelector('button, [aria-disabled]')).toBeNull();
    expect(second).toHaveTextContent('ClosedPageNot open for you yet');
  });

  it('has a label after what the step is, which reads as one more part of it', () => {
    show({
      items: [
        { ...open('a'), about: 'Lesson, 10 min', label: 'Free preview' },
        { ...open('b'), label: 'Free preview' },
      ],
    });

    const [first, second] = screen.getAllByRole('listitem');
    expect(first).toHaveTextContent('Step aLesson, 10 min, Free preview');
    expect(second).toHaveTextContent('Step bFree preview');
    // Its border shows without a color
    expect(within(first as HTMLElement).getByText('Free preview').parentElement?.className).toMatch(/\bborder\b/);
  });

  it('says to a screen reader why a step is closed when the row does not show it, and never on an open step (#1867)', () => {
    show({
      items: [
        { ...open('a'), closedAside: 'not open for you yet' },
        { id: 'b', title: 'Closed', closedAside: 'not open for you yet' },
      ],
    });

    const [first, second] = screen.getAllByRole('listitem') as [HTMLElement, HTMLElement];
    expect(first).not.toHaveTextContent('not open');
    expect(second).toHaveTextContent('Closed (not open for you yet)');
    expect(within(second).getByText('(not open for you yet)')).toHaveClass('sr-only');
  });

  it('uses the link of the application inside it, and a plain link for a page outside', () => {
    const AppLink = ({ href, children }: ToolkitLinkProps) => (
      <a href={href} data-app="">
        {children}
      </a>
    );
    render(
      <ToolkitProvider linkComponent={AppLink}>
        <h2 id="heading">Steps</h2>
        <StepList
          aria-labelledby="heading"
          items={[
            open('a'),
            { ...open('b'), href: 'https://example.com', external: true },
            { id: 'c', title: 'Closed', wayIn: { label: 'How to get access', of: 'Seed club', href: '/locked' } },
          ]}
        />
      </ToolkitProvider>,
    );

    expect(screen.getAllByRole('link').map((link) => 'app' in link.dataset)).toEqual([true, false, true]);
  });

  it('shows no empty list and no empty fold', () => {
    const { container, rerender } = show({ items: [open('a')] });
    expect(container.querySelector('details')).toBeNull();
    rerender(<StepList items={[]} optionalItems={[open('b')]} aria-labelledby="heading" />);
    expect(container.querySelector('ol')).toBeNull();
    expect(container.querySelector('details')).not.toHaveAttribute('open');
  });

  it('marks a step at its number: a button beside the link, never in it, whose name says what a press does', async () => {
    const onMark = vi.fn();
    show({
      items: [
        { ...open('a'), onMark },
        { ...open('b'), done: true, onMark },
        { id: 'c', title: 'Closed', done: true, onMark },
      ],
    });

    const mark = screen.getByRole('button', { name: 'Mark as done: Step a' });
    expect(mark.closest('a')).toBeNull();
    expect(mark).toHaveClass('size-11');
    await userEvent.dblClick(mark);
    expect(onMark.mock.calls).toEqual([[true]]);
    await userEvent.click(screen.getByRole('button', { name: 'Undo: Step b' }));
    await userEvent.click(screen.getByRole('button', { name: 'Undo: Closed' }));
    expect(onMark.mock.calls).toEqual([[true], [false], [false]]);
    expect(screen.getByRole('link', { name: 'Step b' }).closest('li')).toHaveTextContent('Step b (done)');
  });

  it('says the next step and a new one with a word, and a done step is not new any more', () => {
    show({
      items: [
        { ...open('a'), isNext: true, isNew: true },
        { ...open('b'), isNew: true },
        { ...open('c'), isNew: true, done: true },
      ],
    });

    const rows = screen.getAllByRole('listitem');
    expect(rows.map((row) => row.getAttribute('aria-current'))).toEqual(['step', null, null]);
    expect(rows.map((row) => /Next|New/.exec(row.textContent)?.[0])).toEqual(['Next', 'New', undefined]);
    // Both are for you, now: the filled label (#1602)
    for (const badge of [...badgesWith('Next', rows[0]), ...badgesWith('New', rows[1])]) {
      expect(badge).toHaveClass('bg-secondary');
    }
    expect(badgesWith('Next').length * badgesWith('New').length).toBeGreaterThan(0);
    expect(rows.map((row) => row.id)).toEqual(['step-a', 'step-b', 'step-c']);
  });

  it('says what is new in the next step in the place of "Next": the bar says that it is the next one (#1602)', () => {
    show({ items: [{ ...open('a'), isNext: true, newLabel: '1 new lesson' }] });

    const row = screen.getByRole('listitem');
    expect(row).toHaveAttribute('aria-current', 'step');
    expect(badgesWith('1 new lesson', row).length).toBeGreaterThan(0);
    expect(badgesWith('Next', row)).toEqual([]);
  });

  it('has the place of a hint before its words, so that a screen reader speaks them', () => {
    const { rerender } = render(<StepList items={[{ ...open('a'), onMark: () => undefined }]} aria-labelledby="heading" />);
    const place = screen.getByRole('status');
    expect(place).toBeEmptyDOMElement();

    rerender(<StepList items={[{ ...open('a'), onMark: () => undefined, hint: 'Did it?' }]} aria-labelledby="heading" />);
    expect(screen.getByRole('status')).toBe(place);
    expect(place).toHaveTextContent('Did it?');
  });
});
