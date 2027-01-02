import { afterEach, beforeEach, vi } from 'vitest';
import { REFUSAL_WORDS } from './api-result';
import { knowiiApiClient } from './knowii-api-client';

/*
 * What a person reads when a call fails, for EVERY function of the client (#1595): a new function is here by itself. The rule is in
 * `refusalWords()` (api-result.ts), and `tests/Feature/RefusalWordsTest.php` holds the half of the server.
 */

type ClientFunction = (...args: unknown[]) => unknown;

/**
 * Every function of the client with its name, such as "communities.posts.create"
 */
function functionsOf(part: object, path = ''): [string, ClientFunction][] {
  return Object.entries(part).flatMap(([key, value]: [string, unknown]) => {
    const name = path === '' ? key : `${path}.${key}`;
    if (typeof value === 'function') {
      return [[name, value as ClientFunction] as [string, ClientFunction]];
    }
    return typeof value === 'object' && value !== null ? functionsOf(value, name) : [];
  });
}

// A text is enough for each argument of the other functions. A new function that needs more fails here until it has a line
const SUBJECT = { communityCuid: 'c', spaceCuid: 's', postCuid: 'p' };
const FILE = new File(['a'], 'a.csv');
const ARGUMENTS: Record<string, unknown[]> = {
  'communities.cohorts.places': ['x', 'x', 'x', 20, 0, ['x']],
  'communities.delete': [{ community: { cuid: 'c' }, name: 'A' }],
  'communities.comments.list': [SUBJECT, 0],
  'communities.comments.pageOf': [SUBJECT, 'x'],
  'communities.comments.create': [SUBJECT, { body: 'A' }, { value: '' }],
  'communities.posts.create': ['c', 's', {}, { value: '' }],
  'communities.chat.create': ['c', 's', {}, { value: '' }],
  'communities.events.chat.create': [SUBJECT, {}, { value: '' }],
  'communities.conversations.start': ['c', {}, { value: '' }],
  'communities.conversations.send': ['c', 'x', {}, { value: '' }],
  'resources.create': ['c', 's', {}, { value: '' }],
  'communities.comments.update': [SUBJECT, 'x', { body: 'A' }],
  'communities.comments.delete': [SUBJECT, 'x', {}],
  'communities.reactions.toggle': [SUBJECT, 'x'],
  'communities.reactions.whoReacted': [SUBJECT, 'x'],
  'communities.invitationImports.upload': ['c', { file: FILE, default_role: 'member', access_groups: [], member_tags: [] }],
  'communities.invitationImports.rows': ['c', 'i', {}],
  'communities.search': ['c', 'posts', 'x', 20, 0],
  'communities.events.room.lowerHands': ['c', 's', 'e', new Date(0)],
};

// They give no words: an address, or nothing instead of an answer
const WITHOUT_WORDS = ['communities.events.calendarFileUrl', 'communities.materials.downloadUrl', 'markdown.preview'];

const EVERY = functionsOf(knowiiApiClient);
const WITH_WORDS = EVERY.filter(([name]) => !WITHOUT_WORDS.includes(name));

// The standard texts that the server sends with each status, and those of the framework and of a proxy
const STANDARD_TEXTS: [number, string, string][] = [
  [400, 'technical', 'Bad Request'],
  [401, 'security', 'Unauthenticated.'],
  [401, 'technical', 'Unauthorized'],
  [403, 'security', 'This action is unauthorized.'],
  [403, 'technical', 'Forbidden'],
  [404, 'technical', 'Not found'],
  [405, 'technical', 'Method Not Allowed'],
  [413, 'technical', 'Content Too Large'],
  [415, 'technical', 'Only JSON input is accepted. Set the Content-Type header to application/json.'],
  [419, 'technical', 'HTTP error'],
  [429, 'security', 'Too Many Requests'],
  [500, 'technical', 'Internal Server Error'],
  [500, 'technical', 'Failed to store the image'],
  [502, 'technical', 'Bad Gateway'],
  [503, 'technical', 'Service Unavailable'],
];

