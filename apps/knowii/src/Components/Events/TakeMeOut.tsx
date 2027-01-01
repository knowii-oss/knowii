import { useEffect, useRef, useState } from 'react';
import type { UserRecording } from '@knowii/common';
import { comingDayInWords, isolate, knowiiApiClient } from '@knowii/common';
import { Button, cn, ConfirmDialog, focusTargetClasses, useAccountTimeZone, useFocusAfterRemoval } from '@/Components/ui';
import { DidNotAgree } from './DidNotAgree';
import { EVENT_WORDS } from './event-words';
import { dayInWords } from './replay-film';
import { useWriteToUs } from './write-to-us';

const WORDS = EVENT_WORDS.takeMeOut;

// How long after the answer before the page asks whether the files are deleted. That takes seconds, and the words are true without it
const LOOKS_AGAIN_MS = [2, 4, 8, 16, 30].map((seconds) => seconds * 1000);

export interface TakeMeOutProps {
  own: UserRecording;
  /**
   * What our server says now. Null: it does not answer
   */
  look: () => Promise<UserRecording | null>;
  /**
   * The person went out a moment ago
   */
  onOut?: (now: UserRecording) => void;
  /**
   * The question opened, or it is closed and gave the focus back
   */
  onAsking?: (isOpen: boolean) => void;
  /**
   * In a list, the button needs the name of its event
   */
  isInList?: boolean;
}

/**
 * "Take me out" (#1941, ADR 0104), for the person themselves: whether they are in the replay, the question that is true for this replay, and
 * what is true after it. The words stand where the button was, and take the focus: nobody has to look at another page to know that it is done.
 * Whoever is in it without a yes, or still after they went out, can tell the host (DidNotAgree).
 */
export function TakeMeOut({ own: given, look, onOut, onAsking, isInList = false }: TakeMeOutProps) {
  // The last answer of our server, until the page brings the row again
  const [answer, setAnswer] = useState<{ to: UserRecording; now: UserRecording } | null>(null);
  const own = answer?.to === given ? answer.now : given;
  const [isAsking, setIsAsking] = useState(false);
  const says = useRef<HTMLParagraphElement>(null);
  const focus = useFocusAfterRemoval(() => says.current);
  const isOut = own.taken_out_at !== null;

  const isBeingDeleted = isOut && !own.kept_by_team && !own.files_deleted;
  const asks = useRef(look);
  useEffect(() => {
    asks.current = look;
  }, [look]);
  useEffect(() => {
    if (!isBeingDeleted) {
      return undefined;
    }
    let timer: number | undefined;
    let isGone = false;
    const next = (count: number) => {
      if (count === LOOKS_AGAIN_MS.length) {
        return;
      }
      timer = window.setTimeout(() => {
        void asks.current().then((now) => {
          if (isGone) {
            return;
          }
          if (now?.files_deleted === true) {
            setAnswer({ to: given, now });
          } else {
            next(count + 1);
          }
        });
      }, LOOKS_AGAIN_MS[count]);
    };
    next(0);
    return () => {
      isGone = true;
      window.clearTimeout(timer);
    };
  }, [isBeingDeleted, given]);

  const isIn = own.in_the_replay || own.in_a_newer_replay || own.stays_in_it;
  const didNotAgree = <DidNotAgree own={own} onAsked={(now) => setAnswer({ to: given, now })} onAsking={onAsking} isInList={isInList} />;
  if (own.agreed_at === null) {
    return (
      <>
        {/* Whoever told the host reads the answer, and nothing beside it */}
        {own.left_out && own.request === null && <p className="text-sm">{WORDS.notInIt}</p>}
        {didNotAgree}
      </>
    );
  }
  return (
    <div className="flex flex-col items-start gap-2">
      <p ref={says} tabIndex={-1} className={cn('text-sm wrap-anywhere', focusTargetClasses)}>
        {isOut ? (
          <WhatIsTrueNow own={own} />
        ) : !isIn && own.replay === 'other' ? (
          <>
            {!own.files_deleted && `${WORDS.saidYesOnly} `}
            <Another own={own} />
          </>
        ) : (
          whereTheyAre(own, isInList)
        )}
      </p>
      {!isOut && (isIn || !own.files_deleted) && (
        <Button
          variant="secondary"
          className="h-11 md:h-10"
          onClick={() => {
            setIsAsking(true);
            onAsking?.(true);
          }}
        >
          {WORDS.press}
          {isInList && <span className="sr-only">: {isolate(own.title)}</span>}
        </Button>
      )}
      {didNotAgree}
      <ConfirmDialog
        open={isAsking}
        onClose={() => setIsAsking(false)}
        onAfterClose={() => {
          focus.onAfterClose();
          onAsking?.(false);
        }}
        title={isIn ? WORDS.questionReplay : WORDS.questionRecording}
        description={
          <>
            {whatFollows(own)}
            <span className="mt-3 block">{WORDS.whatStays(own.can_manage_replay)}</span>
          </>
        }
        confirmLabel={WORDS.press}
        onConfirm={async () => {
          const result = await knowiiApiClient.users.recordings.takeOut(own.event);
          if (!result.ok) {
            return result.message;
          }
          setAnswer({ to: given, now: result.data });
          setIsAsking(false);
          focus.removed(undefined);
          onOut?.(result.data);
          return undefined;
        }}
      />
    </div>
  );
}

