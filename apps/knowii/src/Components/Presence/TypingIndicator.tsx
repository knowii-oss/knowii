import type { PresenceMember } from '@knowii/common';
import { typingParts } from '@knowii/common';

/**
 * Who is typing (#1187). A polite live region: screen readers hear the change without losing their place, and hear the whole
 * line (`aria-atomic`), whatever part of it changed. It keeps its height of one line, so the field below does not move: a
 * long name is shortened at its end, in its own direction of writing, and the words around the names stay whole.
 */
export function TypingIndicator({ typists }: { typists: PresenceMember[] }) {
  return (
    <p
      aria-live="polite"
      aria-atomic="true"
      // The columns: a name, words, a name, words. The words take their width first. The names share the rest, and a name
      // that needs less than its share stays whole
      className="grid min-h-5 shrink-0 grid-cols-[minmax(0,auto)_auto_minmax(0,auto)_auto] justify-start text-xs text-muted italic"
    >
      {typingParts(typists.map((member) => member.name)).map((part, index) => (
        <span
          key={index}
          dir={part.isName ? 'auto' : undefined}
          className={part.isName ? 'truncate' : 'whitespace-pre only:whitespace-normal'}
        >
          {part.text}
        </span>
      ))}
    </p>
  );
}
