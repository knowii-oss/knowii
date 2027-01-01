import type { SyntheticEvent } from 'react';
import { useId, useState } from 'react';
import type { UserRecording } from '@knowii/common';
import { comingDayInWords, HttpStatus, isolate, knowiiApiClient, MAX_LENGTH_REPLAY_REQUEST } from '@knowii/common';
import {
  Button,
  Checkbox,
  cn,
  Dialog,
  DialogCloseButton,
  focusTargetClasses,
  FormField,
  InputError,
  Textarea,
  textLinkClasses,
  useAccountTimeZone,
  useFocusAfterRemoval,
} from '@/Components/ui';
import { clock } from '@/Components/Video/film-words';
import { EVENT_WORDS } from './event-words';
import { dayInWords, isDue, placeOfFilm } from './replay-film';
import { useWriteToUs } from './write-to-us';

const WORDS = EVENT_WORDS.didNotAgree;

interface DidNotAgreeProps {
  own: UserRecording;
  onAsked: (now: UserRecording) => void;
  /**
   * The question opened, or it is closed and gave the focus back
   */
  onAsking?: ((isOpen: boolean) => void) | undefined;
  isInList: boolean;
}

/**
 * "I did not agree" (#1941, ADR 0104), for a person who is in the replay without a yes, or still after they went out, and the answer
 */
export function DidNotAgree({ own, onAsked, onAsking, isInList }: DidNotAgreeProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  const [isAsking, setIsAsking] = useState(false);
  // The place of the film when the question opened. 0: it did not start, or no film is there
  const [at, setAt] = useState(0);
  const [isHere, setIsHere] = useState(true);
  const [sentence, setSentence] = useState('');
  const [error, setError] = useState<string | undefined>();
  const [sending, setSending] = useState(false);
  const focus = useFocusAfterRemoval(() => document.getElementById(`${id}-says`));
  // `other`: a link, or a film that the people who run the event added. The members watch it too
  const isOnline = own.replay === 'published' || own.replay === 'other';
  const question = own.taken_out_at !== null ? WORDS.questionOut : own.left_out ? WORDS.questionLeftOut : WORDS.question;

  const open = () => {
    setAt(placeOfFilm());
    setIsHere(true);
    setSentence('');
    setError(undefined);
    setIsAsking(true);
    onAsking?.(true);
  };
  const send = async (event: SyntheticEvent) => {
    event.preventDefault();
    setSending(true);
    const result = await knowiiApiClient.users.recordings.ask(own.event, {
      ...(at > 0 && isHere ? { at_ms: at * 1000 } : {}),
      ...(sentence.trim() === '' ? {} : { sentence: sentence.trim() }),
    });
    setSending(false);
    if (!result.ok) {
      setError(result.status === HttpStatus.NOT_FOUND ? WORDS.gone : (Object.values(result.errors)[0]?.[0] ?? result.message));
      return;
    }
    onAsked(result.data);
    setIsAsking(false);
  };

  return (
    <>
      {own.request !== null && (
        <p id={`${id}-says`} tabIndex={-1} className={cn('text-sm wrap-anywhere', focusTargetClasses)}>
          {WORDS.told(dayInWords(own.request.sent_at, zone))} {whatFollowed(own.request, isOnline, zone)}
          {own.request.answer === 'not_in_it' && <IfNot isOnPage={!isInList} />}
        </p>
      )}
      {own.can_ask && (
        <p className="text-sm">
          {question}{' '}
          <button type="button" className={cn(textLinkClasses, 'cursor-pointer')} onClick={open}>
            {WORDS.tell}
            {isInList && <span className="sr-only">: {isolate(own.title)}</span>}
          </button>
        </p>
      )}
      <Dialog
        open={isAsking}
        onClose={() => setIsAsking(false)}
        onAfterClose={() => {
          focus.onAfterClose();
          onAsking?.(false);
        }}
        title={question}
        description={[own.replay === 'other' ? WORDS.whatOther : WORDS.what, isOnline ? WORDS.online : WORDS.offline, WORDS.reads].map(
          (words) => (
            <span key={words} className="mt-3 block first:mt-0">
              {words}
            </span>
          ),
        )}
        hasUnsavedChanges={sentence.trim() !== '' && !sending}
        sending={sending}
        footer={
          <>
            <DialogCloseButton>Cancel</DialogCloseButton>
            <Button type="submit" form={`${id}-form`} loading={sending}>
              {WORDS.tell}
            </Button>
          </>
        }
      >
        <form id={`${id}-form`} noValidate className="flex flex-col gap-4" onSubmit={(event) => void send(event)}>
          {at > 0 && (
            <label className="flex min-h-11 cursor-pointer items-center gap-3 text-sm md:min-h-8">
              <Checkbox checked={isHere} onChange={(event) => setIsHere(event.target.checked)} />
              <span>{WORDS.here(clock(at))}</span>
            </label>
          )}
          <FormField label={WORDS.sentence} hint={WORDS.sentenceHint}>
            {(field) => (
              <Textarea
                {...field}
                rows={3}
                maxLength={MAX_LENGTH_REPLAY_REQUEST}
                value={sentence}
                onChange={(event) => setSentence(event.target.value)}
              />
            )}
          </FormField>
          <InputError message={error} />
        </form>
      </Dialog>
    </>
  );
}

/**
 * For a person who does not agree with the answer "not in it": " If you do not agree with this, you can report the event on its page, or write to us."
 */
function IfNot({ isOnPage }: { isOnPage: boolean }) {
  const write = useWriteToUs();
  return (
    <>
      {' '}
      {WORDS.ifNot} {isOnPage ? WORDS.report : WORDS.reportIfOpen}
      {write !== null && <>, or {write}</>}.
    </>
  );
}

function whatFollowed(request: NonNullable<UserRecording['request']>, isOnline: boolean, zone: string | null): string {
  const day = comingDayInWords(request.due_at, zone);
  if (request.answer !== null) {
    return {
      taken_out: WORDS.takenOut,
      not_in_it: WORDS.notInIt(request.reason === null ? null : isolate(request.reason)),
      gone: WORDS.isGone,
    }[request.answer];
  }
  return isDue(request) ? WORDS.noAnswer : isOnline ? WORDS.goesOffline(day) : WORDS.staysOffline(day);
}
