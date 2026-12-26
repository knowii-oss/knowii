import { describe, expect, it } from 'vitest';
import { programStepOf } from '@/test-utils/programs';
import { placeAt, stepHost } from './program-steps';

const linkTo = (url: string) => programStepOf('a', { type: 'link', target: { type: 'link', url } });

describe('the host of a step', () => {
  it.each([
    ['https://www.example.com/video', 'example.com'],
    ['https://notes.example.com', 'notes.example.com'],
    // Only at the start, and only as a whole part
    ['https://my.www.example.com', 'my.www.example.com'],
    ['https://wwwhat.example.com', 'wwwhat.example.com'],
    ['javascript:alert(1)', null],
  ])('of %s is %s', (url, host) => {
    expect(stepHost(linkTo(url))).toBe(host);
  });

  it('is there for a web address only', () => {
    expect(stepHost(programStepOf('a'))).toBeNull();
  });
});

describe('the place behind an address', () => {
  const at = (path: string) => `${window.location.origin}${path}`;
  it.each([
    ['/community/tests/space/guides/page/why', { space: 'guides', page: 'why' }],
    ['/community/tests/space/a%20b/', { space: 'a b' }],
    ['/COMMUNITY/Tests/SPACE/guides', { space: 'guides' }],
    ['/community/tests/space/%zz', null],
    ['/community/tests/space/guides/page/why/edit', null],
  ])('%s', (path, place) => {
    expect(placeAt(at(path), 'tests')).toEqual(place);
  });
});
