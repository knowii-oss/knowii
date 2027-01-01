import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import type { ApiReplaceResult, EventReplay as EventReplayData, EventReplayRequest, ReplayAnswer } from '@knowii/common';
import {
  accessEndInWords,
  HttpStatus,
  isolate,
  knowiiApiClient,
  MAX_LENGTH_EVENT_REPLAY_URL,
  safeHttpUrl,
  toDate,
  useAppData,
} from '@knowii/common';
import { FaDownload } from 'react-icons/fa6';
import {
  Badge,
  Button,
  buttonClasses,
  Card,
  cn,
  ConfirmDialog,
  focusInView,
  focusWentAway,
  InputError,
  InputLabel,
  TextInput,
  useAccountTimeZone,
  useFocusAfterRemoval,
  useFocusAfterRender,
} from '@/Components/ui';
import { REPLAY_BADGES } from './event-state-badges';
import { EVENT_WORDS } from './event-words';
import { dayInWords, filmInWords, isDue, lastWholeDay, missingInWords, nameIn, sizeInWords } from './replay-film';
import type { NextReplayProps } from './NextReplay';
import { NextReplay, onlyInThisReplay } from './NextReplay';
import { ReplayMedia } from './ReplayMedia';
import type { PersonInReplay } from './ReplayPeople';
import { ReplayPeople } from './ReplayPeople';
import { ReplayRequests } from './ReplayRequests';

export interface EventReplayProps {
  ids: readonly [string, string, string];
  title: string;
  replay: EventReplayData;
  team: NonNullable<EventReplayData['team']>;
  onChanged: () => void;
  /**
   * Why the replay cannot be published yet: the film of a session that ended early is there before the end of the event (#1940)
   */
  notYet?: string | null;
  /**
   * The event is published and not over: what the members read about its replay stands under their answer
   */
  isBefore?: boolean;
}

type Action = 'publish' | 'take-back' | 'save' | 'never' | 'undo' | 'make-next' | 'stop-next';

const OUT = EVENT_WORDS.replayOut;
const NEXT = EVENT_WORDS.nextReplay;

/**
 * A question about the replay of the moment it opened: what comes meanwhile does not change its words
 */
interface Question {
  act: 'remove' | 'again' | 'take-out' | 'publish-next' | 'delete-next';
  version: string;
  person?: string;
  /**
   * To take a person out of the replay of now, and not of a newer one alone
   */
  isOfNow?: boolean;
  title: string;
  words: ReactNode;
  label: string;
  done: string;
}

/**
 * The fields of a request without the version that the person saw: `save` adds it
 */
type Change = EventReplayRequest extends infer R ? (R extends unknown ? Omit<R, 'expected_version'> : never) : never;

// The refusals that say that the page is an old one: the replay, the event or the right of the person changed meanwhile
const OLD_PAGE: readonly number[] = [
  HttpStatus.BAD_REQUEST,
  HttpStatus.FORBIDDEN,
  HttpStatus.NOT_FOUND,
  HttpStatus.CONFLICT,
  HttpStatus.UNPROCESSABLE_ENTITY,
];

/**
 * The focus is nowhere, because this control had it and is gone. It stays where it is in every other case
 */
const isOneOf = (people: NonNullable<EventReplayData['team']>['people'] | undefined, cuid: string): boolean =>
  (people ?? []).some((person) => person.cuid === cuid);
const wentAwayWith = (control: Element | null): boolean => focusWentAway() && control?.isConnected === false;

/**
 * The replay for the people who run the event (#1936): its state in one word, what the members read now, and what to do next.
 * Each button says what it does, and the sentence above it says who sees the result and who is told.
 *
 * Several people can run an event. Each act names the version that this person saw, and the server refuses it when another replay is
 * there: the block then shows the replay of now, with the words of the server. A change that another person makes shows at once, and
 * the block says so. A link that is typed and not sent stays in both cases, and after an own "Undo": "There will be no replay" can be a
 * mistake. Every other act forgets it.
 *
 * The film of a recording comes by itself (#1940): the block says what happens with it, and a screen reader hears once that it is there or
 * that there is none. The members read nothing of it. Under the film are the names of who is in it (#1941),
 * and "Take out" for a person who asked for it. The film is then made again without them and comes back by itself, or only this team keeps it.
 * A newer replay has its own block under this one (NextReplay), and the questions about it are here.
 */
