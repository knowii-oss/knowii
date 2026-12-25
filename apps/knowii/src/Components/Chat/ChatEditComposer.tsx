import type { ChatMessage } from '@knowii/common';
import { ChatComposer } from './ChatComposer';

export interface ChatEditComposerProps {
  message: ChatMessage;
  communityCuid: string;
  onSave: (message: ChatMessage, body: string) => Promise<boolean>;
  onCancel: (message: ChatMessage) => void;
}

/**
 * The edit of an own message (#1582). It takes the place of the message field, at the bottom of the room or of the thread:
 * the whole width, and the same place for the hands. The message in the list says "Editing". Give it the cuid of the
 * message as `key`: the edit of another message starts with the text of that message.
 */
export function ChatEditComposer({ message, communityCuid, onSave, onCancel }: ChatEditComposerProps) {
  return (
    <ChatComposer
      id={`edit-${message.cuid}`}
      communityCuid={communityCuid}
      label="Edit your message"
      initialValue={message.body ?? ''}
      submitLabel="Save"
      autoFocus
      onSend={(body) => onSave(message, body)}
      onCancel={() => onCancel(message)}
    />
  );
}
