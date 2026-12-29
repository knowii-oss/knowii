import { expect, it } from 'vitest';
import { whatIsMissing } from './what-is-missing';

it.each([
  ['nothing waits, and there is no title to write', null, undefined, null],
  ['a form that opens empty', null, { title: '', body: '' }, null],
  ['a title, and no text yet', null, { title: 'Tomatoes', body: '' }, null],
  ['a text of spaces only', null, { title: '', body: '  \n' }, null],
  ['a text without a title', null, { title: ' ', body: 'Sow them' }, 'Add a title to publish.'],
  ['a title and a text', null, { title: 'Tomatoes', body: 'Sow them' }, null],
  [
    'an image that waits, before the title',
    'Insert the image or remove it',
    { title: '', body: 'x' },
    'Insert the image or remove it, then publish.',
  ],
])('says why a text cannot go out: %s', (_case, waits, form, words) => {
  expect(whatIsMissing('publish', waits, form)).toBe(words);
});