/** For a person whose yes counts, and a replay that shows the recording */
function whereTheyAre(own: UserRecording, isInList: boolean): string {
  if (own.in_the_replay) {
    return own.replay === 'published' ? WORDS.isIn : WORDS.isInUnseen;
  }
  if (own.in_a_newer_replay) {
    return WORDS.isInNewer;
  }
  if (own.stays_in_it) {
    return WORDS.staysInIt(isInList);
  }
  if (own.replay === 'deleted') {
    return `${WORDS.isDeleted} ${own.files_deleted ? WORDS.nothingOfYou : WORDS.saidYesOnly}`;
  }
  if (own.left_out) {
    return `${WORDS.saidYesOnly} ${WORDS.notInIt}`;
  }
  return own.files_deleted ? WORDS.nothingStored : WORDS.saidYes;
}

function whatFollows(own: UserRecording): string {
  if (own.in_a_newer_replay) {
    return WORDS.newer(own.can_be_made_again === true && !own.is_alone);
  }
  if (own.in_the_replay && own.can_be_made_again !== true) {
    return WORDS.staysOffline(own.replay === 'published', own.can_manage_replay, own.is_alone);
  }
  if (own.left_out) {
    return WORDS.notSeenThere;
  }
  if (!own.in_the_replay || own.replay !== 'published') {
    return own.is_alone ? WORDS.isAloneUnseen : WORDS.notSeen;
  }
  return own.is_alone ? WORDS.isAlone : WORDS.comesBack;
}

function WhatIsTrueNow({ own }: { own: UserRecording }) {
  const zone = useAccountTimeZone();
  const day = dayInWords(own.taken_out_at ?? new Date(), zone);
  return (
    <>
      <strong>{WORDS.isOut}</strong> {own.taken_out_by_team ? WORDS.byTeam(day) : WORDS.byYou(day)}{' '}
      {own.kept_by_team ? (
        // Their files are gone, and the film that shows them is not: no word here says that they are deleted
        WORDS.kept(comingDayInWords(own.goes_at ?? new Date(), zone), own.can_manage_replay)
      ) : (
        <>
          {own.files_deleted ? WORDS.deleted : WORDS.beingDeleted}{' '}
          {own.replay === 'published' ? (
            own.can_manage_replay ? (
              WORDS.notInItTeam
            ) : (
              <>
                {WORDS.notInIt}
                <OrWrite own={own} />
              </>
            )
          ) : own.replay === 'other' ? (
            <Another own={own} />
          ) : own.replay === 'deleted' ? (
            WORDS.isDeleted
          ) : own.replay === 'none' ? (
            // Whoever waits for an answer reads about it below
            own.request !== null && own.request.answer === null ? null : (
              WORDS.noReplay
            )
          ) : (
            WORDS.notWatched
          )}
        </>
      )}
    </>
  );
}

/**
 * A link or a film that the people who run the event added: nobody knows who is in it. Whoever runs the event tells nobody, they do it
 */
function Another({ own }: { own: UserRecording }) {
  const write = useWriteToUs();
  if (own.can_manage_replay) {
    return WORDS.isOtherTeam;
  }
  // The button that tells the host is under these words, or their answer
  return own.can_ask || own.request !== null ? (
    <>
      {WORDS.isOther}
      <OrWrite own={own} />
    </>
  ) : (
    <>
      {WORDS.isOther} {WORDS.isOtherTell}
      {write !== null && <>, or {write}</>}.
    </>
  );
}

/**
 * For a person whom the host does not help: " If you are heard or seen in it and the host cannot help you, write to us."
 * The answer "not in it" says it itself
 */
function OrWrite({ own }: { own: UserRecording }) {
  const write = useWriteToUs();
  return (
    write !== null &&
    own.request?.answer !== 'not_in_it' && (
      <>
        {' '}
        {WORDS.orWrite} {write}.
      </>
    )
  );
}
