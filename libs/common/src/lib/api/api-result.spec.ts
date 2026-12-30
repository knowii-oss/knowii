import { z } from 'zod';
import { afterEach, vi } from 'vitest';
import { STORAGE_UNAVAILABLE_REASON } from '../constants';
import {
  apiMetadataRequest,
  apiPageRequest,
  apiPageRequestWith,
  apiPath,
  apiRequest,
  apiRequestWith,
  couldNot,
  readLiveSocketIdWith,
  REFUSAL_WORDS,
} from './api-result';

function respond(status: number, body?: unknown) {
  vi.spyOn(globalThis, 'fetch').mockResolvedValue(
    new Response(body === undefined ? null : JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }),
  );
}

describe('apiRequest', () => {
  afterEach(() => vi.restoreAllMocks());

  it('parses the data of a successful response', async () => {
    respond(200, { category: 'success', type: 'success', message: 'Done', data: { name: 'A' } });
    const result = await apiRequest('get', '/api', z.object({ name: z.string() }), 'Failed');
    expect(result).toEqual({ ok: true, message: 'Done', data: { name: 'A' } });
  });

  it('returns the message and the field errors of a failure', async () => {
    respond(400, { category: 'business', type: 'validationIssue', message: 'Invalid', errors: { name: ['Too short'] } });
    const result = await apiRequest('post', '/api', z.object({}), 'Failed', { name: 'a' });
    expect(result).toEqual({ ok: false, status: 400, message: 'Too short', errors: { name: ['Too short'] }, isRule: true });
  });

  // Every function and every status: refusals.spec.ts
  it('gives the words of the application for a refusal that the server did not write for the person (#1595)', async () => {
    respond(403, { category: 'security', type: 'authorizationIssue', message: 'This action is unauthorized.' });
    expect(await apiRequest('post', '/api', null, couldNot('save the post'))).toEqual({
      ok: false,
      status: 403,
      message: 'You cannot do this any more. Reload the page.',
      errors: {},
    });

    respond(500, { category: 'technical', type: 'internalError', message: 'Internal Server Error' });
    expect(await apiRequest('post', '/api', null, couldNot('save the post'))).toMatchObject({
      status: 500,
      message: 'We could not save the post. Try again.',
    });
  });

  it('gives the words of the server for a change that another person made first, and its own words for an empty text (#1595)', async () => {
    respond(409, { message: 'Another person changed it first.' });
    expect(await apiRequest('post', '/api', null, couldNot('save the post'))).toMatchObject({
      message: 'Another person changed it first.',
      isRule: true,
    });

    respond(422, { category: 'business', message: '' });
    const empty = await apiRequest('post', '/api', null, couldNot('save the post'));
    expect(empty).toMatchObject({ message: 'We could not save the post. Try again.' });
    expect(empty).not.toHaveProperty('isRule');
  });

  it('keeps the metadata of a refusal with words, such as a limit of the plan', async () => {
    const metadata = { reason: 'limit_reached' };
    respond(403, {
      category: 'business',
      type: 'authorizationIssue',
      message: 'This community has 3 spaces, the most of its plan.',
      metadata,
    });
    expect(await apiMetadataRequest('post', '/api', z.object({}), couldNot('create the space'))).toEqual({
      ok: false,
      status: 403,
      message: 'This community has 3 spaces, the most of its plan.',
      errors: {},
      isRule: true,
      isOfPlan: true,
      metadata,
    });
  });

  it('holds the way to the plans when the plan of the community does not give it, for a person who may read them (#1910)', async () => {
    const refuse = async (metadata: unknown) => {
      respond(403, { category: 'business', type: 'authorizationIssue', message: 'Programs are in the plan Oak.', metadata });
      return apiRequest('post', '/api', null, couldNot('save the program'));
    };
    expect(await refuse({ reason: 'plan_required', feature: 'programs', plan: 'oak', plan_url: 'https://knowii.test/plan' })).toEqual({
      ok: false,
      status: 403,
      message: 'Programs are in the plan Oak.',
      errors: {},
      isRule: true,
      isOfPlan: true,
      planUrl: 'https://knowii.test/plan',
    });
    expect(
      await refuse({ reason: 'limit_reached', limit: 'spaces', used: 14, most: 10, plan: 'oak', plan_url: 'https://knowii.test/plan' }),
    ).toMatchObject({ isOfPlan: true, planUrl: 'https://knowii.test/plan' });
    // No plan has it, and a person who reads no plan
    for (const metadata of [
      { reason: 'plan_required', feature: 'programs', plan: null },
      { reason: 'not_available' },
      { reason: 'limit_reached' },
    ]) {
      const refusal = await refuse(metadata);
      expect(refusal).toHaveProperty('isOfPlan', true);
      expect(refusal).not.toHaveProperty('planUrl');
    }
    // An answer without metadata, and one about something else
    for (const metadata of [
      undefined,
      null,
      { reason: 'storage_full', plan_url: 'https://knowii.test/plan' },
      { reason: 'plan_required', plan_url: 7 },
    ]) {
      const refusal = await refuse(metadata);
      expect(refusal).not.toHaveProperty('planUrl');
      expect(refusal).not.toHaveProperty('isOfPlan');
    }
  });

  it('shows the words of the server while the place of the files does not answer (#1943)', async () => {
    const message = 'We cannot store files at the moment. Your text is safe. Try again in a few minutes.';
    respond(503, { category: 'business', message, metadata: { reason: STORAGE_UNAVAILABLE_REASON } });
    const refusal = await apiRequest('post', '/api', null, 'We could not add the file. Try again.');
    expect(refusal).toEqual({ ok: false, status: 503, message, errors: {}, isRule: true });

    // A server that does not answer at all has no words for the person
    respond(503, { category: 'technical', message: 'Service Unavailable' });
    expect(await apiRequest('post', '/api', null, 'We could not add the file. Try again.')).toHaveProperty(
      'message',
      'We could not add the file. Try again.',
    );
  });

  it('a refusal without JSON keeps its status, and a success without JSON is a failure', async () => {
    const page = (status: number) => vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('<html></html>', { status }));
    page(502);
    expect(await apiRequest('get', '/api', null, 'Failed')).toEqual({ ok: false, status: 502, message: 'Failed', errors: {} });
    // The server was reached: the words are not those of a lost connection
    page(200);
    expect(await apiRequest('get', '/api', null, 'Failed')).toEqual({ ok: false, status: 200, message: 'Failed', errors: {} });
  });

  it('sends the HTTP method in uppercase (fetch does not normalize PATCH)', async () => {
    respond(204);
    await apiRequest('patch', '/api', null, 'Failed', {});
    expect(vi.mocked(globalThis.fetch).mock.calls[0]?.[1]?.method).toBe('PATCH');
  });

  it('sends the id of the live connection of the page, so that the live update of its own change does not come back to it', async () => {
    respond(204);
    readLiveSocketIdWith(() => '1234.5678');
    await apiRequest('delete', '/api', null, 'Failed');
    expect(new Headers(vi.mocked(globalThis.fetch).mock.calls[0]?.[1]?.headers).get('X-Socket-ID')).toBe('1234.5678');

    // A page without a live connection sends no id
    readLiveSocketIdWith(() => undefined);
    await apiRequest('delete', '/api', null, 'Failed');
    expect(new Headers(vi.mocked(globalThis.fetch).mock.calls[1]?.[1]?.headers).has('X-Socket-ID')).toBe(false);
  });

  it('accepts an empty 204 response', async () => {
    respond(204);
    expect(await apiRequest('delete', '/api', null, 'Failed')).toMatchObject({ ok: true });
  });

  it('fails when the data does not match the schema, or when the network fails', async () => {
    respond(200, { message: 'Done', data: { name: 42 } });
    expect(await apiRequest('get', '/api', z.object({ name: z.string() }), 'Failed')).toMatchObject({ ok: false, message: 'Failed' });

    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new Error('offline'));
    expect(await apiRequest('get', '/api', null, 'Failed')).toEqual({ ok: false, status: 0, message: REFUSAL_WORDS.noAnswer, errors: {} });
  });
});

