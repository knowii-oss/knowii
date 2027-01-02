import '@/zod-setup';
import '@fontsource-variable/noto-sans/wght.css';
import '@/styles.css';

import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import type {
  Author,
  ChatMessage,
  Community,
  CommunityResource,
  LessonQuiz as Quiz,
  OwnershipOffer,
  Page,
  RoomRecording,
} from '@knowii/common';
import { AppDataProvider, knowiiApiClient, useAppData } from '@knowii/common';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { OwnershipOfferCard } from '@/Components/Communities/OwnershipOfferCard';
import { MemberIdentity } from '@/Components/Members/MemberIdentity';
import { LessonQuiz } from '@/Components/SpacePages/LessonQuiz';
import { MembersDialog } from '@/Components/Programs/MembersDialog';
import { SaveBar } from '@/Components/Programs/SaveBar';
import { ResourceCard } from '@/Components/Resources/ResourceCard';
import { PageRows } from '@/Components/SpacePages/PageRows';
import {
  applyTheme,
  Badge,
  Button,
  ConfirmDialog,
  Dialog,
  DialogCloseButton,
  MarkdownContent,
  NoAccessPanel,
  Toaster,
} from '@/Components/ui';
import ActionSection from '@/Components/ActionSection';
import { OwnedCommunitiesNotice } from '@/Pages/Profile/Partials/OwnedCommunitiesNotice';
import type { MakesConnection } from '@/Components/Rooms/connection';
import { GROUP_WORDS } from '@/Components/Rooms/group-words';
import { RoomFrame } from '@/Components/Rooms/RoomFrame';
import { RoomSession } from '@/Components/Rooms/room-session';
import { ROOM_DEVICES_KEY } from '@/Components/Rooms/room-devices';
import { ROOM_WORDS } from '@/Components/Rooms/room-words';
import type { FalseConnection } from './false-room';
import { FalseRoomApi, ROOM_IDS } from './false-room-api';
import { fakeEcho } from './fake-echo';

/*
 * The page of tools/test/large-text.mjs: what a person must reach, in a browser whose text is at 200 %. The live room is the real one, with
 * the false media server and the false API of the specs. The page looks for faults that no test in jsdom sees: it has no layout.
 *
 * Without a question in its address, it opens each case in a frame of each size. With `?case=`, it shows this case and looks at it.
 */

interface Case {
  show: (render: (content: ReactNode) => void) => Promise<unknown>;
  /**
   * The controls that are on the screen without any scroll
   */
  stays?: readonly string[];
}

const SIZES = [
  [360, 740],
  [1280, 720],
] as const;

const wait = (ms: number) => new Promise((done) => setTimeout(done, ms));

// The chat of the room hears a live channel
Object.defineProperty(window, 'Echo', { value: fakeEcho });
const MESSAGE = {
  ...{
    cuid: 'm1',
    body_html: '<p>Do we look at the notes in pairs, or all together?</p>',
    parent_cuid: null,
    reply_count: 0,
    reactions: [],
  },
  ...{ author: { cuid: 'u2', name: 'Ben Host', username: 'ben', avatar_url: null }, created_at: new Date() },
} as unknown as ChatMessage;

const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };

/**
 * The buttons that stand in front: the last window that is open, or the page
 */
const controls = (): HTMLElement[] => {
  const front = [...document.querySelectorAll<HTMLElement>('[role=dialog]')].at(-1) ?? document.body;
  return [...front.querySelectorAll<HTMLElement>('button, a[href], input, select, summary, [role=switch]')].filter((one) =>
    one.checkVisibility({ opacityProperty: true, visibilityProperty: true }),
  );
};
const wordsOf = (one: HTMLElement) => (one.getAttribute('aria-label') ?? one.textContent).trim();

async function press(words: string): Promise<void> {
  for (let looks = 0; looks < 400; looks += 1) {
    const control = controls().find((one) => wordsOf(one).startsWith(words));
    if (control) {
      control.click();
      await wait(400);
      return;
    }
    await wait(50);
  }
  throw new Error(`No "${words}". There is: ${controls().map(wordsOf).join(', ')}`);
}

