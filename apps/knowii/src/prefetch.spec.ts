import { describe, expect, it } from 'vitest';

// A load of the community home or of the start page can store the end of the "Getting started" card (#1398, design 3.18.3),
// so no link loads a page before the member opens it (design section 9, point 6). The rule is simple to hold: the
// application does not use the prefetch of Inertia at all. To use it on a link to another page, allow that file here.
const sources = import.meta.glob<string>(['./**/*.ts', './**/*.tsx', '!./**/*.spec.ts', '!./**/*.spec.tsx'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

describe('the prefetch of Inertia', () => {
  it('finds the files', () => {
    expect(Object.keys(sources)).toContain('./Components/Communities/CommunityBox.tsx');
  });

  it('is not used', () => {
    const users = Object.entries(sources)
      .filter(([, text]) => /prefetch/i.test(text))
      .map(([path]) => path);
    expect(users).toEqual([]);
  });
});
