import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { showCaret } from './show-caret';

describe('showCaret', () => {
  const field = document.createElement('textarea');
  let line = 0;

  beforeEach(() => {
    document.body.append(field);
    field.style.padding = '10px';
    field.value = 'One\ntwo\nthree';
    vi.spyOn(field, 'clientHeight', 'get').mockReturnValue(100);
    vi.spyOn(HTMLElement.prototype, 'offsetTop', 'get').mockImplementation(() => line);
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(20);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    field.remove();
  });

  it.each([
    { name: 'a line under the edge comes to the bottom', line: 200, from: 0, to: 130 },
    { name: 'a line over the edge comes to the top', line: 50, from: 130, to: 40 },
    { name: 'a line in view moves nothing', line: 150, from: 100, to: 100 },
  ])('$name', ({ line: at, from, to }) => {
    line = at;
    field.scrollTop = from;
    showCaret(field);
    expect(field.scrollTop).toBe(to);
  });

  it('measures the text up to the caret, and leaves nothing in the page', () => {
    const measured: string[] = [];
    vi.spyOn(HTMLElement.prototype, 'offsetTop', 'get').mockImplementation(function (this: HTMLElement) {
      measured.push(`${this.previousSibling?.textContent}|${this.nextSibling?.textContent}`);
      return 0;
    });
    field.setSelectionRange(4, 7);
    const before = document.body.childNodes.length;
    showCaret(field);
    expect(measured[0]).toBe('One\ntwo|\nthree');
    expect(document.body.childNodes).toHaveLength(before);
  });
});
