import { z } from 'zod';

/**
 * A member in a presence channel or an online list (#1187, ADR 0027): the public summary, identified by the cuid.
 * WARNING: aligned with Presence::info (Presence.php)
 */
export const presenceMemberSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  username: z.string(),
  avatar_url: z.string().nullable(),
});
export type PresenceMember = z.infer<typeof presenceMemberSchema>;

/**
 * A part of the line that says who is typing: the name of a member, or the words around the names
 */
export interface TypingPart {
  text: string;
  isName: boolean;
}

const typingName = (text: string): TypingPart => ({ text, isName: true });
const typingWords = (text: string): TypingPart => ({ text, isName: false });

/**
 * "Alice is typing", "Alice and Bob are typing", "Several people are typing" (#1187), in parts: the page shortens a long
 * name, never the words. Empty when nobody types.
 */
export function typingParts(names: readonly string[]): TypingPart[] {
  const [first, second] = names;
  if (first === undefined) {
    return [];
  }
  if (second === undefined) {
    return [typingName(first), typingWords(' is typing…')];
  }
  if (names.length === 2) {
    return [typingName(first), typingWords(' and '), typingName(second), typingWords(' are typing…')];
  }
  return [typingWords('Several people are typing…')];
}
