import type { SyntheticEvent } from 'react';
import { useId, useState } from 'react';
import type { EventReplay, ReplayAnswer } from '@knowii/common';
import { accessEndInWords, isolate, MAX_LENGTH_REPLAY_REQUEST } from '@knowii/common';
import {
  Button,
  Dialog,
  DialogCloseButton,
  FormField,
  Select,
  Textarea,
  textLinkClasses,
  useAccountTimeZone,
  useFocusOnRefusal,
} from '@/Components/ui';
import { clock } from '@/Components/Video/film-words';
import { EVENT_WORDS } from './event-words';
import { isDue, nameIn, playFilmFrom } from './replay-film';
import type { PersonInReplay } from './ReplayPeople';

const WORDS = EVENT_WORDS.replayRequests;

// The choice "this person is not in the replay" beside the people
const NOBODY = '';

type Request = NonNullable<NonNullable<EventReplay['team']>['requests']>[number];

export interface ReplayRequestsProps {
  team: NonNullable<EventReplay['team']>;
  isPublished: boolean;
  hasFilm: boolean;
  // Who is in the film, with the names as the block has them
  people: NonNullable<EventReplay['team']>['people'];
  // A link changes only when the event is published and over
  canChangeLink: boolean;
  whatFollows: (person: PersonInReplay) => string;
  // Gives the words of a refusal that belongs beside the form. Null: it is done, or another replay is there now
  onAnswer: (request: Request, answer: ReplayAnswer) => Promise<string | null>;
  onAfterClose: () => void;
}

/**
 * The people who say that they are in the replay and did not agree (#1941), for the people who run the event, and the answer to each one. To
 * delete the replay is a button of EventReplay. This stays without a request too: its dialog gives the focus back after the last answer.
 */
