import { useSyncExternalStore } from 'react';
import { COPY_WORDS } from '@/Components/Comments/gone-words';
import { Button, Textarea } from '@/Components/ui';
import type { TypedText } from '@/typed-texts';
import { useCopy } from '@/use-copy';

export interface UnsentWordsProps {
  id: string;
  text: TypedText;
  /**
   * Why the words were not sent, and what the member can do
   */
  label: string;
  button: string;
  words: Parameters<ReturnType<typeof useCopy>>[1];
  /**
   * The member does not need the words any more. Absent: they stay for as long as their place is open
   */
  onDiscard?: () => void;
}

/**
 * What the member typed for a place where it cannot go any more: a thread or a message that is deleted. The words stay, to read and to
 * copy
 */
export function UnsentWords({ id, text, label, button, words, onDiscard }: UnsentWordsProps) {
  const copyText = useCopy();
  const value = useSyncExternalStore(text.subscribe, text.get);
  if (value.trim() === '') {
    return null;
  }

  return (
    <div className="flex shrink-0 flex-col gap-2">
      <div role="alert" className="text-sm">
        <label htmlFor={id}>{label}</label>
      </div>
      <Textarea id={id} readOnly rows={2} className="min-h-16" value={value} onFocus={(event) => event.currentTarget.select()} />
      <div className="flex flex-wrap gap-2">
        <Button variant="secondary" size="sm" className="touch-target" onClick={() => void copyText(value, words)}>
          {button}
        </Button>
        {onDiscard && (
          <Button variant="ghost" size="sm" className="touch-target" onClick={onDiscard}>
            Discard
          </Button>
        )}
      </div>
    </div>
  );
}

/**
 * The words of an edit whose message is deleted
 */
export function LostEdit({ cuid, text, onDiscard }: { cuid: string; text: TypedText; onDiscard: () => void }) {
  return (
    <UnsentWords
      id={`unsent-edit-${cuid}`}
      text={text}
      label="Your message was deleted. You can copy your words."
      button={COPY_WORDS.button}
      words={COPY_WORDS}
      onDiscard={onDiscard}
    />
  );
}
