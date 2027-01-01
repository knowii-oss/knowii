import { z } from 'zod';
import { HttpStatus } from '../types/http-status.intf';
import type { Paginated } from '../types/post.schema';
import { paginationSchema } from '../types/post.schema';
import { actionFailed, actionKey, actionWorked } from './failed-actions';
import { hearPageAccount, pageAccountAnswered, pageAccountHeaders } from './page-account';
import { TEXT_KEY_HEADER, textKeyNow } from './text-key';
import type { TextKey } from './text-key';
import { planRefusalSchema } from '../types/plan-refusal.schema';

/**
 * Result of an API call: the parsed data, or a message and the field errors. Never throws. The message of a refusal is always for the
 * person, so a screen shows it as it is (`refusalWords()`). `isRule`: the server wrote it (a field, a rule, a limit). A screen that has
 * words of its own for a status shows the ones of the server first. `isOfPlan`: the plan of the community does not
 * give it (#1910), and with `planUrl` this person can see the plans there.
 */
export type ApiResult<T> =
  | { ok: true; message: string; data: T }
  | { ok: false; status: number; message: string; errors: Record<string, string[]>; isRule?: true; isOfPlan?: true; planUrl?: string };

/**
 * Result of a change that names the state it replaces: a 409 also holds the state of now, when the server sent it
 */
export type ApiReplaceResult<T> = Extract<ApiResult<T>, { ok: true }> | (Extract<ApiResult<T>, { ok: false }> & { current?: T });

/**
 * Result of a removal that names the state it removes: as above, and nothing after a success
 */
export type ApiRemovalResult<T> =
  Extract<ApiResult<undefined>, { ok: true }> | (Extract<ApiResult<undefined>, { ok: false }> & { current?: T });

/**
 * Result of a call whose refusal can hold more than a message: `metadata` is not parsed
 */
export type ApiMetadataResult<T> = Extract<ApiResult<T>, { ok: true }> | (Extract<ApiResult<T>, { ok: false }> & { metadata?: unknown });

/**
 * Result of a new text (#1981). `savedCuid`: an earlier try of this text is saved with other words, and this is its item
 */
export type ApiTextResult<T> = Extract<ApiResult<T>, { ok: true }> | (Extract<ApiResult<T>, { ok: false }> & { savedCuid?: string });

export type ApiMethod = 'get' | 'post' | 'put' | 'patch' | 'delete';

const jsonHeaders: Record<string, string> = {
  Accept: 'application/json',
  'Content-Type': 'application/json',
};

// The id of the live connection of the page (bootstrap.ts gives it once Echo started; none before, and none for a visitor)
let liveSocketId: () => string | undefined = () => undefined;

/**
 * Where the API client reads the id of the live connection of the page. Each request sends it in `X-Socket-ID`: the live
 * update of a change goes to every page but the one that made it (ADR 0009)
 */
export function readLiveSocketIdWith(read: () => string | undefined): void {
  liveSocketId = read;
}

function socketHeaders(): Record<string, string> {
  const id = liveSocketId();
  return id ? { 'X-Socket-ID': id } : {};
}

/**
 * Replace the `{param}` placeholders of an API path.
 */
export function apiPath(path: string, params: Record<string, string>): string {
  return Object.entries(params).reduce((result, [placeholder, value]) => result.replace(placeholder, encodeURIComponent(value)), path);
}

export function fieldErrors(value: unknown): Record<string, string[]> {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) {
    return {};
  }
  const result: Record<string, string[]> = {};
  for (const [field, messages] of Object.entries(value)) {
    if (Array.isArray(messages)) {
      result[field] = messages.filter((message): message is string => typeof message === 'string');
    }
  }
  return result;
}

/**
 * What a person reads after a refusal that is not about what they wrote or did: the same words for every action
 */
export const REFUSAL_WORDS = {
  noAnswer: 'Could not reach the server. Check your connection, then try again.',
  signedOut: 'You are signed out. Sign in, then try again.',
  notAllowed: 'You cannot do this any more. Reload the page.',
  gone: 'This is not here any more. Reload the page.',
  pageExpired: 'This page was open for too long. Reload it, then try again.',
  tooLarge: 'This is too large to send. Make it smaller, then try again.',
  tooManyTries: 'Too many tries. Wait a minute, then try again.',
} as const;

/**
 * What a person reads when an action did not work, and nobody knows more
 *
 * @param action The verb and the thing: "save the post"
 */
export const couldNot = (action: string): string => `We could not ${action}. Try again.`;

// The words of the server are about a field or a rule, or about what another person changed first
const STATUSES_WITH_WORDS: readonly number[] = [HttpStatus.BAD_REQUEST, HttpStatus.CONFLICT, HttpStatus.UNPROCESSABLE_ENTITY];

/**
 * The words of the server for the person, or null when it wrote none
 */