export function ReplayRequests({
  team,
  isPublished,
  hasFilm,
  people: all,
  canChangeLink,
  whatFollows,
  onAnswer,
  onAfterClose,
}: ReplayRequestsProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  // Also while its dialog closes
  const [asked, setAsked] = useState<Request | null>(null);
  const [isOpen, setIsOpen] = useState(false);
  const [pressed, setWho] = useState<string | null>(null);
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | undefined>();
  const [sending, setSending] = useState(false);
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const requests = team.requests ?? [];
  // While the film is made, nobody can look who is in it. It can go while the dialog is open
  const canAnswer = team.source === 'link' || team.state === 'ready';
  const people = (all ?? []).filter((one) => one.cuid !== null && !one.is_out) as PersonInReplay[];
  const chosen = people.find(({ cuid }) => cuid === pressed);
  // The film can go, or a person in it, while the dialog is open. Without people there is one answer left
  const who = people.length === 0 || pressed === NOBODY ? NOBODY : (chosen?.cuid ?? null);
  const nameOf = (one: Request) => nameIn(team, one);
  const name = asked === null ? '' : nameOf(asked);

  const send = async (event: SyntheticEvent) => {
    event.preventDefault();
    if (asked === null || who === null || (who === NOBODY && reason.trim() === '')) {
      setError(who === null ? WORDS.chooseWho : WORDS.sayWhy);
      refused();
      return;
    }
    setSending(true);
    const refusal = await onAnswer(
      asked,
      who === NOBODY ? { answer: 'not_in_it', reason: reason.trim() } : { answer: 'taken_out', person: who },
    );
    setSending(false);
    setError(refusal ?? undefined);
    setIsOpen(refusal !== null);
  };

  return (
    <>
      {requests.length > 0 && (
        <div className="flex flex-col gap-3 rounded-xl border border-border-strong bg-well p-3 sm:p-4">
          <h4 className="text-sm font-extrabold">{WORDS.title(requests.length)}</h4>
          <ul className="flex flex-col divide-y divide-border">
            {requests.map((request) => {
              const at = request.at_ms === null ? null : Math.floor(request.at_ms / 1000);
              const day = accessEndInWords(request.due_at, zone);
              const follows = isDue(request) ? WORDS.isOver : isPublished ? WORDS.goesOffline(day) : WORDS.staysOffline(day);
              return (
                <li key={request.cuid} className="flex flex-col items-start gap-2 py-3 first:pt-0 last:pb-0">
                  <p className="text-sm wrap-anywhere">
                    {/* Two people can have the same name */}
                    <strong dir="auto">{request.name}</strong> <span className="text-muted">@{request.username}</span> {WORDS.says}
                    {at !== null && hasFilm && (
                      <button type="button" className={`${textLinkClasses} ml-1 cursor-pointer`} onClick={() => playFilmFrom(at)}>
                        {WORDS.play(clock(at))}
                      </button>
                    )}{' '}
                    {[
                      request.is_changed && (team.source === 'link' ? WORDS.isBeforeLink : WORDS.isBefore),
                      request.asked_before && WORDS.askedBefore,
                    ]
                      .filter(Boolean)
                      .join(' ')}
                  </p>
                  {request.sentence !== null && (
                    <q dir="auto" className="text-sm wrap-anywhere">
                      {request.sentence}
                    </q>
                  )}
                  <p className="text-sm">
                    {team.taken_out_at === null ? follows : WORDS.isKept}
                    {!canAnswer && ` ${WORDS.whenReady}`}
                  </p>
                  {canAnswer && (
                    <Button
                      className="h-11 md:h-10"
                      onClick={() => {
                        setAsked(request);
                        setWho(null);
                        setReason('');
                        setError(undefined);
                        setIsOpen(true);
                      }}
                    >
                      {WORDS.answer}
                      <span className="sr-only">: {isolate(nameOf(request))}</span>
                    </Button>
                  )}
                </li>
              );
            })}
          </ul>
        </div>
      )}
      <Dialog
        open={isOpen}
        onClose={() => setIsOpen(false)}
        onAfterClose={onAfterClose}
        title={WORDS.question(name)}
        description={WORDS.orDelete}
        hasUnsavedChanges={reason.trim() !== '' && !sending}
        sending={sending}
        footer={
          <>
            <DialogCloseButton>Cancel</DialogCloseButton>
            {canAnswer && (
              <Button type="submit" form={`${id}-form`} loading={sending} variant={chosen === undefined ? 'primary' : 'danger'}>
                {chosen === undefined ? WORDS.send : WORDS.takeOut}
              </Button>
            )}
          </>
        }
      >
        <form ref={fields} id={`${id}-form`} noValidate className="flex flex-col gap-3" onSubmit={(event) => void send(event)}>
          {!canAnswer && <p className="text-sm">{WORDS.whenReady}</p>}
          {team.source === 'link' && <p className="text-sm">{canChangeLink ? WORDS.changeLink : WORDS.changeLinkLater}</p>}
          {canAnswer && people.length > 0 && (
            <FormField
              label={WORDS.who(name)}
              hint={chosen !== undefined && `${whatFollows(chosen)} ${EVENT_WORDS.replayOut.reads(chosen.name)} ${WORDS.nothingBack}`}
              error={who === NOBODY ? undefined : error}
            >
              {(field) => (
                <Select
                  {...field}
                  options={[...people.map((one) => ({ value: one.cuid, label: one.name })), { value: NOBODY, label: WORDS.nobody(name) }]}
                  value={who}
                  onChange={(one) => {
                    setWho(one);
                    setError(undefined);
                  }}
                />
              )}
            </FormField>
          )}
          {canAnswer && who === NOBODY && (
            <FormField label={WORDS.why(name)} error={error}>
              {(field) => (
                <Textarea
                  {...field}
                  rows={3}
                  maxLength={MAX_LENGTH_REPLAY_REQUEST}
                  value={reason}
                  onChange={(event) => setReason(event.target.value)}
                />
              )}
            </FormField>
          )}
        </form>
      </Dialog>
    </>
  );
}
