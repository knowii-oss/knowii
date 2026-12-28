import { useRef, useState } from 'react';
import type { ApiResult, EventReplay as EventReplayData, EventReplayRequest } from '@knowii/common';
import { knowiiApiClient, MAX_LENGTH_EVENT_REPLAY_URL, safeHttpUrl, useAppData } from '@knowii/common';
import { FaCheck, FaEyeSlash } from 'react-icons/fa6';
import {
  Badge,
  Button,
  Card,
  ConfirmDialog,
  InputError,
  InputLabel,
  TextInput,
  useAccountTimeZone,
  useFocusAfterRemoval,
  useFocusAfterRender,
} from '@/Components/ui';
import { EVENT_WORDS } from './event-words';
import { ReplayMedia } from './ReplayMedia';

export interface EventReplayProps {
  ids: readonly [string, string, string];
  title: string;
  replay: EventReplayData;
  team: NonNullable<EventReplayData['team']>;
  onChanged: () => void;
}

type Action = 'publish' | 'take-back' | 'save' | 'never' | 'undo';

/**
 * The replay for the people who run the event (#1936): its state in one word, what the members read now, and what to do next.
 * Each button says what it does, and the sentence above it says who sees the result and who is told
 */
export function EventReplay({ ids, title, replay: given, team: givenTeam, onChanged }: EventReplayProps) {
  const { showToast } = useAppData();
  const zone = useAccountTimeZone();
  const focusAfterRender = useFocusAfterRender();
  const [busy, setBusy] = useState<Action | null>(null);
  const [error, setError] = useState<{ words: string; isOfField: boolean } | null>(null);
  // What the server answered to the last act. It shows until the page brings the event again, so the title never says the
  // state of before when it takes the focus
  const [answer, setAnswer] = useState<{ to: EventReplayData; now: EventReplayData } | null>(null);
  const replay = answer?.to === given ? answer.now : given;
  const team = replay.team ?? givenTeam;
  const [link, setLink] = useState('');
  const [changing, setChanging] = useState(false);
  const [removing, setRemoving] = useState(false);
  const heading = useRef<HTMLHeadingElement>(null);
  const field = useRef<HTMLInputElement>(null);
  const focusAfterRemoval = useFocusAfterRemoval(() => heading.current);
  const isPublished = replay.state === 'published';
  const status = team.state === 'none' ? 'none' : team.state === null ? 'missing' : isPublished ? 'published' : 'unpublished';

  // The controls of the state before go away: the title of the card takes the focus, and a screen reader reads the new state
  const done = (words: string, now: EventReplayData | null) => {
    showToast({ severity: 'success', summary: words });
    setChanging(false);
    setLink('');
    if (now !== null) {
      setAnswer({ to: given, now });
    }
    onChanged();
  };
  // A delete answers nothing: the state of now is asked. Without an answer, the next load of the page brings it
  const remove = async (): Promise<ApiResult<EventReplayData | null>> => {
    const removed = await knowiiApiClient.communities.events.replay.remove(...ids);
    if (!removed.ok) {
      return removed;
    }
    const now = await knowiiApiClient.communities.events.replay.get(...ids);
    return { ok: true, message: removed.message, data: now.ok ? now.data : null };
  };
  const run = async (action: Action, call: () => Promise<ApiResult<EventReplayData | null>>, words: string) => {
    if (busy !== null) {
      return;
    }
    setBusy(action);
    setError(null);
    const result = await call();
    setBusy(null);
    if (!result.ok) {
      // "There will be no replay" is beside the field, and its refusal is not about the link: the focus stays on the button
      const isOfField = field.current !== null && action !== 'never';
      setError({ words: Object.values(result.errors)[0]?.[0] ?? result.message, isOfField });
      if (isOfField) {
        field.current?.focus();
      }
      return;
    }
    done(words, result.data);
    focusAfterRender(() => heading.current);
  };
  const save = (input: EventReplayRequest) => () => knowiiApiClient.communities.events.replay.save(...ids, input);
  const sendLink = () => {
    if (safeHttpUrl(link.trim()) === null) {
      setError({ words: link.trim() === '' ? EVENT_WORDS.replayLinkMissing : EVENT_WORDS.replayLinkWrong, isOfField: true });
      field.current?.focus();
      return;
    }
    void (changing
      ? // The words above the button hold: a link that takes the place of a replay that another person removed is not published
        run('save', save({ url: link.trim(), ...(isPublished ? {} : { published: false }) }), EVENT_WORDS.replayDone.linkSaved)
      : run('publish', save({ url: link.trim(), published: true }), EVENT_WORDS.replayDone.published));
  };

  const until = replay.planned_until?.toString();
  const membersRead =
    replay.state === 'absent'
      ? EVENT_WORDS.replayMembersReadNothing
      : EVENT_WORDS.replayMembersRead(replay.state === 'planned' ? EVENT_WORDS.replayPlanned : EVENT_WORDS.replayUnavailable);
  const says = [
    status === 'published' ? EVENT_WORDS.replayPublishedWho : status === 'unpublished' ? EVENT_WORDS.replayUnpublishedWho : null,
    status === 'published' ? null : membersRead,
    replay.state === 'planned' && until !== undefined
      ? EVENT_WORDS.replayPlannedUntil(
          new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', ...(zone === null ? {} : { timeZone: zone }) }).format(
            new Date(until),
          ),
        )
      : null,
  ].filter((sentence) => sentence !== null);
  const tells = team.members_told ? EVENT_WORDS.replayTellsNobody : EVENT_WORDS.replayTells;
  const isForm = status === 'missing' || changing;
  const hint = changing
    ? isPublished
      ? EVENT_WORDS.replayNewLinkAtOnce
      : EVENT_WORDS.replayNewLinkLater
    : `${EVENT_WORDS.replayAtOnce} ${tells}`;

  return (
    <Card as="div" className="flex flex-col gap-4 p-4 sm:p-5">
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h3
          ref={heading}
          tabIndex={-1}
          className="scroll-mt-24 text-base font-extrabold focus-visible:outline-2 focus-visible:outline-primary"
        >
          {EVENT_WORDS.replay}
          <span className="sr-only">: {EVENT_WORDS.replayBadges[status]}</span>
        </h3>
        <span aria-hidden="true">
          <Badge
            variant={status === 'published' ? 'success' : status === 'unpublished' ? 'warning' : 'neutral'}
            {...(status === 'published' ? { icon: <FaCheck /> } : status === 'unpublished' ? { icon: <FaEyeSlash /> } : {})}
          >
            {EVENT_WORDS.replayBadges[status]}
          </Badge>
        </span>
      </div>
      <p className="text-sm">{says.join(' ')}</p>
      {team.state === 'ready' && !changing && <ReplayMedia url={team.url} video={team.video} title={title} />}

      {isForm && (
        <form
          noValidate
          className="flex flex-col gap-4"
          onSubmit={(event) => {
            event.preventDefault();
            sendLink();
          }}
        >
          <div>
            <InputLabel htmlFor="replay-link">{EVENT_WORDS.fieldReplayUrl}</InputLabel>
            <TextInput
              ref={field}
              id="replay-link"
              type="url"
              inputMode="url"
              autoComplete="off"
              wrapperClassName="mt-1"
              maxLength={MAX_LENGTH_EVENT_REPLAY_URL}
              value={link}
              onChange={(event) => setLink(event.target.value)}
              invalid={error?.isOfField === true}
              aria-describedby={`replay-consent replay-hint${error?.isOfField === true ? ' replay-error' : ''}`}
            />
            <InputError id="replay-error" className="mt-2" message={error?.isOfField === true ? error.words : undefined} />
            <p id="replay-consent" className="mt-1 text-xs text-muted">
              {EVENT_WORDS.replayConsent}
            </p>
          </div>
          <p id="replay-hint" className="text-sm">
            {hint}
          </p>
          <InputError message={error?.isOfField === false ? error.words : undefined} />
          <div className="flex flex-wrap gap-2">
            <Button type="submit" className="h-11 md:h-10" loading={busy === 'publish' || busy === 'save'}>
              {changing ? EVENT_WORDS.replaySaveLink : EVENT_WORDS.replayPublish}
            </Button>
            {changing ? (
              <Button
                variant="secondary"
                className="h-11 md:h-10"
                onClick={() => {
                  setChanging(false);
                  setError(null);
                  focusAfterRender(() => heading.current);
                }}
              >
                Cancel
              </Button>
            ) : (
              replay.state === 'planned' && (
                <Button
                  variant="secondary"
                  className="h-11 md:h-10"
                  loading={busy === 'never'}
                  onClick={() => void run('never', save({ state: 'none' }), EVENT_WORDS.replayDone.never)}
                >
                  {EVENT_WORDS.replayNever}
                </Button>
              )
            )}
          </div>
        </form>
      )}

      {!isForm && (
        <>
          {status === 'unpublished' && (
            <p id="replay-hint" className="text-sm">
              {EVENT_WORDS.replayAtOnce} {tells}
            </p>
          )}
          <InputError message={error?.words} />
          <div className="flex flex-wrap gap-2">
            {status === 'none' && (
              <Button
                variant="secondary"
                className="h-11 md:h-10"
                loading={busy === 'undo'}
                onClick={() => void run('undo', remove, EVENT_WORDS.replayDone.undone)}
              >
                {EVENT_WORDS.replayUndo}
              </Button>
            )}
            {status === 'unpublished' && (
              <Button
                className="h-11 md:h-10"
                aria-describedby="replay-hint"
                loading={busy === 'publish'}
                onClick={() => void run('publish', save({ published: true }), EVENT_WORDS.replayDone.published)}
              >
                {EVENT_WORDS.replayPublish}
              </Button>
            )}
            {status === 'published' && (
              <Button
                variant="secondary"
                className="h-11 md:h-10"
                loading={busy === 'take-back'}
                onClick={() => void run('take-back', save({ published: false }), EVENT_WORDS.replayDone.takenBack)}
              >
                {EVENT_WORDS.replayTakeBack}
              </Button>
            )}
            {team.state === 'ready' && (
              <>
                <Button
                  variant="secondary"
                  className="h-11 md:h-10"
                  onClick={() => {
                    setLink(team.url ?? '');
                    setError(null);
                    setChanging(true);
                    focusAfterRender(() => field.current);
                  }}
                >
                  {EVENT_WORDS.replayChangeLink}
                </Button>
                <Button variant="secondary" className="h-11 md:h-10" onClick={() => setRemoving(true)}>
                  {EVENT_WORDS.replayRemove}
                </Button>
              </>
            )}
          </div>
        </>
      )}

      <ConfirmDialog
        open={removing}
        onClose={() => setRemoving(false)}
        onAfterClose={focusAfterRemoval.onAfterClose}
        title={EVENT_WORDS.replayRemoveQuestion}
        description={isPublished ? EVENT_WORDS.replayRemoveExplanation : EVENT_WORDS.replayRemoveUnpublishedExplanation}
        confirmLabel={EVENT_WORDS.replayRemove}
        onConfirm={async () => {
          const result = await remove();
          if (!result.ok) {
            return result.message;
          }
          setRemoving(false);
          // The dialog gives the focus back to "Remove", which is gone: the title takes it once the dialog is closed
          focusAfterRemoval.removed(undefined);
          done(EVENT_WORDS.replayDone.removed, result.data);
          return undefined;
        }}
      />
    </Card>
  );
}