function wordsOfServer(status: number, { category, message }: Record<string, unknown>, errors: Record<string, string[]>): string | null {
  const isForThePerson = category === 'business' || (category !== 'technical' && STATUSES_WITH_WORDS.includes(status));
  if (!isForThePerson || typeof message !== 'string' || message === '') {
    return null;
  }
  // The message of a validation is the first text and the number of the others: "Enter a name. (and 1 more error)"
  return (status === HttpStatus.BAD_REQUEST ? Object.values(errors)[0]?.[0] : undefined) ?? message;
}

/**
 * The words of a refusal that the server did not explain (#1595). Its text is then for a program ("Forbidden"): the person reads the
 * words of the application, which say what happened and what to do.
 */
export function refusalWords(status: number, failureMessage: string): string {
  switch (status) {
    // Without an answer of the server, the status of a result is 0
    case 0:
      return REFUSAL_WORDS.noAnswer;
    case HttpStatus.UNAUTHORIZED:
      return REFUSAL_WORDS.signedOut;
    case HttpStatus.FORBIDDEN:
      return REFUSAL_WORDS.notAllowed;
    case HttpStatus.NOT_FOUND:
      return REFUSAL_WORDS.gone;
    case HttpStatus.PAGE_EXPIRED:
      return REFUSAL_WORDS.pageExpired;
    case HttpStatus.PAYLOAD_TOO_LARGE:
      return REFUSAL_WORDS.tooLarge;
    case HttpStatus.TOO_MANY_REQUESTS:
      return REFUSAL_WORDS.tooManyTries;
    default:
      return failureMessage;
  }
}

/**
 * What a person reads after a refusal: the words that the server wrote for them, else the ones of the application. For the calls that do
 * not go through this client too (the password question, the second factor).
 *
 * @param body The JSON of the answer
 */
export function wordsOfRefusal(status: number, body: unknown, failureMessage: string): { message: string; isRule: boolean } {
  const envelope = typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {};
  const words = wordsOfServer(status, envelope, fieldErrors(envelope['errors']));
  return { message: words ?? refusalWords(status, failureMessage), isRule: words !== null };
}

/**
 * What the server answered, before the `data` is parsed: nothing (204), or the envelope with its message
 */
type ApiAnswer =
  | { ok: true; status: number; message: string; envelope: Record<string, unknown> | null }
  | (Extract<ApiResult<never>, { ok: false }> & { envelope: Record<string, unknown> | null });

interface CallOptions {
  /**
   * The request reaches the server also when the page closes at the same moment
   */
  keepalive?: boolean;
  /**
   * The person asked for it. Default: each change
   */
  isPress?: boolean;
  /**
   * The key of the text that the request saves
   */
  key?: string;
}

/**
 * Call the Knowii API, and say what failed and what worked: a message about a failure goes when the same action works
 */
async function callApi(
  method: ApiMethod,
  url: string,
  failureMessage: string,
  body?: unknown,
  signal?: AbortSignal,
  options?: CallOptions,
): Promise<ApiAnswer> {
  const answer = await send(method, url, failureMessage, body, signal, options);
  // Nobody reads about a request that the page itself stopped
  if (signal?.aborted !== true) {
    const action = actionKey(method, url);
    if (answer.ok) {
      actionWorked(action);
    } else {
      actionFailed(action, [answer.message, ...Object.values(answer.errors).flat()]);
    }
  }
  return answer;
}

/**
 * Send one request to the Knowii API (session cookie, JSON or a FormData) and read the envelope of the answer. It names the account of the
 * page (ADR 0107). Never throws.
 */
async function send(
  method: ApiMethod,
  url: string,
  failureMessage: string,
  body?: unknown,
  signal?: AbortSignal,
  { keepalive = false, isPress = method !== 'get', key }: CallOptions = {},
): Promise<ApiAnswer> {
  try {
    const response = await fetch(url, {
      // fetch() uppercases GET, POST, DELETE... but not PATCH: servers reject a lowercase "patch" method
      method: method.toUpperCase(),
      // A FormData body (a file, #1390) gets no Content-Type: the browser sets the multipart boundary
      headers: {
        ...(body instanceof FormData ? { Accept: 'application/json' } : jsonHeaders),
        ...socketHeaders(),
        ...pageAccountHeaders(),
        ...(key === undefined ? {} : { [TEXT_KEY_HEADER]: key }),
      },
      ...(body === undefined ? {} : { body: body instanceof FormData ? body : JSON.stringify(body) }),
      ...(signal === undefined ? {} : { signal }),
      ...(keepalive ? { keepalive } : {}),
    });

    if (response.ok) {
      pageAccountAnswered();
    }
    if (response.status === HttpStatus.NO_CONTENT) {
      return { ok: true, status: response.status, message: '', envelope: null };
    }

    // An answer without JSON (the page of a proxy) keeps its status: the server was reached, so it is not a lost connection
    const json: unknown = await response.json().catch(() => null);
    const envelope = typeof json === 'object' && json !== null ? (json as Record<string, unknown>) : {};

    if (!response.ok) {
      const { message, isRule } = wordsOfRefusal(response.status, envelope, failureMessage);
      hearPageAccount(envelope, isPress, message);
      return {
        ok: false,
        status: response.status,
        message,
        errors: fieldErrors(envelope['errors']),
        envelope,
        ...(isRule ? { isRule } : {}),
      };
    }
    if (json === null) {
      return { ok: false, status: response.status, message: failureMessage, errors: {}, envelope: null };
    }

    const message = typeof envelope['message'] === 'string' && envelope['message'] !== '' ? envelope['message'] : failureMessage;
    return { ok: true, status: response.status, message, envelope };
  } catch {
    return { ok: false, status: 0, message: refusalWords(0, failureMessage), errors: {}, envelope: null };
  }
}