function picture(): MediaStream {
  const canvas = document.createElement('canvas');
  canvas.width = 640;
  canvas.height = 360;
  const pen = canvas.getContext('2d');
  if (pen) {
    pen.fillStyle = '#568';
    pen.fillRect(0, 0, 640, 360);
  }
  return canvas.captureStream(1);
}

interface RoomLook {
  isHost?: boolean;
  recording?: Partial<RoomRecording>;
  others?: readonly string[];
  /**
   * The names of the buttons to press, one after the other, from the door on
   */
  presses?: readonly string[];
  then?: (api: FalseRoomApi, session: RoomSession) => Promise<unknown>;
  /**
   * What waits for a minute waits for a second: the reminder about the recording
   */
  isMinuteShort?: boolean;
}

// The door turns the devices on by itself when the browser remembers them. The frames of two sizes run at the same time and have one
// storage, so a case must not remember them
const { setItem } = Storage.prototype;
Storage.prototype.setItem = function (key, value) {
  if (key !== ROOM_DEVICES_KEY) {
    setItem.call(this, key, value);
  }
};

const room =
  ({ isHost = false, recording, others = ['u2'], presses = [], then, isMinuteShort = false }: RoomLook): Case['show'] =>
  async (render) => {
    if (isMinuteShort) {
      const after = window.setTimeout.bind(window);
      window.setTimeout = ((run: () => void, ms?: number) => after(run, ms === 60_000 ? 1000 : ms)) as typeof window.setTimeout;
    }
    const api = new FalseRoomApi().install();
    const makes: MakesConnection = async () => {
      const connection = (await api.makes()) as FalseConnection;
      return Object.assign(connection, {
        show: (_cuid: string, _source: string, element: HTMLVideoElement) => {
          element.srcObject = picture();
          return () => (element.srcObject = null);
        },
      });
    };
    api.openRoom();
    api.messages = [MESSAGE];
    if (isHost) {
      api.room = { can_run: true, can_moderate: true };
      api.removable = [...others];
    }
    if (recording) {
      api.records(recording);
    }
    for (const cuid of others) {
      await api.comesIn(cuid);
    }
    const session = new RoomSession(ROOM_IDS, makes);
    const times = { starts_at: new Date(), ends_at: new Date(Date.now() + 3_600_000) };
    session.start(times);
    await wait(100);
    session.toDoor();
    render(
      <RoomFrame
        session={session}
        title="Review of the week"
        when="Tue 18 Nov, 17:00"
        endsAt={times.ends_at}
        me={me}
        hostName="Ben Host"
        hostCuid={isHost ? me.cuid : 'u2'}
        chatIds={{ communityCuid: 'c1', spaceCuid: 's1', eventCuid: 'e1', communitySlug: 'example' }}
      />,
    );
    for (const name of presses) {
      await press(name);
    }
    await then?.(api, session);
  };

const { join, joinRecorded, more, leave, share } = ROOM_WORDS;
const planned = { is_planned: true };
const runs = async (api: FalseRoomApi) => {
  api.recordingIs('starting');
  await wait(300);
  api.recordingIs('running');
};
const isLate = async (api: FalseRoomApi) => {
  await runs(api);
  api.isOffline = true;
  await press(more);
  await press(ROOM_WORDS.stopRecordingMe);
  await wait(3500);
};
// The shared screen of Ben stops for the sound
const isWeak = async (api: FalseRoomApi) => {
  api.media.allow(api.name, 'u2', ['screen']);
  await api.others.get('u2')?.send('screen', picture().getVideoTracks()[0] ?? null);
  api.connection.misses = 0.5;
  await wait(9000);
  if (!document.body.textContent.includes(ROOM_WORDS.screenIsStopped)) {
    throw new Error('Nothing stopped');
  }
};
const isBusy = async (api: FalseRoomApi) => {
  api.media.allow(api.name, 'u2', ['camera']);
  await api.others.get('u2')?.send('camera', picture().getVideoTracks()[0] ?? null);
  api.connection.line = { isBusy: true };
  for (let looks = 0; !document.body.textContent.includes(ROOM_WORDS.lineSays.busy); looks += 1) {
    if (looks > 60) {
      throw new Error('The page does not say it');
    }
    await wait(500);
  }
};
const groups = async (api: FalseRoomApi, session: RoomSession) => {
  api.opensGroups([['u1', 'u2', 'u3', 'u4']]);
  session.lookAtGroups();
  await wait(1200);
};
const BAR = ['Microphone', leave];

