import { typingParts } from './presence.schema';

const textOf = (names: string[]) =>
  typingParts(names)
    .map((part) => part.text)
    .join('');

describe('typingParts (#1187)', () => {
  it('names one or two typists, and stays short for more', () => {
    expect(typingParts([])).toEqual([]);
    expect(textOf(['Ada'])).toBe('Ada is typing…');
    expect(textOf(['Ada', 'Bob'])).toBe('Ada and Bob are typing…');
    expect(textOf(['Ada', 'Bob', 'Cleo'])).toBe('Several people are typing…');
  });

  it('tells the names from the words', () => {
    const names = typingParts(['Ada', 'Bob']).filter((part) => part.isName);
    expect(names.map((part) => part.text)).toEqual(['Ada', 'Bob']);
    expect(typingParts(['Ada', 'Bob', 'Cleo']).some((part) => part.isName)).toBe(false);
  });
});