describe('apiRequestWith (#1396)', () => {
  afterEach(() => vi.restoreAllMocks());

  const metadataSchema = z.object({ hidden_from_member_list: z.boolean() });

  it('parses the data and the metadata of a successful response', async () => {
    respond(201, { message: 'Community joined', data: { name: 'A' }, metadata: { hidden_from_member_list: true } });
    const result = await apiRequestWith('post', '/api', z.object({ name: z.string() }), metadataSchema, 'Failed');
    expect(result).toEqual({
      ok: true,
      message: 'Community joined',
      data: { data: { name: 'A' }, metadata: { hidden_from_member_list: true } },
    });
  });

  it('fails when the metadata is missing or has another shape, and keeps the refusal of the server', async () => {
    respond(201, { message: 'Community joined', data: { name: 'A' } });
    expect(await apiRequestWith('post', '/api', z.object({ name: z.string() }), metadataSchema, 'Failed')).toMatchObject({
      ok: false,
      message: 'Failed',
    });

    respond(422, { message: 'This community is by invitation only. Ask the team for an invitation.', errors: {} });
    expect(await apiRequestWith('post', '/api', z.object({}), metadataSchema, 'Failed')).toEqual({
      ok: false,
      status: 422,
      message: 'This community is by invitation only. Ask the team for an invitation.',
      errors: {},
      isRule: true,
    });
  });
});