function Question() {
  const [isOpen, setIsOpen] = useState(true);
  return (
    <ConfirmDialog
      open={isOpen}
      onClose={() => setIsOpen(false)}
      title="Delete Knowledge Management for Everybody?"
      description="The community and all its content are deleted."
      cannotBeUndone
      confirmLabel="Delete Knowledge Management for Everybody"
      onConfirm={() => undefined}
    />
  );
}

const olivia: Author = { ...me, cuid: 'o', name: 'Olivia Konstantinopolitanopoulos', username: 'olivia', can_open: true };
const garden = { cuid: 'c1', slug: 'garden', name: 'Atlas Garden', member_count: 12 } as Community;
const question = {
  cuid: 'q1',
  owner: olivia,
  member: olivia,
  accept_member_role: true,
  created_at: '2026-12-30T09:00:00Z',
  ends_at: '2027-01-06T09:00:00Z',
  refusal: null,
  owned_max: 10,
} as OwnershipOffer;
const LABELS = ['In the search', 'Its description', 'Environments'];
const quizOf = (result: Quiz['result']): Quiz => ({
  quiz: {
    cuid: 'quiz',
    pass_mark: 80,
    questions: (['single', 'multiple'] as const).map((kind, position) => ({
      cuid: kind,
      position,
      kind,
      prompt_html: '<p>What makes a note understandable for somebody else?</p>',
      choices: LABELS.map((label, at) => ({ cuid: `${kind}-${at}`, position: at, label })),
    })),
  } as Quiz['quiz'],
  result,
});
const lessons = ['Find a note again', 'Environments'].map(
  (title, position) => ({ cuid: title, title, position, kind: 'page', has_quiz: true, video: position === 0 ? {} : null }) as Page,
);

const article = {
  cuid: 'r1',
  name: 'Environments',
  description: null,
  level: 'advanced',
  type: 'other',
  resource: { name: 'Environments', description: null, url: 'https://example.com/smart', cover_image_thumbnail_url: null },
} as unknown as CommunityResource;
const nothing = () => undefined;
const longWord = 'withoutaspace'.repeat(12);

function Message() {
  const { showToast } = useAppData();
  useEffect(
    () =>
      showToast({
        severity: 'error',
        failedAction: 'take the question back',
        summary: 'We could not take the question back',
        detail: 'Read the notifications.',
      }),
    [showToast],
  );
  return <Toaster />;
}

const onAPage =
  (content: ReactNode): Case['show'] =>
  async (render) =>
    render(<main className="page-container py-6">{content}</main>);
const quizPage = (result: Quiz['result']) =>
  onAPage(<LessonQuiz communityCuid="c1" spaceCuid="s1" pageCuid="p1" quiz={quizOf(result)} canAnswer />);

const reminds = (words: string) => async () => {
  await wait(1500);
  if (!document.body.textContent.includes(words)) {
    throw new Error('The reminder does not come');
  }
};

