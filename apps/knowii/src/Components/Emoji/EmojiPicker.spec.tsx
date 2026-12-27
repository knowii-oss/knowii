import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { knowiiApiClient } from '@knowii/common';
import { EmojiPicker } from './EmojiPicker';

describe('the search of the emoji picker', () => {
  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.users, 'frequentEmoji').mockResolvedValue({ ok: true, message: '', data: [] });
  });
  afterEach(() => vi.restoreAllMocks());

  // The real list of the picker
  it.each([
    ['heart', /^heart/],
    ['Heart', /^heart/],
    ['red heart', /^red heart$/],
    ['tada', /^party popper$/],
    ['dog', /^dog$/],
  ])('puts the best name first: %s', async (text, best) => {
    const onPick = vi.fn();
    render(<EmojiPicker onPick={onPick} onClose={() => undefined} reacted={new Set()} />);
    await userEvent.type(screen.getByRole('combobox', { name: 'Search an emoji' }), text);

    const [first] = await screen.findAllByRole('option');
    expect(first).toHaveAccessibleName(best);
    expect(first).toHaveAttribute('aria-selected', 'true');
    await userEvent.keyboard('{Enter}');
    expect(onPick).toHaveBeenCalledExactlyOnceWith(first?.textContent);
  });

  it('gives the names that hold the text before the ones that only their keywords find', async () => {
    const loadData = () =>
      Promise.resolve({
        groups: [
          {
            key: 'a',
            name: 'A',
            emoji: [
              ['1', 'winking face', 'heart'],
              ['2', 'sweetheart', ''],
              ['3', 'red heart', ''],
              ['4', 'heart suit', ''],
              ['5', 'blue heart', ''],
              ['6', 'heart', ''],
            ] satisfies [string, string, string][],
          },
        ],
      });
    render(<EmojiPicker onPick={() => undefined} onClose={() => undefined} reacted={new Set()} loadData={loadData} />);
    await userEvent.type(screen.getByRole('combobox', { name: 'Search an emoji' }), 'heart');
    expect((await screen.findAllByRole('option')).map((option) => option.textContent)).toEqual(['6', '4', '3', '5', '2', '1']);
  });
});