describe('apiPageRequest', () => {
  afterEach(() => vi.restoreAllMocks());

  const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: 20, currentPage: 1, pageCount: 3, totalCount: 45 };
  const item = z.object({ name: z.string() });

  it('gives the items and the pagination of a page', async () => {
    respond(200, { message: 'Items', data: [{ name: 'A' }], metadata: { pagination, counts: { yes: 1 } } });

    expect(await apiPageRequest('/api', item, 'Failed')).toEqual({
      ok: true,
      message: 'Items',
      data: { items: [{ name: 'A' }], pagination },
    });
  });

  it('gives the other keys of the metadata when a schema names them (#1515)', async () => {
    respond(200, { message: 'Answers', data: [{ name: 'A' }], metadata: { pagination, counts: { yes: 12, replay: 3, no: 4 } } });
    const counts = z.object({ counts: z.object({ yes: z.number(), replay: z.number(), no: z.number() }) });

    expect(await apiPageRequestWith('/api', item, counts, 'Failed')).toEqual({
      ok: true,
      message: 'Answers',
      data: { items: [{ name: 'A' }], pagination, metadata: { counts: { yes: 12, replay: 3, no: 4 } } },
    });
  });

  it('fails without throwing when the named keys are missing, and keeps the message and the status of a refusal', async () => {
    const counts = z.object({ counts: z.object({ yes: z.number() }) });
    respond(200, { message: 'Answers', data: [], metadata: { pagination } });
    expect(await apiPageRequestWith('/api', item, counts, 'Failed')).toMatchObject({ ok: false, status: 200, message: 'Failed' });

    respond(403, { category: 'business', message: 'Only the members of the community read the answers.' });
    expect(await apiPageRequestWith('/api', item, counts, 'Failed')).toMatchObject({
      ok: false,
      status: 403,
      message: 'Only the members of the community read the answers.',
    });
  });
});

describe('apiPath', () => {
  it('replaces and encodes the parameters', () => {
    expect(apiPath('/a/{x}/b/{y}', { '{x}': '1', '{y}': 'a b' })).toBe('/a/1/b/a%20b');
  });
});