/**
 * The refusal that a caller gets: without the envelope
 */
function refusalOf({ envelope, ...refusal }: Extract<ApiAnswer, { ok: false }>): Extract<ApiResult<never>, { ok: false }> {
  const ofPlan = planRefusalSchema.safeParse(envelope?.['metadata']);
  if (!ofPlan.success) {
    return refusal;
  }
  const planUrl = ofPlan.data.plan_url;
  return { ...refusal, isOfPlan: true, ...(planUrl === undefined ? {} : { planUrl }) };
}

/**
 * Call the Knowii API (session cookie, JSON) and parse the `data` of the response with the given schema.
 * Pass `null` as schema for responses without content (204).
 */
export async function apiRequest<T>(
  method: ApiMethod,
  url: string,
  schema: z.ZodType<T> | null,
  failureMessage: string,
  body?: unknown,
  signal?: AbortSignal,
): Promise<ApiResult<T>> {
  return resultOf(await callApi(method, url, failureMessage, body, signal), schema, failureMessage);
}

/**
 * `apiRequest()` for a new text of a person (#1981): a try after a lost answer has the key of the first one, and the text is saved once.
 * A form keeps one `TextKey` for each text and does nothing more with it.
 */
export async function apiTextRequest<T>(
  url: string,
  schema: z.ZodType<T>,
  failureMessage: string,
  body: unknown,
  textKey: TextKey,
): Promise<ApiTextResult<T>> {
  const key = textKeyNow(textKey);
  // What the person writes while this try runs is another text, with another key
  textKey.value = '';
  const answer = await callApi('post', url, failureMessage, body, undefined, { key });
  const result = resultOf(answer, schema, failureMessage);
  // A conflict says that the key has its text: the next press sends a new one. After any other refusal nobody knows whether an earlier try
  // is saved: the key stays, also when the person changes a word, and the server then says it instead of a second text
  if (!result.ok && result.status !== HttpStatus.CONFLICT) {
    textKey.value = key;
  }
  const saved = z.object({ saved_cuid: z.string() }).safeParse(answer.envelope?.['metadata']);
  return !result.ok && saved.success ? { ...result, savedCuid: saved.data.saved_cuid } : result;
}

/**
 * `apiRequest()` for a call without an answer to read (204) that reaches the server also when the page closes at the same moment
 */
export async function apiLastRequest(
  method: ApiMethod,
  url: string,
  failureMessage: string,
  body?: unknown,
): Promise<ApiResult<undefined>> {
  return resultOf<undefined>(await callApi(method, url, failureMessage, body, undefined, { keepalive: true }), null, failureMessage);
}

/**
 * `apiRequest()` for a change without an answer to read (204) that the page sends by itself, because the person read something: it is no
 * press, so a refusal says nothing a second time
 */
export async function apiOwnRequest(method: ApiMethod, url: string, failureMessage: string, body?: unknown): Promise<ApiResult<undefined>> {
  return resultOf<undefined>(await callApi(method, url, failureMessage, body, undefined, { isPress: false }), null, failureMessage);
}

/**
 * `apiRequest()` for a change whose refusal says more than its words: the result of a refusal holds the `metadata` as it came
 * (the next free times of the live rooms, #1933)
 */
export async function apiMetadataRequest<T>(
  method: ApiMethod,
  url: string,
  schema: z.ZodType<T> | null,
  failureMessage: string,
  body?: unknown,
): Promise<ApiMetadataResult<T>> {
  const answer = await callApi(method, url, failureMessage, body);
  return answer.ok ? resultOf(answer, schema, failureMessage) : { ...refusalOf(answer), metadata: answer.envelope?.['metadata'] };
}

/**
 * The parsed `data` of an answer, or its refusal
 */
