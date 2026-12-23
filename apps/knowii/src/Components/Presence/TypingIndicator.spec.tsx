import { expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { TypingIndicator } from './TypingIndicator';

// jsdom has no layout: the class is what a test can see
it('says who is typing, and breaks a long name', () => {
  render(<TypingIndicator typists={[{ cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null }]} />);

  const line = screen.getByText(/Ada Lovelace/);
  expect(line).toHaveAttribute('aria-live', 'polite');
  expect(line).toHaveClass('wrap-anywhere');
});
