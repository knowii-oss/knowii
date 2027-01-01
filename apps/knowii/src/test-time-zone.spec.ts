import { describe, expect, it, vi } from 'vitest';

it('runs in the time zone that the configuration of the tests sets, whatever the one of the machine', () => {
  expect(process.env['TZ']).toBe('UTC');
  expect(new Intl.DateTimeFormat().resolvedOptions().timeZone).toBe('UTC');
  expect(new Date(2026, 6, 1).getTimezoneOffset()).toBe(0);
});

describe('the clock of a test that ends in the middle', () => {
  it('is a false one', () => {
    vi.useFakeTimers();
    expect(vi.isFakeTimers()).toBe(true);
  });

  it('is not the one of the next test', () => {
    expect(vi.isFakeTimers()).toBe(false);
  });
});
