import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { CharacterCount } from './CharacterCount';

const liveText = (container: HTMLElement) => container.querySelector('[aria-live="polite"]')?.textContent;

describe('CharacterCount (#1421, design 6.4 point 8)', () => {
  it('says nothing while typing below 90 % of the limit, then the characters left', () => {
    const { container, rerender } = render(<CharacterCount id="c" length={89} max={100} />);
    expect(liveText(container)).toBe('');

    rerender(<CharacterCount id="c" length={90} max={100} />);
    expect(liveText(container)).toBe('10 characters left');

    rerender(<CharacterCount id="c" length={100} max={100} />);
    expect(liveText(container)).toBe('0 characters left');
  });

  it('keeps one live region from the start, so that its changes are heard', () => {
    const { container, rerender } = render(<CharacterCount id="c" length={0} max={10} />);
    const region = container.querySelector('[aria-live="polite"]');

    rerender(<CharacterCount id="c" length={9} max={10} />);

    expect(container.querySelector('[aria-live="polite"]')).toBe(region);
  });

  it('says a count over the limit in words, not only in color', () => {
    const { container } = render(<CharacterCount id="c" length={12} max={10} />);

    expect(container.querySelector('#c')).toHaveTextContent('12 / 10 (too long)');
    expect(liveText(container)).toBe('2 characters too many');
  });

  it('keeps the count and the characters left apart in the description of the field', () => {
    render(
      <>
        <input aria-label="Title" aria-describedby="c" />
        <CharacterCount id="c" length={95} max={100} />
      </>,
    );

    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveAccessibleDescription('95 of 100 characters. 5 characters left');
  });
});
