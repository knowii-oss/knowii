import { safeHttpUrl } from '@knowii/common';

/**
 * An address that a person typed: with its scheme, or a name with a dot and no space ("example.com/notes"). Null for
 * another text and for another scheme
 */
export function webAddressIn(text: string): string | null {
  const typed = text.trim();
  if (/^https?:\/\//i.test(typed)) {
    return /\s/.test(typed) ? null : safeHttpUrl(typed);
  }
  return /^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.\p{L}{2,}(:\d+)?([/?#]\S*)?$/u.test(typed) ? safeHttpUrl(`https://${typed}`) : null;
}

/**
 * Whether a text is an address and nothing else: a scheme, "www.", a path or a port says it. "Node.js" has the form of an
 * address too, and is a title more often: the picker searches for it
 */
export const isSurelyAddress = (text: string): boolean => webAddressIn(text) !== null && /^(https?:\/\/|www\.)|[/?#:]/i.test(text.trim());
