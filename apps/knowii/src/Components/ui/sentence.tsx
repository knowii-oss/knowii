import type { ReactNode } from 'react';
import { Fragment } from 'react';

/**
 * A sentence of the application with texts that a member wrote: a name, a title. Each of these texts takes its direction from
 * its own letters (`dir="auto"`), and the words around it keep theirs. For the title of a dialog, a toast, a button.
 *
 * ```tsx
 * <ConfirmDialog title={sentence`Delete ${space.name}?`} />
 * ```
 *
 * One element, so that a flex container does not take the sentence apart. A text for an attribute (`aria-label`) stays a string.
 */
export function sentence(words: TemplateStringsArray, ...texts: readonly string[]): ReactNode {
  return (
    <span>
      {words.map((word, index) => (
        // The words and the texts of one sentence never change their order
        <Fragment key={index}>
          {word}
          {index < texts.length && <span dir="auto">{texts[index]}</span>}
        </Fragment>
      ))}
    </span>
  );
}
