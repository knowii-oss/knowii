import {
  MAX_LENGTH_LOCK_SCREEN_BODY,
  MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT,
  MAX_LENGTH_LOCK_SCREEN_TITLE,
  MAX_LENGTH_SPACE_URL,
  MAX_LENGTH_WAY_IN_NAME,
  MAX_LENGTH_WAY_IN_TEXT,
  MAX_LOCK_SCREEN_WAYS_IN,
} from '../constants';
import type { LockScreenForm, SpaceLockScreen } from './space-lock-screen.schema';
import {
  characterCount,
  lockScreenFormSchema,
  lockScreenFormValues,
  lockScreenUpdateInput,
  WAY_IN_URL_MESSAGE,
  wayInUrlAccepted,
} from './space-lock-screen.schema';
import wayInUrls from './way-in-urls.json';

const valid: LockScreenForm = {
  show_locked: true,
  title: 'Join the advanced course',
  body: 'Six **weeks** of practice.',
  image_upload_cuid: null,
  image_alt: '',
  ways_in: [{ name: 'Buy the course', text: 'Lifetime access', url: 'https://shop.example.com/course' }],
};

const wayIn = (changes: Partial<LockScreenForm['ways_in'][number]>) => ({ ...valid, ways_in: [{ ...valid.ways_in[0], ...changes }] });

/**
 * The paths and messages of the problems of a value
 */
function problems(value: unknown): Array<{ path: string; message: string }> {
  const result = lockScreenFormSchema.safeParse(value);
  return result.success ? [] : result.error.issues.map((issue) => ({ path: issue.path.join('.'), message: issue.message }));
}

describe('lockScreenFormSchema (#1421, design 6.4 and 6.5)', () => {
  it('accepts a full lock screen, an empty one, and five ways in', () => {
    expect(problems(valid)).toEqual([]);
    expect(problems({ ...valid, show_locked: false, title: '', body: '', ways_in: [] })).toEqual([]);
    expect(problems({ ...valid, ways_in: Array.from({ length: MAX_LOCK_SCREEN_WAYS_IN }, () => valid.ways_in[0]) })).toEqual([]);
    expect(problems(wayIn({ text: '', url: 'http://example.com/offer' }))).toEqual([]);
  });

  it('refuses six ways in', () => {
    expect(problems({ ...valid, ways_in: Array.from({ length: MAX_LOCK_SCREEN_WAYS_IN + 1 }, () => valid.ways_in[0]) })).toEqual([
      { path: 'ways_in', message: 'Add 5 ways in at most' },
    ]);
  });

  it.each([
    ['a script address', ['javascript', 'alert(1)'].join(':')],
    ['a mail address', 'mailto:team@example.com'],
    ['an address without a scheme', 'shop.example.com'],
    ['an empty link', ''],
  ])('refuses %s as the link of a way in, with the words of the design', (_what, url) => {
    expect(problems(wayIn({ url }))).toEqual([{ path: 'ways_in.0.url', message: WAY_IN_URL_MESSAGE }]);
  });

  it('refuses a way in without a name, also a name of spaces only', () => {
    expect(problems(wayIn({ name: '' }))).toEqual([{ path: 'ways_in.0.name', message: 'Enter the name of the way in' }]);
    expect(problems(wayIn({ name: '   ' }))).toEqual([{ path: 'ways_in.0.name', message: 'Enter the name of the way in' }]);
  });

  it.each([
    ['title', { title: 'x'.repeat(MAX_LENGTH_LOCK_SCREEN_TITLE + 1) }, 'title'],
    ['text', { body: 'x'.repeat(MAX_LENGTH_LOCK_SCREEN_BODY + 1) }, 'body'],
    ['image description', { image_alt: 'x'.repeat(MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT + 1) }, 'image_alt'],
  ])('refuses a %s over its limit', (_what, changes, path) => {
    expect(problems({ ...valid, ...changes }).map((problem) => problem.path)).toEqual([path]);
    // The limit itself is accepted
    const [[key, value]] = Object.entries(changes) as [[string, string]];
    expect(problems({ ...valid, [key]: value.slice(1) })).toEqual([]);
  });

  it('refuses a name, a short text and a link over their limits', () => {
    expect(problems(wayIn({ name: 'x'.repeat(MAX_LENGTH_WAY_IN_NAME + 1) })).map((problem) => problem.path)).toEqual(['ways_in.0.name']);
    expect(problems(wayIn({ name: 'x'.repeat(MAX_LENGTH_WAY_IN_NAME) }))).toEqual([]);
    expect(problems(wayIn({ text: 'x'.repeat(MAX_LENGTH_WAY_IN_TEXT + 1) })).map((problem) => problem.path)).toEqual(['ways_in.0.text']);
    expect(problems(wayIn({ text: 'x'.repeat(MAX_LENGTH_WAY_IN_TEXT) }))).toEqual([]);
    const long = `https://example.com/${'x'.repeat(MAX_LENGTH_SPACE_URL)}`;
    expect(problems(wayIn({ url: long })).map((problem) => problem.path)).toEqual(['ways_in.0.url']);
  });
});

