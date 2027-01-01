import { expect, it } from 'vitest';

it('runs in the time zone that the configuration of the tests sets, whatever the one of the machine', () => {
  expect(process.env['TZ']).toBe('UTC');
  expect(new Intl.DateTimeFormat().resolvedOptions().timeZone).toBe('UTC');
  expect(new Date(2026, 6, 1).getTimezoneOffset()).toBe(0);
});