const CASES: Record<string, Case> = {
  'a quiz': { show: quizPage(null) },
  'the result of a quiz': {
    show: quizPage({
      attempts: 2,
      best_score: 50,
      last_score: 50,
      passed: false,
      passed_at: null,
      review: [{ question: 'single', correct: true, selected: ['single-0'], correct_choices: ['single-0'], explanation_html: null }],
    }),
  },
  'the lessons of a course': {
    show: onAPage(
      <PageRows pages={lessons} href={() => '/lesson'} progress={{ completed_lessons: [] } as never} currentCuid="Environments" />,
    ),
  },
  'the question to become the owner': { show: onAPage(<OwnershipOfferCard community={garden} offer={question} />) },
  'the communities that go with an account': {
    show: onAPage(
      <ActionSection title="Pending notifications" description="Permanently delete the communities.">
        <OwnedCommunitiesNotice
          communities={[
            { cuid: 'c1', slug: 'garden', name: 'Community of understanding', member_count: 12, asked: null },
            { cuid: 'c2', slug: 'pond', name: 'Environments', member_count: 3, asked: 'Olivia' },
          ]}
        />
      </ActionSection>,
    ),
  },
  'the name of an author, and a page without access': {
    show: onAPage(
      <>
        <MemberIdentity author={olivia} communitySlug="garden" badge={<Badge>Moderator</Badge>}>
          3 minutes ago
        </MemberIdentity>
        <NoAccessPanel title="No access" reason="You do not have access to this page.">
          <Button>Go to your communities</Button>
        </NoAccessPanel>
      </>,
    ),
  },
  'a resource, and the words of a member': {
    show: onAPage(
      <>
        <ResourceCard resource={article} href="/resource" />
        <MarkdownContent html={`<p>One word: <a href="/post">${longWord}</a></p>`} />
      </>,
    ),
  },
  'the window that chooses members': {
    show: async (render) => {
      const items = [me, { ...me, cuid: 'u2', name: 'Maximiliana Montgomery', username: 'maximiliana-montgomery' }];
      const data = { items, pagination: { totalCount: 2, limit: 7, currentOffset: 0, nextOffset: null, previousOffset: null } };
      knowiiApiClient.communities.members.list = () => Promise.resolve({ ok: true, message: '', data } as never);
      render(
        <MembersDialog
          {...{ open: true, communityCuid: 'c1', title: 'Add people', max: 5, start: items }}
          description="Each new person gets a message and an email now."
          onClose={() => undefined}
          label={(count) => `Name people (${count})`}
          saveLabel={(count) => `Keep ${count} places`}
          onSave={() => Promise.resolve(undefined)}
        />,
      );
      await wait(600);
    },
  },
  'the bar that saves a program': {
    show: onAPage(
      <SaveBar
        isPublic={false}
        isArchived={false}
        isNew
        dirty
        hasSteps
        busy={null}
        note={null}
        message={{ text: '', turn: 0 }}
        missing={[]}
        undoText={undefined}
        saveId="save"
        onUndo={nothing}
        onRepair={nothing}
        onSave={nothing}
        onPublish={nothing}
        onShowConflict={undefined}
        onSaveAsNew={undefined}
        programHref={undefined}
        inert={false}
      />,
    ),
  },
  'a message at the bottom': { show: async (render) => render(<Message />) },
  'the door': { show: room({}) },
  'the door, with everything on': { show: room({ presses: [ROOM_WORDS.useMicrophone, ROOM_WORDS.useCamera] }) },
  'the door of a session that is recorded': { show: room({ recording: planned }) },
  'the room': { show: room({ presses: [join] }), stays: BAR },
  'the room, alone': { show: room({ isHost: true, others: [], presses: [join] }), stays: BAR },
  'the room of a host, with six buttons': { show: room({ isHost: true, recording: {}, presses: [join] }), stays: BAR },
  'the room, recorded': { show: room({ recording: planned, presses: [joinRecorded], then: runs }), stays: BAR },
  'the room of a host, recorded': {
    show: room({ isHost: true, recording: { ...planned, is_empty: false }, presses: [joinRecorded], then: runs }),
    stays: BAR,
  },
  'the room of a member, not recorded yet': { show: room({ recording: planned, presses: [joinRecorded] }), stays: BAR },
  'the room of a host, not recorded yet, with the reminder': {
    show: room({ isHost: true, recording: planned, presses: [joinRecorded], isMinuteShort: true, then: reminds(ROOM_WORDS.nothingYet) }),
    // "Not this time" comes with a short scroll: the words stand before it
    stays: [...BAR, ROOM_WORDS.record],
  },
  'the room of a host in a later session, with the reminder': {
    show: room({
      isHost: true,
      recording: { ...planned, began_before: true },
      presses: [joinRecorded],
      isMinuteShort: true,
      then: reminds(ROOM_WORDS.nothingOfThisYet),
    }),
    stays: [...BAR, ROOM_WORDS.record],
  },
  'the room of a host who cannot record': {
    show: room({
      isHost: true,
      recording: { ...planned, can_start: false, cannot_start: { message: 'The server has too little space to record now.' } },
      presses: [joinRecorded],
    }),
    stays: [...BAR, ROOM_WORDS.notThisTime],
  },
  '"Leave" of a host, and nothing was recorded': { show: room({ isHost: true, recording: planned, presses: [joinRecorded, leave] }) },
  '"Leave" of a host in a later session, and it was not recorded': {
    show: room({ isHost: true, recording: { ...planned, began_before: true }, presses: [joinRecorded, leave] }),
  },
  'the room of a host whose recording stopped': {
    show: room({ isHost: true, recording: { last_ended_because: 'answer' }, presses: [join] }),
    stays: BAR,
  },
  'the room, with a no that did not arrive': { show: room({ recording: planned, presses: [joinRecorded], then: isLate }), stays: BAR },
  'the room, after a no that came late': {
    show: room({
      recording: planned,
      presses: [joinRecorded],
      then: async (api) => {
        await isLate(api);
        api.recordingIs(null);
        api.isOffline = false;
        await press(ROOM_WORDS.tryAgain);
      },
    }),
    stays: BAR,
  },
  'the question about the recording': { show: room({ recording: {}, presses: [join], then: (api) => runs(api) }) },
  'the question of the small groups': { show: room({ presses: [join], then: groups }) },
  'a small group': {
    show: room({ presses: [join], then: (api, session) => groups(api, session).then(() => press('Go to')) }),
    stays: [...BAR, GROUP_WORDS.back],
  },
  '"More"': { show: room({ presses: [join, more] }) },
  '"More" of a host, recorded': {
    show: room({
      isHost: true,
      recording: planned,
      presses: [joinRecorded],
      then: async (api) => {
        await runs(api);
        await wait(400);
        await press(more);
      },
    }),
  },
  'the list of the people': { show: room({ isHost: true, others: ['u2', 'u3', 'u4'], presses: [join, '4 people'] }) },
  '"Leave" of a host': { show: room({ isHost: true, presses: [join, leave] }) },
  'an own shared screen': { show: room({ presses: [join, share(false)] }), stays: BAR },
  'the room, with a weak connection': { show: room({ presses: [join], then: isWeak }), stays: BAR },
  'the room, on a device that is too busy': { show: room({ presses: [join], then: isBusy }), stays: [...BAR, ROOM_WORDS.stopPictures] },
  'the chat': { show: room({ presses: [join, ROOM_WORDS.chat] }), stays: ['Microphone', ROOM_WORDS.closeChat, 'Send'] },
  'a reaction in the chat': { show: room({ presses: [join, ROOM_WORDS.chat, 'Add a reaction'] }), stays: ['Like', 'More emoji', 'Send'] },
  'a question with a long name': { show: async (render) => render(<Question />) },
  'long words in the buttons of a window': {
    show: async (render) =>
      render(
        <Dialog
          open
          onClose={() => undefined}
          title="Transfer the ownership"
          footer={
            <>
              <DialogCloseButton>Cancel</DialogCloseButton>
              <Button>Transfer the ownership</Button>
            </>
          }
        >
          <div className="flex flex-wrap gap-2">
            <Button variant="secondary">Delete the community</Button>
            <Button variant="secondary">Veröffentlichungsvorbereitungsausschuss</Button>
          </div>
        </Dialog>,
      ),
  },
  'a page of the sign-in': {
    show: async (render) => render(<AuthenticationCard title="Log in">The form</AuthenticationCard>),
  },
};