export function EventReplay({ ids, title, replay: given, team: givenTeam, onChanged, notYet = null, isBefore = false }: EventReplayProps) {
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
  // The last question, also while its dialog closes
  const [question, setQuestion] = useState<Question | null>(null);
  const [isAsking, setIsAsking] = useState(false);
  const heading = useRef<HTMLHeadingElement>(null);
  const field = useRef<HTMLInputElement>(null);
  const focusAfterRemoval = useFocusAfterRemoval(() => heading.current);
  const isPublished = replay.state === 'published';
  const { version } = team;
  const status =
    team.state === null
      ? team.is_recorded
        ? 'waiting'
        : 'missing'
      : team.state !== 'ready'
        ? team.state
        : isPublished
          ? 'published'
          : 'unpublished';
  const { film } = team;
  const nextState = team.next?.state ?? null;
  const filmIs = film === null ? null : sizeInWords(film);
  const isComing = status === 'uploading' || status === 'waiting' || status === 'making' || status === 'failed';
  const dayOf = (date: Date | string) =>
    new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', ...(zone === null ? {} : { timeZone: zone }) }).format(toDate(date));
  const filmSays = filmInWords(team, team.recording_until === null ? null : lastWholeDay(toDate(team.recording_until), zone));
  const missing = missingInWords(team.missing_ms, film?.duration_ms ?? null);
  // Somebody was taken out (#1941): it is made again without them, or it cannot be made again and nobody can publish it any more
  const isMadeAgain = team.is_made_again && isComing && status !== 'failed';
  const isKept = team.taken_out_at !== null;
  // After its last day, until the next minute deletes it: nobody gets the film any more
  const isOver = isKept && film === null;
  // Its film is gone, or it goes then: a link takes its place, and nothing has to be removed first
  const isGone = team.reason === 'taken_out';
  const goes = team.goes_at === null ? null : accessEndInWords(team.goes_at, zone);
  const isSomebodyOut = team.is_made_again || isKept;
  // Two people in it can have the same name
  const named = (all: typeof team.people) =>
    all?.map((person) => (person.name === null ? person : { ...person, name: nameIn(team, person) })) ?? null;
  const people = named(team.people);
  const out = (people ?? []).filter((person) => person.is_out).map(({ name }) => (name === null ? OUT.somebody : isolate(name)));
  const badge = isMadeAgain ? 'again' : isKept ? 'kept' : isGone ? 'none' : status;

  // The last control of the block that had the focus
  const lastFocused = useRef<Element | null>(null);
  // The last version that this person made or was told about. Null: they made the next one, and no answer said which one it is
  const known = useRef<string | null>(version);
  const [isChangedElsewhere, setIsChangedElsewhere] = useState(false);
  // The film came by itself, or it will not come: said once, for a person who does not see the block
  const [arrived, setArrived] = useState<string | null>(null);
  // The film of a recording comes by itself (#1939): it waits, it is made, and then it is there. Nobody changed it in another place
  const isOnItsWay = isComing && status !== 'uploading';
  const wasOnItsWay = useRef(isOnItsWay);
  const hasFilm = film !== null;
  // Nobody said yes to the recording: no replay comes, and no row says so
  const isEmpty = team.state === null && team.reason === 'empty';
  const news = hasFilm
    ? isPublished
      ? OUT.publishedAgain
      : EVENT_WORDS.replayReadyToCheck
    : status === 'failed' || isEmpty
      ? filmSays
      : null;
  const newsNow = useRef(news);
  const wasSomebodyOut = useRef(isSomebodyOut);
  // Before the effect that reads it
  useEffect(() => {
    newsNow.current = news;
  }, [news]);
  useEffect(() => {
    const isOwn = known.current === null || known.current === version;
    known.current = version;
    const isNewlyOut = isSomebodyOut && !wasSomebodyOut.current;
    wasSomebodyOut.current = isSomebodyOut;
    const isByItself = isNewlyOut || isOnItsWay || (wasOnItsWay.current && (hasFilm || isEmpty));
    wasOnItsWay.current = isOnItsWay;
    // Without a row the version stays, so nobody else can have changed it
    setArrived((!isOwn || isEmpty) && isByItself ? (isNewlyOut ? OUT.news : newsNow.current) : null);
    if (isOwn) {
      return;
    }
    setIsChangedElsewhere(!isByItself);
    setError(null);
    // The control that had the focus went away with the state before
    if (heading.current !== null && wentAwayWith(lastFocused.current)) {
      focusInView(heading.current);
    }
  }, [version, isOnItsWay, hasFilm, isEmpty, isSomebodyOut]);
  // Why the newer replay cannot be published now. Null: it can, once it is ready
  const nextNotYet = notYet ?? ((team.requests ?? []).some(isDue) ? EVENT_WORDS.replayRequests.isOver : null);
  // Another person stopped or deleted the newer replay, or one of its buttons went for another reason, and it had the focus
  useEffect(() => {
    if (heading.current !== null && wentAwayWith(lastFocused.current)) {
      focusInView(heading.current);
    }
  }, [nextState, team.next === null, team.next?.can_be_made, nextNotYet]);

  // A refusal can take the whole block away: the event was cancelled or moved meanwhile. Its words are then a message of the page
  const unsaid = useRef<string | null>(null);
  useEffect(() => {
    unsaid.current = null;
  }, [given]);
  useEffect(
    () => () => {
      if (unsaid.current !== null) {
        showToast({ severity: 'error', summary: unsaid.current });
      }
    },
    [showToast],
  );

  const show = (now: EventReplayData) => {
    known.current = now.team?.version ?? null;
    setAnswer({ to: given, now });
  };
  // The controls of the state before go away: the title of the card takes the focus, and a screen reader reads the new state
  const done = (words: string, now: EventReplayData | null, keepsLink = false) => {
    showToast({ severity: 'success', summary: words });
    setChanging(false);
    if (!keepsLink) {
      setLink('');
    }
    setError(null);
    setIsChangedElsewhere(false);
    if (now === null) {
      known.current = null;
    } else {
      show(now);
    }
    onChanged();
  };
  // Gives whether another replay is there: the block shows it, and the person decides again
  const refused = (result: { status: number; current?: EventReplayData | null }, words: string): boolean => {
    if (!OLD_PAGE.includes(result.status)) {
      return false;
    }
    setIsChangedElsewhere(false);
    if (result.current != null) {
      show(result.current);
    }
    unsaid.current = words;
    onChanged();
    return result.status === HttpStatus.CONFLICT;
  };
  // A delete answers nothing: the state of now is asked. Without an answer, the next load of the page brings it
  const remove = async (seen: string, what: 'remove' | 'removeNext' = 'remove'): Promise<ApiReplaceResult<EventReplayData | null>> => {
    const removed = await knowiiApiClient.communities.events.replay[what](...ids, seen);
    if (!removed.ok) {
      return removed;
    }
    const now = await knowiiApiClient.communities.events.replay.get(...ids);
    return { ok: true, message: removed.message, data: now.ok ? now.data : null };
  };
  const run = async (action: Action, call: () => Promise<ApiReplaceResult<EventReplayData | null>>, words: string) => {
    if (busy !== null) {
      return;
    }
    setBusy(action);
    setError(null);
    const result = await call();
    setBusy(null);
    if (!result.ok) {
      const said = Object.values(result.errors)[0]?.[0] ?? result.message;
      const isOther = refused(result, said);
      if (action === 'make-next' || action === 'stop-next') {
        // Its button is under this block, far from the words of an error here
        unsaid.current = null;
        showToast({ severity: 'error', summary: result.message });
        focusAfterRender(() => (wentAwayWith(lastFocused.current) ? heading.current : null));
        return;
      }
      // "There will be no replay" is beside the field, and its refusal is not about the link: the focus stays on the button. The
      // same for another replay, unless the button went away with the state before
      const isOfField = field.current !== null && action !== 'never' && !isOther;
      setError({ words: said, isOfField });
      if (isOfField) {
        field.current?.focus();
      }
      focusAfterRender(() => (wentAwayWith(lastFocused.current) ? heading.current : null));
      return;
    }
    // "Undo" brings the field back, with the link that this person typed before somebody said "There will be no replay"
    done(words, result.data, action === 'never' || action === 'undo');
    focusAfterRender(() => heading.current);
  };
  const save = (input: Change) => () =>
    knowiiApiClient.communities.events.replay.save(...ids, { ...input, expected_version: version } as EventReplayRequest);
  const sendLink = () => {
    if (safeHttpUrl(link.trim()) === null) {
      setError({ words: link.trim() === '' ? EVENT_WORDS.replayLinkMissing : EVENT_WORDS.replayLinkWrong, isOfField: true });
      field.current?.focus();
      return;
    }
    void (changing && !isKept && !isGone
      ? // The words above the button hold: the first link after a removal that this person was told about is not published
        run('save', save({ url: link.trim(), ...(isPublished ? {} : { published: false }) }), EVENT_WORDS.replayDone.linkSaved)
      : run('publish', save({ url: link.trim(), published: true }), EVENT_WORDS.replayDone.published));
  };

  const ask = (act: 'remove' | 'again') => {
    const isRecording = team.source === 'recording';
    const isLeft = isGone || team.reason === 'empty' || team.reason === 'expired';
    setQuestion({
      act,
      version,
      ...(act === 'again'
        ? {
            title: EVENT_WORDS.replayTryAgainQuestion,
            words: EVENT_WORDS.replayTryAgainExplanation,
            label: EVENT_WORDS.replayTryAgain,
            done: EVENT_WORDS.replayDone.again,
          }
        : isComing
          ? {
              title: isLeft ? EVENT_WORDS.replayRemoveQuestion : EVENT_WORDS.replayRemoveRecordingQuestion,
              words: isLeft ? EVENT_WORDS.replayRemoveRestExplanation : EVENT_WORDS.replayRemoveRecordingExplanation,
              label: EVENT_WORDS.replayRemove,
              done: EVENT_WORDS.replayDone.recordingRemoved,
            }
          : filmIs !== null
            ? {
                title: EVENT_WORDS.replayDeleteQuestion,
                words: isPublished
                  ? EVENT_WORDS.replayDeleteExplanation(filmIs, isRecording)
                  : EVENT_WORDS.replayDeleteUnpublishedExplanation(filmIs, isRecording),
                label: EVENT_WORDS.replayDelete,
                done: EVENT_WORDS.replayDone.deleted,
              }
            : {
                title: EVENT_WORDS.replayRemoveQuestion,
                words: isPublished ? EVENT_WORDS.replayRemoveExplanation : EVENT_WORDS.replayRemoveUnpublishedExplanation,
                label: EVENT_WORDS.replayRemove,
                done: EVENT_WORDS.replayDone.removed,
              }),
    });
    setIsAsking(true);
  };
  const paragraphs = (sentences: string[]) =>
    sentences.map((words) => (
      <span key={words} className="mt-3 block first:mt-0">
        {words}
      </span>
    ));
  const actOnNext: NextReplayProps['onAct'] = (act, next) => {
    if (act === 'make' || act === 'stop') {
      const { makeNext } = knowiiApiClient.communities.events.replay;
      void run(`${act}-next`, () => (act === 'make' ? makeNext(...ids, next.version) : remove(next.version, 'removeNext')), NEXT.done[act]);
    } else {
      const goesForGood = [NEXT.publishWhat(filmIs), ...onlyInThisReplay(next, zone), `${EVENT_WORDS.replayAtOnce} ${tells}`];
      const words = paragraphs(act === 'publish' ? goesForGood : [NEXT.deleteWhat]);
      setQuestion({ act: `${act}-next`, version: next.version, title: NEXT.question[act], words, label: NEXT[act], done: NEXT.done[act] });
      setIsAsking(true);
    }
  };

  const writeLink = (first: string) => {
    // A link that was typed when another person published theirs is still there
    setLink((typed) => (typed.trim() === '' ? first : typed));
    setError(null);
    setChanging(true);
    focusAfterRender(() => field.current);
  };

  const whatFollows = ({ cuid, name }: PersonInReplay): string => {
    // A deleted account that stayed is somebody, and whoever is out is not
    const isLastOf = (all: typeof team.people) => (all ?? []).every((person) => person.cuid === cuid || person.is_out);
    const { next } = team;
    const comesToo = next?.can_be_made_again === true && !isLastOf(next.people);
    const ofNext = !isOneOf(next?.people, cuid) ? '' : comesToo ? NEXT.outComes(name) : NEXT.outGoes(name);
    if (!isOneOf(team.people, cuid)) {
      return ofNext;
    }
    const isLast = isLastOf(team.people);
    const canCome = team.can_be_made_again === true;
    // The replay of a cancelled event comes back with its event: there is no "Publish" for it
    const later = notYet === null ? `${OUT.comes(name)} ${OUT.afterPublish}` : OUT.comes(name);
    const ofNow = !canCome
      ? [OUT.staysOffline(name, goes, isPublished, isLast), notYet === null ? null : OUT.linkLater].filter(Boolean).join(' ')
      : isLast
        ? OUT.isLast
        : isPublished
          ? [OUT.comesBack(name, team.has_unwatched_session), team.has_unwatched_session ? OUT.unwatched : null].filter(Boolean).join(' ')
          : later;
    return ofNext === '' ? ofNow : `${ofNow} ${ofNext}`;
  };
  const askOut = ({ cuid, name }: PersonInReplay) => {
    // A person who is only in the newer replay takes nothing from the members
    const isOfNow = isOneOf(team.people, cuid);
    const canCome = team.can_be_made_again === true || !isOfNow;
    const follows = whatFollows({ cuid, name });
    setQuestion({
      act: 'take-out',
      version,
      person: cuid,
      isOfNow,
      title: isOfNow ? OUT.question(name) : NEXT.outQuestion(name),
      words: paragraphs([OUT.asked(name), follows, OUT.reads(name)]),
      label: OUT.takeOut,
      done: !isOfNow ? NEXT.outDone(name) : canCome ? OUT.done(name) : OUT.doneKept,
    });
    setIsAsking(true);
  };

  const answerRequest = async (request: { cuid: string }, input: ReplayAnswer): Promise<string | null> => {
    const result = await knowiiApiClient.communities.events.replay.answer(...ids, request.cuid, input);
    if (!result.ok) {
      const words = Object.values(result.errors)[0]?.[0] ?? result.message;
      if (!refused(result, words)) {
        return words;
      }
      // Somebody else answered
      setError({ words, isOfField: false });
    } else {
      done(EVENT_WORDS.replayRequests.done, result.data);
    }
    return null;
  };

  const until = replay.planned_until?.toString();
  // The section about the replay is on the page of a member only when the event is published and over
  const isRead = replay.state !== 'absent' && (notYet === null || (isBefore && replay.state === 'planned'));
  const membersRead = !isRead
    ? EVENT_WORDS.replayMembersReadNothing
    : isBefore
      ? EVENT_WORDS.replayMembersReadBefore
      : EVENT_WORDS.replayMembersRead(
          { again: EVENT_WORDS.replayAgain, planned: EVENT_WORDS.replayPlanned }[replay.state as string] ?? EVENT_WORDS.replayUnavailable,
        );
  const canPublish = status === 'unpublished' && !isKept && !(team.requests ?? []).some(isDue);
  const says = [
    isMadeAgain ? OUT.madeAgain : null,
    filmSays,
    isMadeAgain && replay.state === 'again' ? (team.has_unwatched_session ? OUT.unwatched : OUT.byItself) : null,
    team.is_made_again && isComing ? OUT.deleteCopies : null,
    isKept ? OUT.kept(new Intl.ListFormat('en').format(out.length === 0 ? [OUT.somebody] : out), out.length > 1) : null,
    isOver
      ? OUT.isOver
      : goes === null
        ? null
        : (people ?? []).some((person) => !person.is_out)
          ? OUT.keptWhat(goes)
          : OUT.keptNobody(goes),
    (isKept || isGone) && notYet !== null ? OUT.linkLater : null,
    status === 'published' ? EVENT_WORDS.replayPublishedWho : null,
    canPublish ? (film === null ? EVENT_WORDS.replayUnpublishedWho : EVENT_WORDS.replayReadyToCheck) : null,
    canPublish ? notYet : null,
    team.made_again_at !== null && !isKept ? OUT.madeAgainOn(dayInWords(team.made_again_at, zone)) : null,
  ].filter((sentence) => sentence !== null);
  // What the members read, in a smaller voice under what happens with the film
  const readsNow = [
    status === 'published' ? null : membersRead,
    isRead && replay.state === 'planned' && until !== undefined ? EVENT_WORDS.replayPlannedUntil(dayOf(until)) : null,
    status === 'failed' && !isGone ? EVENT_WORDS.replayRemoveFirst : null,
    team.source === 'link' && team.is_recorded ? EVENT_WORDS.replayRecordedToo : null,
    team.is_full ? NEXT.isFull : null,
  ].filter((sentence) => sentence !== null);
  const tells = team.members_told ? EVENT_WORDS.replayTellsNobody : EVENT_WORDS.replayTells;
  const isForm = status === 'missing' || changing;
  const hint =
    !changing || isKept || isGone
      ? `${isKept && !isOver ? `${OUT.linkReplaces} ` : ''}${EVENT_WORDS.replayAtOnce} ${tells}`
      : [
          isPublished ? EVENT_WORDS.replayNewLinkAtOnce : EVENT_WORDS.replayNewLinkLater,
          ...((team.requests ?? []).length > 0 ? [EVENT_WORDS.replayRequests.linkIsNoAnswer] : []),
        ].join(' ');

  return (
    <Card
      as="div"
      className="flex flex-col gap-4 p-4 sm:p-5"
      onFocus={(event) => {
        lastFocused.current = event.target;
      }}
      // One film at a time: with a newer replay there are two players, and two sounds at once help nobody
      onPlayCapture={(event) => {
        event.currentTarget.querySelectorAll('video').forEach((film) => film !== event.target && film.pause());
      }}
    >
      <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h3
          ref={heading}
          tabIndex={-1}
          className="scroll-mt-24 text-base font-extrabold focus-visible:outline-2 focus-visible:outline-primary"
        >
          {EVENT_WORDS.replay}
          <span className="sr-only">: {EVENT_WORDS.replayBadges[badge]}</span>
        </h3>
        <span aria-hidden="true">
          <Badge {...REPLAY_BADGES[badge]} />
        </span>
      </div>
      {/* Always there: a screen reader says the words that come in it */}
      <p role="status" className={isChangedElsewhere ? 'text-sm font-bold' : 'sr-only'}>
        {isChangedElsewhere ? EVENT_WORDS.replayChangedElsewhere : arrived}
      </p>
      {isComing ? (
        <div className="flex flex-col gap-2">
          <p className="text-sm">{says.join(' ')}</p>
          <p className="text-xs text-muted">{readsNow.join(' ')}</p>
        </div>
      ) : (
        // The names of who is out can be long
        <p className="text-sm wrap-anywhere">{[...says, ...readsNow].join(' ')}</p>
      )}
      <ReplayRequests
        team={team}
        isPublished={isPublished}
        hasFilm={film !== null && !changing}
        people={people}
        canChangeLink={notYet === null}
        whatFollows={whatFollows}
        onAnswer={answerRequest}
        onAfterClose={focusAfterRemoval.onAfterClose}
      />
      {team.state === 'ready' && !isOver && !changing && (
        <div className="flex flex-col gap-2">
          <ReplayMedia ids={ids} media={team} title={title} onChanged={onChanged} />
          {filmIs !== null && (
            <p className="text-xs text-muted">
              <span>{EVENT_WORDS.replayFilm(filmIs)}</span>
              {team.source === 'recording' && !isKept && `. ${OUT.copy}`}
            </p>
          )}
          {missing !== null && <p className="text-sm">{missing}</p>}
          <ReplayPeople people={people} onAsk={askOut} />
        </div>
      )}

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
              {changing && !isKept && !isGone ? EVENT_WORDS.replaySaveLink : EVENT_WORDS.replayPublish}
            </Button>
            {changing ? (
              <Button
                variant="secondary"
                className="h-11 md:h-10"
                onClick={() => {
                  setChanging(false);
                  setLink('');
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
          {canPublish && notYet === null && (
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
                onClick={() => void run('undo', () => remove(version), EVENT_WORDS.replayDone.undone)}
              >
                {EVENT_WORDS.replayUndo}
              </Button>
            )}
            {team.can_try_again && (
              <Button className="h-11 md:h-10" onClick={() => ask('again')}>
                {EVENT_WORDS.replayTryAgain}
              </Button>
            )}
            {isMadeAgain && replay.state === 'again' && (
              <Button
                variant="secondary"
                className="h-11 md:h-10"
                loading={busy === 'take-back'}
                onClick={() => void run('take-back', save({ published: false }), OUT.notByItselfDone)}
              >
                {OUT.notByItself}
              </Button>
            )}
            {(isKept || isGone) && notYet === null && (
              <Button variant={isKept ? 'secondary' : 'primary'} className="h-11 md:h-10" onClick={() => writeLink('')}>
                {isKept ? OUT.addLink : EVENT_WORDS.replayAddLink}
              </Button>
            )}
            {isComing && status !== 'uploading' && team.state !== null && (
              <Button variant="secondary" className="h-11 md:h-10" onClick={() => ask('remove')}>
                {EVENT_WORDS.replayRemove}
              </Button>
            )}
            {canPublish && notYet === null && (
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
                onClick={() =>
                  void run(
                    'take-back',
                    save({ published: false }),
                    film === null ? EVENT_WORDS.replayDone.takenBack : EVENT_WORDS.replayDone.filmTakenBack,
                  )
                }
              >
                {EVENT_WORDS.replayTakeBack}
              </Button>
            )}
            {team.state === 'ready' && !isOver && (
              <>
                {film !== null && (
                  <a href={film.download_url} download className={cn(buttonClasses({ variant: 'secondary' }), 'h-11 md:h-10')}>
                    <FaDownload aria-hidden="true" />
                    {EVENT_WORDS.replayDownload}
                  </a>
                )}
                {film === null && notYet === null && (
                  <Button variant="secondary" className="h-11 md:h-10" onClick={() => writeLink(team.url ?? '')}>
                    {EVENT_WORDS.replayChangeLink}
                  </Button>
                )}
                <Button variant="secondary" className="h-11 md:h-10" onClick={() => ask('remove')}>
                  {film === null ? EVENT_WORDS.replayRemove : EVENT_WORDS.replayDelete}
                </Button>
              </>
            )}
          </div>
        </>
      )}

      {team.next !== null && (
        <NextReplay
          ids={ids}
          title={title}
          next={{ ...team.next, people: named(team.next.people) }}
          isPublished={isPublished}
          notYet={nextNotYet}
          busy={busy}
          onAct={actOnNext}
          onAskOut={askOut}
          onChanged={onChanged}
        />
      )}

      <ConfirmDialog
        open={isAsking}
        onClose={() => setIsAsking(false)}
        onAfterClose={focusAfterRemoval.onAfterClose}
        title={question?.title}
        description={
          question && [
            question.words,
            question.act === 'remove' && nextState !== null
              ? ` ${team.source === 'link' ? NEXT.goesTooWithRecordings : NEXT.goesToo}`
              : null,
          ]
        }
        confirmLabel={question?.label}
        confirmVariant={question?.act === 'again' ? 'primary' : 'danger'}
        onConfirm={async () => {
          const seen = question?.version ?? version;
          const result: ApiReplaceResult<EventReplayData | null> =
            question?.act === 'again'
              ? await knowiiApiClient.communities.events.replay.save(...ids, { state: 'waiting', expected_version: seen })
              : question?.person !== undefined
                ? await knowiiApiClient.communities.events.replay.takeOut(...ids, question.person)
                : question?.act === 'publish-next'
                  ? await knowiiApiClient.communities.events.replay.publishNext(...ids, seen)
                  : await remove(seen, question?.act === 'delete-next' ? 'removeNext' : 'remove');
          if (!result.ok) {
            if (!refused(result, result.message)) {
              return result.message;
            }
            // The question was about another replay
            setIsAsking(false);
            focusAfterRemoval.removed(undefined);
            setError({ words: result.message, isOfField: false });
            return undefined;
          }
          setIsAsking(false);
          // The dialog gives the focus back to its button, which is gone: the title takes it once the dialog is closed
          focusAfterRemoval.removed(undefined);
          // What came of it, and not what the question said: the recording can have gone meanwhile
          const isKeptNow = question?.isOfNow === true && result.data?.team?.taken_out_at != null;
          done(isKeptNow ? OUT.doneKept : (question?.done ?? EVENT_WORDS.replayDone.removed), result.data);
          return undefined;
        }}
      />
    </Card>
  );
}
