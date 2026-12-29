import { useEffect, useRef, useState } from 'react';
import { FaGlobe } from 'react-icons/fa6';
import { cn } from '@/Components/ui';
import type { Readers } from './readers';
import { isReadOutside } from './readers';
import type { AudienceOptions } from './readers-words';
import { readersSentence } from './readers-words';

export interface AudienceNoticeProps extends AudienceOptions {
  /**
   * For `aria-describedby` of the field, while `readers` is known
   */
  id: string;
  /**
   * What `readersOf` says now. Null: no line
   */
  readers: Readers | null | undefined;
  /**
   * For a screen reader only: the words of the empty field say it to the eyes (a chat)
   */
  hidden?: boolean;
  className?: string | undefined;
}

// Long enough for a screen reader that finishes its sentence first. The words are at the field too
const SAID_MS = 5000;

/**
 * Who can read a text, in one sentence between the label and the field (#1581). A person knows it before they write.
 *
 * It follows the space: a manager changes who reads it while the person writes, and the sentence changes in the open form. A screen
 * reader then says it one time, from the form that has the focus: a page can have the field of a comment and the one of a reply. A
 * new name of the community changes no reader, so nothing is said.
 *
 * Render it without readers too: it holds the region that says a line that comes later.
 */
export function AudienceNotice({ id, readers, hidden = false, className, ...options }: AudienceNoticeProps) {
  const [said, setSaid] = useState(false);
  const region = useRef<HTMLSpanElement>(null);
  const key = readers ? [readers.who, readers.anyoneCanJoin, readers.free].join() : null;
  const lastKey = useRef(key);

  useEffect(() => {
    if (lastKey.current === key) {
      return;
    }
    lastKey.current = key;
    // The form, or the whole dialog around it: its buttons are not in the form
    const place = region.current?.closest('[role="dialog"]') ?? region.current?.closest('form, [data-composer]');
    const isWriting = key !== null && place?.contains(document.activeElement) === true;
    setSaid(isWriting);
    if (!isWriting) {
      return;
    }
    const timer = window.setTimeout(() => setSaid(false), SAID_MS);
    return () => window.clearTimeout(timer);
  }, [key]);

  const words = readers ? readersSentence(readers, options) : null;
  return (
    <>
      {words !== null && (
        <p id={id} className={cn(hidden ? 'sr-only' : 'flex items-start gap-1.5 text-sm wrap-anywhere text-muted', className)}>
          {isReadOutside(readers) && <FaGlobe aria-hidden="true" className="mt-0.5 size-4 shrink-0" />}
          {words}
        </p>
      )}
      <span ref={region} role="status" className="sr-only">
        {said && words}
      </span>
    </>
  );
}
