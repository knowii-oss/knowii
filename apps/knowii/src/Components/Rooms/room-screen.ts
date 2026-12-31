import { knowiiApiClient } from '@knowii/common';
import type { RoomConnection } from './connection';
import type { RoomIds } from './room-session';
import { ROOM_WORDS } from './room-words';
import { Watched } from './watched';

/*
 * The shared screen of this person (#1934, rooms design 6.5). The browser asks which screen, in a press only. Our server gives the
 * right, to one person at a time. What this person chose is seen by nobody before that
 */

export interface ScreenHolder {
  cuid: string;
  name: string;
}

export interface RoomScreenState {
  step: 'off' | 'choosing' | 'asking' | 'on';
  /**
   * Somebody else shares, and this person is asked: "Share your screen instead?"
   */
  holder: ScreenHolder | null;
  hasSound: boolean;
}

export interface RoomScreenWorld {
  ids: RoomIds;
  /**
   * Null while the page is "Connecting again": nothing is shared, asked for or ended then
   */
  connection: () => RoomConnection | null;
  says: (words: string | null) => void;
  nameOf: (cuid: string) => string;
  /**
   * What the person reads about the recording before they choose a screen (#1939). Null: nothing is recorded
   */
  beforeChoice: () => string | null;
  /**
   * The screen goes out after it: the pictures of the others are closed then, when the screen can be in the recording
   */
  covers: () => Promise<void>;
  /**
   * The picture is out, and its sound too. Also when the person shows something else in its place
   */
  isShown: () => void;
}

// Small text stays sharp: the full size, and 15 pictures a second at most
const LARGEST = { width: { max: 1920 }, height: { max: 1080 }, frameRate: { max: 15 } };
const OPTIONS = {
  video: LARGEST,
  // The sound of a tab as it is, and not as a voice
  audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false },
  // Not this page: a picture of the room in the room has no end
  selfBrowserSurface: 'exclude',
  surfaceSwitching: 'include',
  // Else the voices of the others go back to them
  systemAudio: 'exclude',
} as DisplayMediaStreamOptions;

// What this person sends can be away for a moment
const STAYS_AWAY_MS = 1000;
// The screen of the person who took the place comes a moment after the own one went, and later on a slow line
const NEXT_COMES_MS = 8000;
const OFF: RoomScreenState = { step: 'off', holder: null, hasSound: false };

/**
 * The size of the options is a wish: a browser can give a larger picture all the same, also of the next tab or window
 */
function keepsItsSize(picture: MediaStreamTrack): void {
  const { width = 0, height = 0 } = picture.getSettings();
  if (width > LARGEST.width.max || height > LARGEST.height.max) {
    // A browser that cannot goes on with what it has
    picture.applyConstraints(LARGEST).catch(() => undefined);
  }
}

/**
 * A phone cannot, and then the button is not there
 */
export const canShareScreen = (): boolean => typeof navigator.mediaDevices?.getDisplayMedia === 'function';

/**
 * Who shares, in a refusal of our server (409, `metadata.shared_by`)
 */
function holderOf(metadata: unknown): ScreenHolder | null {
  const by = typeof metadata === 'object' && metadata !== null && 'shared_by' in metadata ? metadata.shared_by : null;
  return typeof by === 'object' && by !== null && 'cuid' in by && typeof by.cuid === 'string' && 'name' in by && typeof by.name === 'string'
    ? { cuid: by.cuid, name: by.name }
    : null;
}

const stopTracks = (stream: MediaStream): void => stream.getTracks().forEach((track) => track.stop());

export class RoomScreen extends Watched<RoomScreenState> {
  readonly #world: RoomScreenWorld;
  // What this person chose in the browser
  #stream: MediaStream | null = null;
  // Each end begins a new turn: what is still on its way belongs to the turn of before
  #turn = 0;
  #isGated = false;
  #hasRight = false;
  // It ended while the connection was lost: our server hears it after the return
  #owesEnd = false;
  // It is there and goes nowhere, until the person is connected again
  #waits = false;
  // The calls of our server, in the order of the presses: a quick "stop, share" never ends as "stop"
  #calls: Promise<unknown> = Promise.resolve();
  #awayTimer: ReturnType<typeof setTimeout> | undefined;
  // Until then, the words of an end that gave no reason can still name the next person
  #namesUntil = 0;

  constructor(world: RoomScreenWorld) {
    super(OFF);
    this.#world = world;
  }

  /**
   * "Share screen", or "Stop sharing". While somebody else shares, the question comes before the one of the browser
   */
  readonly press = (): void => {
    if (this.getState().step === 'on') {
      this.stop();
    } else if (this.getState().step === 'off' && this.#world.connection() !== null) {
      const holder = this.#other();
      if (holder === null) {
        void this.#choose(null);
      } else {
        this.set({ holder });
      }
    }
  };