/**
 * The words that go on in a second line although they are short. A long one, as a name or an address, can be longer than its line
 */
function brokenIn(place: HTMLElement): string[] {
  const broken: string[] = [];
  const range = document.createRange();
  const texts = document.createTreeWalker(place, NodeFilter.SHOW_TEXT);
  for (let text = texts.nextNode(); text !== null; text = texts.nextNode()) {
    for (const word of (text.textContent ?? '').matchAll(/(?<!\p{L})\p{L}{2,12}(?!\p{L})/gu)) {
      range.setStart(text, word.index);
      range.setEnd(text, word.index + word[0].length);
      if (new Set([...range.getClientRects()].map((part) => Math.round(part.top))).size > 1) {
        broken.push(`"${word[0]}" breaks in its middle, in "${(text.textContent ?? '').trim().slice(0, 60)}"`);
      }
    }
  }
  return broken;
}

type Box = Pick<DOMRect, 'left' | 'right' | 'top' | 'bottom'>;
const isIn = (inner: Box, outer: Box) =>
  inner.left >= outer.left - 1 && inner.right <= outer.right + 1 && inner.top >= outer.top - 1 && inner.bottom <= outer.bottom + 1;
const meets = (one: Box, two: Box) =>
  one.left < two.right - 1 && two.left < one.right - 1 && one.top < two.bottom - 1 && two.top < one.bottom - 1;