describe('lockScreenUpdateInput', () => {
  it('sends an empty field as null and the ways in in their order, with exactly their three keys', () => {
    const input = lockScreenUpdateInput({
      ...valid,
      title: '  ',
      body: '',
      ways_in: [
        { name: 'B', text: '', url: 'https://b.example.com' },
        { name: 'A', text: 'First', url: 'https://a.example.com' },
      ],
    });

    expect(input).toEqual({
      show_locked: true,
      title: null,
      body: null,
      image_upload_cuid: null,
      image_alt: null,
      ways_in: [
        { name: 'B', text: '', url: 'https://b.example.com' },
        { name: 'A', text: 'First', url: 'https://a.example.com' },
      ],
    });
  });

  it('sends the image description only with an image', () => {
    expect(lockScreenUpdateInput({ ...valid, image_upload_cuid: 'up1', image_alt: 'A desk' })).toMatchObject({
      image_upload_cuid: 'up1',
      image_alt: 'A desk',
    });
    expect(lockScreenUpdateInput({ ...valid, image_upload_cuid: null, image_alt: 'A desk' }).image_alt).toBeNull();
  });
});

describe('lockScreenFormValues', () => {
  const lockScreen: SpaceLockScreen = {
    space: {
      cuid: 's1',
      name: 'Advanced course',
      slug: 'advanced-course',
      emoji: '',
      type: 'course',
      space_group_cuid: 'g1',
      locked: true,
    },
    title: 'Advanced course',
    body_html: '',
    image: { url: '/u.jpg', width: 10, height: 10, srcset: null, sizes: null, alt: 'A desk' },
    ways_in: [{ name: 'Buy', text: '', url: 'https://shop.example.com' }],
    body: 'Six weeks.',
    image_upload_cuid: 'up1',
    show_locked: true,
    updated_at: null,
  };

  it('shows a title that is the name of the space as an empty field: the name is its placeholder', () => {
    expect(lockScreenFormValues(lockScreen, false)).toEqual({
      show_locked: true,
      title: '',
      body: 'Six weeks.',
      image_upload_cuid: 'up1',
      image_alt: 'A desk',
      ways_in: [{ name: 'Buy', text: '', url: 'https://shop.example.com' }],
    });
    expect(lockScreenFormValues({ ...lockScreen, title: 'Join us' }, false).title).toBe('Join us');
  });

  it('takes the switch of the space when the answer has none', () => {
    const withoutSwitch: SpaceLockScreen = { ...lockScreen };
    delete withoutSwitch.show_locked;
    expect(lockScreenFormValues(withoutSwitch, true).show_locked).toBe(true);
    expect(lockScreenFormValues(withoutSwitch, false).show_locked).toBe(false);
  });
});

describe('the links of a way in: the editor takes the ones that the server takes (#1421)', () => {
  // The same list is read by SpaceLockScreensTest.php, against the rule of the server
  it.each(wayInUrls.accepted)('takes %s', (url) => {
    expect(wayInUrlAccepted(url)).toBe(true);
    expect(problems(wayIn({ url }))).toEqual([]);
  });

  it.each(wayInUrls.refused)('refuses %s, with the words of the design', (url) => {
    expect(wayInUrlAccepted(url)).toBe(false);
    expect(problems(wayIn({ url }))).toEqual([{ path: 'ways_in.0.url', message: WAY_IN_URL_MESSAGE }]);
  });
});

describe('the limits count characters as the server does: an emoji is one (#1421)', () => {
  it('counts an emoji once', () => {
    expect(characterCount('🎓')).toBe(1);
    expect('🎓'.length).toBe(2);
  });

  it('takes a name of 80 emoji and refuses 81', () => {
    expect(problems(wayIn({ name: '🎓'.repeat(MAX_LENGTH_WAY_IN_NAME) }))).toEqual([]);
    expect(problems(wayIn({ name: '🎓'.repeat(MAX_LENGTH_WAY_IN_NAME + 1) })).map((problem) => problem.path)).toEqual(['ways_in.0.name']);
    expect(problems({ ...valid, title: '🎓'.repeat(MAX_LENGTH_LOCK_SCREEN_TITLE) })).toEqual([]);
  });
});
