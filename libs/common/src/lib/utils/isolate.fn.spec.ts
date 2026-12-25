import { describe, expect, it } from 'vitest';
import { isolate } from './isolate.fn';

describe('isolate', () => {
  it.each([
    ['Hebrew', 'קהילת הגן'],
    ['Arabic', 'مجتمع الحديقة'],
    ['a text that starts with Latin letters', 'Garden - الحديقة!'],
  ])('gives its own direction to a text with letters that read from the right: %s', (_name, text) => {
    expect(isolate(text)).toBe(`\u2068${text}\u2069`);
  });

  it.each(['Atlas Garden', 'Zoé 王小明 (3)', 'Сад', ''])('leaves any other text as it is: "%s"', (text) => {
    expect(isolate(text)).toBe(text);
  });
});
