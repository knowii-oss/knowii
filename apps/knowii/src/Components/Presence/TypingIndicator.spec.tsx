import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { TypingIndicator } from './TypingIndicator';

const LONG_NAME = 'Ada Lovelace '.repeat(8).trim();

function renderLine(...names: string[]) {
  const { container } = render(
    <TypingIndicator typists={names.map((name, index) => ({ cuid: `u${index}`, name, username: `u${index}`, avatar_url: null }))} />,
  );
  return container.firstElementChild as HTMLElement;
}

// jsdom has no layout: the classes are what a test can see
describe('TypingIndicator (#1187)', () => {
  it('says who is typing in a polite live region, and reads the whole line at each change', () => {
    const line = renderLine('Ada');

    expect(line).toHaveTextContent('Ada is typing…');
    expect(line).toHaveAttribute('aria-live', 'polite');
    expect(line).toHaveAttribute('aria-atomic', 'true');
  });

  it('is empty and keeps its height when nobody types', () => {
    const line = renderLine();

    expect(line).toBeEmptyDOMElement();
    expect(line).toHaveClass('min-h-5', 'shrink-0');
  });

  it.each([
    { names: [LONG_NAME], text: `${LONG_NAME} is typing…`, shortened: [LONG_NAME], words: [' is typing…'] },
    {
      names: [LONG_NAME, 'Bob'],
      text: `${LONG_NAME} and Bob are typing…`,
      shortened: [LONG_NAME, 'Bob'],
      words: [' and ', ' are typing…'],
    },
    { names: [LONG_NAME, 'Bob', 'Cleo'], text: 'Several people are typing…', shortened: [], words: ['Several people are typing…'] },
  ])('shortens a long name, never the words: "$text"', ({ names, text, shortened, words }) => {
    const line = renderLine(...names);

    expect(line.textContent).toBe(text);
    // A name gives its room to the words, and a short name next to a long one stays whole
    expect(line).toHaveClass('grid', 'grid-cols-[minmax(0,auto)_auto_minmax(0,auto)_auto]', 'justify-start');
    const parts = [...line.children];
    expect(parts.filter((part) => part.classList.contains('truncate')).map((part) => part.textContent)).toEqual(shortened);
    // A name has its own direction of writing: a right-to-left name keeps its beginning
    parts.filter((part) => part.classList.contains('truncate')).forEach((part) => expect(part).toHaveAttribute('dir', 'auto'));
    const others = parts.filter((part) => !part.classList.contains('truncate'));
    expect(others.map((part) => part.textContent)).toEqual(words);
    // The words keep the spaces around the names. A line without a name can wrap when the text is very large
    others.forEach((part) => expect(part).toHaveClass('whitespace-pre', 'only:whitespace-normal'));
  });
});