const WORDS_OF_A_STATUS: Record<number, string> = {
  401: REFUSAL_WORDS.signedOut,
  403: REFUSAL_WORDS.notAllowed,
  404: REFUSAL_WORDS.gone,
  413: REFUSAL_WORDS.tooLarge,
  419: REFUSAL_WORDS.pageExpired,
  429: REFUSAL_WORDS.tooManyTries,
};

const COULD_NOT = /^We could not [a-z][^.]*[^. ]\. Try again\.$/;

/**
 * What each function says when the server gives this answer
 */
async function wordsOfEach(answer: () => Promise<Response>): Promise<[string, string][]> {
  vi.stubGlobal('fetch', vi.fn(answer));
  return Promise.all(
    WITH_WORDS.map(async ([name, call]): Promise<[string, string]> => {
      const result: unknown = await Promise.resolve()
        .then((): unknown => Reflect.apply(call, null, ARGUMENTS[name] ?? ['x', 'x', 'x', 'x', 'x', 'x']))
        .catch((error: unknown) => `it needs a line in ARGUMENTS (${String(error)})`);
      const isRefusal = typeof result === 'object' && result !== null && 'ok' in result && result.ok === false && 'message' in result;
      return [name, isRefusal ? String(result.message) : `not a refusal: ${JSON.stringify(result)}`];
    }),
  );
}

const json = (status: number, body: object) => () =>
  Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));

/**
 * The functions whose words are not the ones of the pattern, with what they say
 */
const outsideThePattern = (words: [string, string][]) => words.filter(([, text]) => !COULD_NOT.test(text));

describe('the words of a refusal, for every function of the client', () => {
  // The rule needs no line of the console for each call
  beforeEach(() => vi.spyOn(console, 'error').mockImplementation(() => undefined));

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('knows every function', () => {
    const names = EVERY.map(([name]) => name);
    expect(names.length).toBeGreaterThan(230);
    // A line of a function that is gone goes too
    expect([...Object.keys(ARGUMENTS), ...WITHOUT_WORDS].filter((name) => !names.includes(name))).toEqual([]);
  });

  it.each(STANDARD_TEXTS)('never shows the standard text of a %i (%s): "%s"', async (status, category, message) => {
    const words = await wordsOfEach(json(status, { category, type: 'httpIssue', message }));

    const own = WORDS_OF_A_STATUS[status];
    expect(own === undefined ? outsideThePattern(words) : words.filter(([, text]) => text !== own)).toEqual([]);
  });

  it('says that the server gave no answer', async () => {
    const words = await wordsOfEach(() => Promise.reject(new TypeError('Failed to fetch')));

    expect(words.filter(([, text]) => text !== REFUSAL_WORDS.noAnswer)).toEqual([]);
  });

  it.each([200, 502])('says what did not work after an answer that is not one of the server (%i)', async (status) => {
    expect(outsideThePattern(await wordsOfEach(() => Promise.resolve(new Response('<html>A page</html>', { status }))))).toEqual([]);
  });

  it.each([400, 401, 403, 404, 409, 422, 429, 503])('keeps the words that the server wrote for the person (%i)', async (status) => {
    const words = await wordsOfEach(json(status, { category: 'business', type: 'businessIssue', message: 'Answer the quiz first.' }));

    expect(words.filter(([, text]) => text !== 'Answer the quiz first.')).toEqual([]);
  });

  it('says the first thing to change after a validation, without a count of the others', async () => {
    const words = await wordsOfEach(
      json(400, {
        category: 'business',
        type: 'validationIssue',
        message: 'Enter a name. (and 1 more error)',
        errors: { name: ['Enter a name.'], url: ['Enter a web address.'] },
      }),
    );

    expect(words.filter(([, text]) => text !== 'Enter a name.')).toEqual([]);
  });
});
