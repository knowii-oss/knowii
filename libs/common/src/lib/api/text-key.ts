/**
 * The header that names a text (#1981). WARNING: aligned with App\Support\TextKey::HEADER
 */
export const TEXT_KEY_HEADER = 'Idempotency-Key';

/**
 * The key of a text that a form sends: a second try has the same key, and the server saves the text once (ADR 0109). It lives as long as the
 * text, in the same place. Empty: the next try makes it. `apiTextRequest()` does the rest.
 */
export interface TextKey {
  value: string;
}

/**
 * For a form that starts again. `value`: the key that its text had before
 */
export function startTextKey(key: TextKey, value = ''): void {
  key.value = value;
}

/**
 * The key of the text that is in the form now
 */
export function textKeyNow(key: TextKey): string {
  // Not randomUUID(): an address without https does not have it
  key.value ||= Array.from(crypto.getRandomValues(new Uint8Array(16)), (one) => one.toString(16).padStart(2, '0')).join('');
  return key.value;
}
