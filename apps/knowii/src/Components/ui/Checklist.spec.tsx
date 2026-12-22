import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { Checklist } from './Checklist';

describe('Checklist', () => {
  it('shows a done step and a step to do with two shapes, not with a color alone', () => {
    render(
      <Checklist
        items={[
          { id: 'a', label: 'Choose your tools', done: true },
          { id: 'b', label: 'Prepare the soil', done: false },
          { id: 'c', label: 'Plant the first seeds', done: false },
        ]}
      />,
    );

    const shapes = screen.getAllByRole('listitem').map((item) => item.querySelector('svg path')?.getAttribute('d'));
    expect(shapes[0]).toBeTruthy();
    expect(shapes[1]).toBeTruthy();
    expect(shapes[0]).not.toBe(shapes[1]);
    expect(shapes[1]).toBe(shapes[2]);
  });
});
