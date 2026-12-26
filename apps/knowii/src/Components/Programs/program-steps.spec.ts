import { describe, expect, it } from 'vitest';
import { programStepOf } from '@/test-utils/programs';
import { stepHost } from './program-steps';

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