function resultOf<T>(answer: ApiAnswer, schema: z.ZodType<T> | null, failureMessage: string): ApiResult<T> {
  if (!answer.ok) {
    return refusalOf(answer);
  }
  if (answer.envelope === null || schema === null) {
    return { ok: true, message: answer.message, data: undefined as T };
  }

  const parsed = schema.safeParse(answer.envelope['data']);
  if (!parsed.success) {
    return { ok: false, status: answer.status, message: failureMessage, errors: {} };
  }

  return { ok: true, message: answer.message, data: parsed.data };
}

/**
 * `apiRequest()` for a change that names the state it replaces: when another person changed that state first, the 409 holds
 * the state of now in `data`, and the result holds it in `current`.
 */
export async function apiReplaceRequest<T>(
  method: ApiMethod,
  url: string,
  schema: z.ZodType<T>,
  failureMessage: string,
  body: unknown,
): Promise<ApiReplaceResult<T>> {
  const answer = await callApi(method, url, failureMessage, body);
  const parsed = schema.safeParse(answer.envelope?.['data']);
  if (!answer.ok) {
    return { ...refusalOf(answer), ...(answer.status === HttpStatus.CONFLICT && parsed.success ? { current: parsed.data } : {}) };
  }

  return parsed.success
    ? { ok: true, message: answer.message, data: parsed.data }
    : { ok: false, status: answer.status, message: failureMessage, errors: {} };
}

/**
 * `apiReplaceRequest()` for a removal: a success holds nothing (204)
 */
export async function apiRemovalRequest<T>(url: string, schema: z.ZodType<T>, failureMessage: string): Promise<ApiRemovalResult<T>> {
  const answer = await callApi('delete', url, failureMessage);
  if (answer.ok) {
    return { ok: true, message: answer.message, data: undefined };
  }
  const current = answer.status === HttpStatus.CONFLICT ? schema.safeParse(answer.envelope?.['data']) : null;
  return { ...refusalOf(answer), ...(current?.success === true ? { current: current.data } : {}) };
}

/**
 * `apiRequest()` for an answer whose `metadata` holds more than nothing (the join of a community, #1396): the result
 * holds the parsed `data` and the parsed `metadata`. A refusal holds its `metadata` as it came.
 */
export async function apiRequestWith<T, M>(
  method: ApiMethod,
  url: string,
  schema: z.ZodType<T>,
  metadataSchema: z.ZodType<M>,
  failureMessage: string,
  body?: unknown,
): Promise<ApiMetadataResult<{ data: T; metadata: M }>> {
  const answer = await callApi(method, url, failureMessage, body);
  if (!answer.ok) {
    return { ...refusalOf(answer), metadata: answer.envelope?.['metadata'] };
  }

  const data = schema.safeParse(answer.envelope?.['data']);
  const metadata = metadataSchema.safeParse(answer.envelope?.['metadata']);
  if (!data.success || !metadata.success) {
    return { ok: false, status: answer.status, message: failureMessage, errors: {} };
  }

  return { ok: true, message: answer.message, data: { data: data.data, metadata: metadata.data } };
}

/**
 * `apiRequest()` for one page of a list (ADR 0011): a GET that parses the items of `data` with the given schema and the
 * pagination of `metadata`. A refusal keeps the message of the server, like every other call.
 */
export async function apiPageRequest<T>(
  url: string,
  itemSchema: z.ZodType<T>,
  failureMessage: string,
  signal?: AbortSignal,
): Promise<ApiResult<Paginated<T>>> {
  const result = await apiPageRequestWith(url, itemSchema, z.object({}), failureMessage, signal);
  return result.ok ? { ok: true, message: result.message, data: { items: result.data.items, pagination: result.data.pagination } } : result;
}

/**
 * `apiPageRequest()` for a list whose `metadata` holds more than the pagination (the numbers of the answers of an event,
 * #1515): `metadataSchema` names the other keys, and the result holds them in `metadata`.
 */
export async function apiPageRequestWith<T, M>(
  url: string,
  itemSchema: z.ZodType<T>,
  metadataSchema: z.ZodType<M>,
  failureMessage: string,
  signal?: AbortSignal,
): Promise<ApiResult<Paginated<T> & { metadata: M }>> {
  const answer = await callApi('get', url, failureMessage, undefined, signal);
  if (!answer.ok) {
    return refusalOf(answer);
  }

  const envelope = z
    .object({ data: z.array(itemSchema), metadata: z.object({ pagination: paginationSchema }) })
    .safeParse(answer.envelope ?? {});
  const metadata = metadataSchema.safeParse(answer.envelope?.['metadata']);
  if (!envelope.success || !metadata.success) {
    return { ok: false, status: answer.status, message: failureMessage, errors: {} };
  }

  return {
    ok: true,
    message: answer.message,
    data: { items: envelope.data.data, pagination: envelope.data.metadata.pagination, metadata: metadata.data },
  };
}
