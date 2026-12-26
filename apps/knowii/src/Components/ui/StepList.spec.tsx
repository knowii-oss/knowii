import { describe, expect, it } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import type { StepListItem } from './StepList';
import { StepList } from './StepList';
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
});
