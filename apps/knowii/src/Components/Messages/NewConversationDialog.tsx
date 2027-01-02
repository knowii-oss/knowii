import type { KeyboardEvent } from 'react';
import { useMemo, useState } from 'react';
import type { Author, Conversation } from '@knowii/common';
import {
  knowiiApiClient,
  MAX_CONVERSATION_PARTICIPANTS,
  MAX_LENGTH_CHAT_MESSAGE,
  newConversationFormSchema,
  startTextKey,
  useAppData,
} from '@knowii/common';
import { FaPaperPlane } from 'react-icons/fa6';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { WHO_READS_MESSAGES } from '@/Components/Communities/first-steps-words';
import {
  Button,
  Dialog,
  DialogCloseButton,
  InputError,
  MarkdownEditor,
  SEND_KEYS,
  sendKeyHint,
  sendWithKey,
  useFocusOnRefusal,
  whatIsMissing,
} from '@/Components/ui';
import { MemberPicker } from './MemberPicker';
import { wordsBesideFields } from '@/refusal-words';

export interface NewConversationDialogProps {
  open: boolean;
  communityCuid: string;
  currentUserCuid: string;
  // Members chosen when the dialog opens ("Send a message" on a member page)
  initialMembers?: Author[];
  onClose: () => void;
  onStarted: (conversation: Conversation) => void;
  /**
   * An earlier try is saved with other words or for other people (#1981). The form stays open
   */
  onSavedBefore?: () => void;
}

/**
 * Write to one or more members of the community (#1186): choose them, write the first message, send. Writing again to
 * the same single member continues the conversation with them.
 */
export function NewConversationDialog({
  open,
  communityCuid,
  currentUserCuid,
  initialMembers,
  onClose,
  onStarted,
  onSavedBefore,
}: NewConversationDialogProps) {
  const { showToast } = useAppData();
  // The parent gives the dialog a new key each time it opens: the state starts again from these values
  const [members, setMembers] = useState<Author[]>(initialMembers ?? []);
  const [body, setBody] = useState('');
  const [errors, setErrors] = useState<{ participants?: string | undefined; body?: string | undefined }>({});
  const [sending, setSending] = useState(false);
  const [key] = useState({ value: '' });
  // An image or a video that waits in the box of the message
  const [waits, setWaits] = useState<string | null>(null);
  const mentions = useMentionSource(communityCuid);
  const images = useImageUploader(communityCuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, communityCuid),
    [communityCuid],
  );

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();

  const send = async () => {
    const parsed = newConversationFormSchema.safeParse({ participant_cuids: members.map((member) => member.cuid), body });
    if (!parsed.success) {
      const issues = parsed.error.issues;
      setErrors({
        participants: issues.find((issue) => issue.path[0] === 'participant_cuids')?.message,
        body: issues.find((issue) => issue.path[0] === 'body')?.message,
      });
      refused();
      return;
    }
    setSending(true);
    const result = await knowiiApiClient.communities.conversations.start(communityCuid, parsed.data, key);
    setSending(false);
    if (!result.ok) {
      if (result.savedCuid !== undefined) {
        onSavedBefore?.();
      }
      const atFields: typeof errors = {};
      const beside = wordsBesideFields(result, (field, text) => {
        // "participant_cuids.0" is one of the people
        const place = /^participant_cuids(\.|$)/.test(field) ? 'participants' : field === 'body' ? 'body' : null;
        if (place === null) {
          return false;
        }
        atFields[place] ??= text;
        return true;
      });
      setErrors(atFields);
      refused();
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    onStarted(result.data);
  };

  // The button is off only while an image or a video waits
  const sendByKey = (event: KeyboardEvent<HTMLFormElement | HTMLInputElement>) => sendWithKey(event, () => undefined);

  return (
    <Dialog
      open={open}
      onClose={onClose}
      hasUnsavedChanges={(body.trim() !== '' || waits !== null) && !sending}
      sending={sending}
      size="lg"
      title="New message"
      description={WHO_READS_MESSAGES}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button type="submit" form="new-conversation-form" disabled={waits !== null} loading={sending} aria-keyshortcuts={SEND_KEYS}>
            <FaPaperPlane aria-hidden="true" />
            Send
          </Button>
        </>
      }
    >
      <form
        ref={fields}
        id="new-conversation-form"
        noValidate
        onSubmit={(event) => {
          event.preventDefault();
          void send();
        }}
        onKeyDown={(event) => {
          sendByKey(event);
          // The name of a member is searched while the person types: Enter in that field chooses one, and never sends
          if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
            event.preventDefault();
          }
        }}
        className="flex flex-col gap-4"
      >
        <div>
          <MemberPicker
            id="new-conversation-members"
            label="To"
            communityCuid={communityCuid}
            value={members}
            onChange={(chosen) => {
              setMembers(chosen);
              setErrors({ ...errors, participants: undefined });
            }}
            excludeCuids={[currentUserCuid]}
            max={MAX_CONVERSATION_PARTICIPANTS - 1}
            autoFocus={(initialMembers ?? []).length === 0}
            onKeyDown={sendByKey}
            invalid={!!errors.participants}
            errorId={errors.participants ? 'new-conversation-members-error' : undefined}
          />
          <InputError id="new-conversation-members-error" className="mt-2" message={errors.participants} />
        </div>
        <div>
          <label htmlFor="new-conversation-body" className="block text-sm font-bold text-primary">
            Message
          </label>
          <MarkdownEditor
            id="new-conversation-body"
            value={body}
            onChange={(next) => {
              setBody(next);
              if (next.trim() === '') {
                // What the person writes after that is another message
                startTextKey(key);
              }
            }}
            renderPreview={renderPreview}
            mentions={mentions}
            images={images}
            rows={4}
            row={{ missing: whatIsMissing('send', waits), hint: sendKeyHint('send') }}
            onWaits={setWaits}
            readOnly={sending}
            maxLength={MAX_LENGTH_CHAT_MESSAGE}
            autoFocus={(initialMembers ?? []).length > 0}
            invalid={!!errors.body}
            aria-describedby={errors.body ? 'new-conversation-body-error' : undefined}
          />
          <InputError id="new-conversation-body-error" className="mt-2" message={errors.body} />
        </div>
      </form>
    </Dialog>
  );
}