const said = (box: Box) => `${Math.round(box.left)} to ${Math.round(box.right)} px`;

/**
 * The words and the signs of a control, without the ones that only a screen reader reads
 */
function partsOf(control: HTMLElement): DOMRect[] {
  const range = document.createRange();
  const texts = document.createTreeWalker(control, NodeFilter.SHOW_TEXT);
  const parts = [...control.querySelectorAll('svg')].flatMap((one) => [...one.getClientRects()]);
  for (let text = texts.nextNode(); text !== null; text = texts.nextNode()) {
    // A box of 1 px is for a screen reader only
    if ((text.parentElement?.clientWidth ?? 0) !== 1 && text.parentElement?.closest('.truncate') === null) {
      range.selectNodeContents(text);
      parts.push(...range.getClientRects());
    }
  }
  return parts.filter((part) => part.width > 0);
}

/**
 * The part of a control that its parents let a person see. Null: a scroll brings it, or a tab
 */
function seenOf(control: HTMLElement, box: Box): { box: Box; isCut: boolean } | null {
  let seen = { left: box.left, top: box.top, right: box.right, bottom: box.bottom };
  let isCut = false;
  for (let at = control.parentElement; at !== null && at !== document.body; at = at.parentElement) {
    const { overflowX, overflowY, position } = getComputedStyle(at);
    if (overflowX !== 'visible' || overflowY !== 'visible') {
      const edge = at.getBoundingClientRect();
      if (!isIn(seen, edge)) {
        isCut ||= !/auto|scroll/.test(overflowY);
        seen = {
          left: Math.max(seen.left, edge.left),
          top: Math.max(seen.top, edge.top),
          right: Math.min(seen.right, edge.right),
          bottom: Math.min(seen.bottom, edge.bottom),
        };
      }
    }
    if (position === 'fixed') {
      break;
    }
  }
  return isCut || (seen.right > seen.left && seen.bottom > seen.top) ? { box: seen, isCut } : null;
}

/**
 * It stays over what scrolls under it
 */
const floats = (one: HTMLElement): boolean => {
  for (let at: HTMLElement | null = one; at !== null; at = at.parentElement) {
    if (getComputedStyle(at).position === 'sticky') {
      return true;
    }
  }
  return false;
};

function faultsOf({ stays = [] }: Case): string[] {
  const faults: string[] = [];
  const { innerWidth, innerHeight } = window;
  // A window has the page behind it, which its own case looks at
  faults.push(...brokenIn([...document.querySelectorAll<HTMLElement>('[role=dialog]')].at(-1) ?? document.body));
  const view = { left: 0, top: 0, right: innerWidth, bottom: innerHeight };
  const shown = controls().map((one) => {
    const box = one.getBoundingClientRect();
    return { one, name: wordsOf(one), box, seen: seenOf(one, box), floats: floats(one) };
  });
  for (const { one, name, box, seen } of shown) {
    if (seen?.isCut) {
      faults.push(`"${name}" is cut, and no scroll brings it`);
    }
    if (box.left < -1 || box.right > innerWidth + 1) {
      faults.push(`"${name}" goes out of the window: ${said(box)}`);
    }
    if (partsOf(one).some((part) => !isIn(part, box))) {
      faults.push(`The words or the sign of "${name}" go out of it`);
    }
  }
  shown.forEach((one, at) =>
    shown.slice(at + 1).forEach((two) => {
      if (one.floats === two.floats && one.seen && two.seen && !one.one.contains(two.one) && meets(one.seen.box, two.seen.box)) {
        faults.push(`"${one.name}" and "${two.name}" overlap`);
      }
    }),
  );
  for (const name of stays) {
    const one = shown.findLast((control) => control.name.startsWith(name));
    if (!one || !isIn(one.box, view)) {
      faults.push(
        `"${name}" is not on the screen without a scroll${one ? `: ${Math.round(one.box.top)} to ${Math.round(one.box.bottom)} px` : ''}`,
      );
    }
  }
  for (const one of [document.documentElement, ...document.querySelectorAll('*')]) {
    if (
      one.scrollWidth > one.clientWidth + 1 &&
      (one === document.documentElement || /auto|scroll/.test(getComputedStyle(one).overflowX))
    ) {
      faults.push(`${one.tagName.toLowerCase()}.${one.classList[0] ?? ''} scrolls sideways: ${one.scrollWidth} px in ${one.clientWidth}`);
    }
  }
  return faults;
}

