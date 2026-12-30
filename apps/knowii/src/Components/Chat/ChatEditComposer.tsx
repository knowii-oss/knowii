import type { ChatMessage } from '@knowii/common';
import { ChatComposer } from './ChatComposer';
import type { Readers } from '@/Components/Spaces/readers';
import type { TypedText } from '@/typed-texts';

export interface ChatEditComposerProps {
  message: ChatMessage;
  /**
   * The text of the edit: it starts with the text of the message, or with what the member typed before the form went away
   */
  text: TypedText;
  communityCuid: string;
  readers?: Readers | null | undefined;
  onSave: (message: ChatMessage, body: string) => Promise<boolean>;
  onCancel: (message: ChatMessage) => void;
  onFocusLost: () => void;
  onHold: (holds: boolean) => void;
}

/**
 * The edit of an own message (#1582). It takes the place of the message field, at the bottom of the room or of the thread:
 * the whole width, and the same place for the hands. The message in the list says "Editing". Give it the cuid of the
 * message as `key`: the edit of another message starts with the text of that message.
 */
export function ChatEditComposer({ message, text, communityCuid, readers, onSave, onCancel, onFocusLost, onHold }: ChatEditComposerProps) {
  // Its words can only be copied: nobody reads them there
  const isDeleted = Boolean(message.deleted_at);
  return (
    <>
      {isDeleted && (
        <p role="alert" className="text-sm">
          Your message was deleted. Insert the image or the video in your words, then copy them.
        </p>
      )}
      <ChatComposer
        id={`edit-${message.cuid}`}
        communityCuid={communityCuid}
        copyOnly={isDeleted}
        readers={isDeleted ? null : readers}
        label="Edit your message"
        text={text}
        submitLabel="Save"
        autoFocus
        onSend={(body) => onSave(message, body)}
        onCancel={() => onCancel(message)}
        onFocusLost={onFocusLost}
        onHold={onHold}
      />
    </>
  );
}
