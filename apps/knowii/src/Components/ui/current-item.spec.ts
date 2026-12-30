import { expect, it } from 'vitest';
import { currentItemClasses } from './current-item';

it('marks the current item with a border, not with a fill: a contrast theme of the system keeps borders only (#1602)', () => {
  const classes = currentItemClasses.split(' ');
  expect(classes).toEqual(expect.arrayContaining(['relative', 'before:absolute', 'before:border-l-4', 'before:border-secondary-text']));
  expect(classes.filter((one) => one.startsWith('before:bg-'))).toEqual([]);
});