  /**
   * "Share my screen instead"
   */
  readonly takesPlace = (): void => {
    const { holder } = this.getState();
    if (holder === null) {
      // The second press of a double one: the question is on its way out
      return;
    }
    this.set({ holder: null });
    void (this.#stream === null ? this.#choose(holder) : this.#ask(this.#stream, holder));
  };

  /**
   * "Cancel" of the question. A press on the question while it is on its way out ends nothing: the person said yes already
   */
  readonly cancel = (): void => {
    if (this.getState().holder !== null) {
      this.letGo();
    }
  };

  /**
   * The picture stops at once, then its right is free for somebody else
   */
  readonly stop = (): void => {
    const hadRight = this.#hasRight;
    this.letGo();
    this.#leaves();
    if (hadRight && this.#world.connection() !== null) {
      this.#turnOff();
    }
  };

  #leaves(): void {
    const connection = this.#world.connection();
    if (connection !== null) {
      const isOut = Promise.allSettled([connection.send('screen', null), connection.send('screen-sound', null)]);
      this.#calls = this.#calls.then(() => isOut);
    }
  }

  /**
   * The connection says who shares. Our server can have given the place to somebody else, or a person of the team ended it
   */
  readonly follow = (): void => {
    const state = this.#world.connection()?.getState();
    if (this.getState().step === 'off' && Date.now() < this.#namesUntil) {
      const next = this.#other();
      if (next !== null) {
        this.#namesUntil = 0;
        this.#world.says(ROOM_WORDS.sharesNow(next.name));
      }
    }
    if (this.getState().step !== 'on' || this.#waits || state?.status !== 'open') {
      return;
    }
    if (state.people.some((one) => one.isMe && one.screen)) {
      clearTimeout(this.#awayTimer);
      this.#awayTimer = undefined;
    } else if (this.#other() !== null) {
      this.#isEnded();
    } else {
      this.#awayTimer ??= setTimeout(() => this.#isEnded(), STAYS_AWAY_MS);
    }
  };

  /**
   * The connection broke. What this person was about to share is not shared. What they share waits for the connection
   */
  readonly breaks = (): void => {
    if (this.getState().step === 'on') {
      this.#waits = true;
    } else {
      this.letGo();
    }
    // The client takes the tracks out a moment before it says that the connection is closed: that is no end of the screen
    clearTimeout(this.#awayTimer);
    this.#awayTimer = undefined;
    // An answer of before can take minutes: nothing waits for it
    this.#calls = Promise.resolve();
  };

  /**
   * The person is connected again, in a new connection. A screen that is still there asks our server for its right again.
   * Returns what the person reads when it does not go on
   */
  readonly comesBack = async (): Promise<string | null> => {
    this.#waits = false;
    return this.#stream !== null && this.getState().step === 'on' ? this.#ask(this.#stream, null, true) : null;
  };

  /**
   * The screen ended while the connection was lost. Our server can still hold its right for this person: it is free at once
   */
  readonly endsWhatEnded = (): void => {
    if (this.#owesEnd) {
      this.#owesEnd = false;
      this.#leaves();
      this.#turnOff();
    }
  };

  /**
   * Nothing of this screen goes out any more. The session calls it too, when it ends
   */
  readonly letGo = (): void => {
    this.#owesEnd ||= this.#hasRight && this.#world.connection() === null;
    this.#waits = false;
    this.#turn += 1;
    clearTimeout(this.#awayTimer);
    this.#awayTimer = undefined;
    this.#hasRight = false;
    if (this.#stream !== null) {
      stopTracks(this.#stream);
      this.#stream = null;
    }
    if (this.getState().step !== 'off' || this.getState().holder !== null) {
      this.set(OFF);
    }
  };

  /**
   * As RoomDevices.gate
   */
  gate(isClosed: boolean): void {
    this.#isGated = isClosed;
    this.#stream?.getTracks().forEach((track) => (track.enabled = !isClosed));
  }

  /**
   * The person shares one tab, and not a window or the whole screen: they can choose another surface while they share
   */
  isTab(): boolean {
    return this.#surface() === 'browser';
  }

  /**
   * The whole screen: this page too, when it is in front
   */
  isWhole(): boolean {
    return this.#surface() === 'monitor';
  }

  #surface(): string | undefined {
    const settings: MediaTrackSettings & { displaySurface?: string } = this.#stream?.getVideoTracks()[0]?.getSettings() ?? {};
    return settings.displaySurface;
  }

  #other(): ScreenHolder | null {
    const other = this.#world
      .connection()
      ?.getState()
      .people.find((one) => one.screen && !one.isMe);
    return other === undefined ? null : { cuid: other.cuid, name: this.#world.nameOf(other.cuid) };
  }

  #isEnded(): void {
    const other = this.#other();
    this.letGo();
    this.#namesUntil = other === null ? Date.now() + NEXT_COMES_MS : 0;
    this.#world.says(other === null ? ROOM_WORDS.screenEnded : ROOM_WORDS.sharesNow(other.name));
  }

  #turnOff(): void {
    this.#calls = this.#calls.then(() => knowiiApiClient.communities.events.room.setScreen(...this.#world.ids, false));
  }

  async #choose(insteadOf: ScreenHolder | null): Promise<void> {
    const turn = this.#turn;
    // What the room said about the screen of before
    this.#namesUntil = 0;
    this.#world.says(this.#world.beforeChoice());
    this.set({ step: 'choosing' });
    let stream: MediaStream;
    try {
      stream = await navigator.mediaDevices.getDisplayMedia(OPTIONS);
    } catch (error) {
      if (turn === this.#turn) {
        this.letGo();
        const { name, message } = error instanceof DOMException ? error : { name: '', message: '' };
        if (name !== 'NotAllowedError') {
          this.#world.says(ROOM_WORDS.notShared);
        } else if (/system/i.test(message)) {
          this.#world.says(ROOM_WORDS.screenBlocked);
        }
        // Else the person closed the question of the browser: nothing to say
      }
      return;
    }
    if (turn !== this.#turn) {
      stopTracks(stream);
      return;
    }
    this.#stream = stream;
    this.gate(this.#isGated);
    const [picture] = stream.getVideoTracks();
    if (picture) {
      picture.contentHint = 'detail';
      keepsItsSize(picture);
      // "Stop sharing" of the browser, or the shared window closed
      picture.addEventListener('ended', () => this.#stream === stream && this.stop());
      // The person chose another tab or window in the browser
      picture.addEventListener('configurationchange', () => {
        keepsItsSize(picture);
        if (this.#stream === stream && this.getState().step === 'on') {
          this.#world.isShown();
        }
      });
    }
    await this.#ask(stream, insteadOf);
  }

  /**
   * `isAgain`: after a lost connection. The person reads the returned words, and no question comes by itself
   */
  async #ask(stream: MediaStream, insteadOf: ScreenHolder | null, isAgain = false): Promise<string | null> {
    const turn = this.#turn;
    this.#owesEnd = false;
    this.set({ step: 'asking' });
    const asked = this.#calls.then(() =>
      turn === this.#turn ? knowiiApiClient.communities.events.room.setScreen(...this.#world.ids, true, insteadOf?.cuid) : null,
    );
    this.#calls = asked;
    const answer = await asked;
    // No answer, or a failure in the middle: our server can have given the right
    const isGiven = answer !== null && (answer.ok || answer.status === 0 || answer.status >= 500);
    if (turn !== this.#turn) {
      // It ended meanwhile: the right goes back, unless the person chose another screen since, which needs it
      if (isGiven && this.#stream === null) {
        if (this.#world.connection() === null) {
          this.#owesEnd = true;
        } else {
          this.#turnOff();
        }
      }
      return null;
    }
    if (!answer?.ok) {
      const holder = answer === null ? null : holderOf(answer.metadata);
      if (isGiven) {
        this.#turnOff();
      }
      if (isAgain) {
        this.letGo();
        return holder === null ? ROOM_WORDS.screenStaysOff : ROOM_WORDS.sharesNow(holder.name);
      }
      if (holder !== null) {
        // The screen that this person chose waits for the answer, and nobody sees it
        this.set({ holder });
      } else {
        this.letGo();
        this.#world.says(answer?.message ?? ROOM_WORDS.notShared);
      }
      return null;
    }
    this.#hasRight = true;
    const connection = this.#world.connection();
    const [[picture], [sound]] = [stream.getVideoTracks(), stream.getAudioTracks()];
    try {
      await this.#world.covers();
      if (turn !== this.#turn) {
        this.#turnOff();
        return null;
      }
      await connection?.send('screen', picture ?? null);
      if (turn === this.#turn) {
        // From here on somebody sees it: "Stop sharing" is there, and does not wait for the sound
        this.set({ step: 'on', hasSound: sound !== undefined });
        // It can have ended meanwhile
        this.follow();
      }
      if (sound && turn === this.#turn) {
        await connection?.send('screen-sound', sound);
      }
      // The client of the media server turns on what it sends
      this.gate(this.#isGated);
      if (turn === this.#turn) {
        this.#world.isShown();
      }
    } catch {
      if (turn === this.#turn) {
        this.stop();
        this.#world.says(ROOM_WORDS.notShared);
      }
    }
    return null;
  }
}