export interface Look {
  name: string;
  size: string;
  faults: string[];
}

const address = new URLSearchParams(window.location.search);
const wanted = address.get('case');

if (wanted === null) {
  const only = address.get('only') ?? '';
  const looks = Object.keys(CASES)
    .filter((name) => name.includes(only))
    .flatMap((name) => SIZES.map(([width, height]) => ({ name, width, height })));
  const lookAt = ({ name, width, height }: (typeof looks)[number]) =>
    new Promise<Look>((done) => {
      const frame = document.createElement('iframe');
      Object.assign(frame, { width, height, allow: 'camera; microphone; display-capture' });
      const ends = (faults: string[]) => {
        window.removeEventListener('message', listen);
        clearTimeout(timer);
        frame.remove();
        done({ name, size: `${width} x ${height}`, faults });
      };
      const listen = ({ source, data }: MessageEvent<string[]>) => source === frame.contentWindow && ends(data);
      const timer = setTimeout(() => ends(['It did not come in time']), 45_000);
      window.addEventListener('message', listen);
      frame.src = `/?${new URLSearchParams({ case: name })}`;
      document.body.append(frame);
    });
  const tell = (name: string, what: unknown) => fetch(`/${name}`, { method: 'POST', body: JSON.stringify(what) });
  await Promise.all(
    [0, 1, 2, 3].map(async () => {
      for (let next = looks.shift(); next !== undefined; next = looks.shift()) {
        await tell('look', await lookAt(next));
      }
    }),
  );
  await tell('done', null);
} else {
  const one = CASES[wanted];
  if (one === undefined) {
    throw new Error(`No case ${wanted}`);
  }
  applyTheme(address.get('theme') === 'light' ? 'light' : 'dark', false);
  Object.assign(globalThis, {
    // useRoute() asks for the routes of our server
    Ziggy: {
      url: window.location.origin,
      port: null,
      defaults: {},
      routes: new Proxy({}, { get: (_all, name) => ({ uri: String(name), methods: ['GET'] }), has: () => true }),
    },
  });
  let isOnThePage: (show: (content: ReactNode) => void) => void;
  const stage = new Promise<(content: ReactNode) => void>((done) => (isOnThePage = done));
  function Shown() {
    const [content, setContent] = useState<ReactNode>(null);
    useEffect(() => isOnThePage(setContent), []);
    return content;
  }
  await createInertiaApp({
    page: {
      component: 'Shown',
      props: { errors: {}, auth: { user: { ...me, email_verified_at: '2026-01-01' } }, jetstream: {}, legalPages: ['privacy-policy'] },
      url: '/',
      version: null,
      flash: {},
      rememberedState: {},
    } as never,
    resolve: () => Shown,
    setup: ({ el, App, props }) =>
      createRoot(el).render(
        <ApplicationToolkitProvider>
          <AppDataProvider>
            <App {...props} />
          </AppDataProvider>
        </ApplicationToolkitProvider>,
      ),
  });
  try {
    await one.show(await stage);
    await document.fonts.ready;
    // The windows open and close with a transition
    await wait(700);
    window.parent.postMessage(faultsOf(one));
  } catch (error) {
    window.parent.postMessage([String(error)]);
  }
}
