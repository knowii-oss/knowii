/*
 * What a live room asks of the media server from a browser (#1933, rooms design 15). Two classes answer: LiveKitConnection, which
 * loads when a person presses "Join", and the FalseConnection of the tests. One contract holds both (test-utils/room-contract.ts).
 *
 * Who owns what, and nothing is in two places:
 * - RoomDevices: the camera and the microphone of this person, with the permission and the choice;
 * - RoomConnection: who is connected, what they send, who speaks, and the sound of the others;
 * - RoomSession: the step of this person, and what our server says (names, rights, times);
 * - the view: the kept picture and "Show everybody".
 */
import { Watched } from './watched';

/**
 * `screen-sound`: the sound of the browser tab that a person shares
 */
export type RoomSource = 'microphone' | 'camera' | 'screen' | 'screen-sound';

export interface ConnectionPlace {
  url: string;
  token: string;
}

export interface ConnectedPerson {
  /**
   * The only name that the media server knows. The names of people come from our server
   */
  cuid: string;
  isMe: boolean;
  microphone: boolean;
  camera: boolean;
  screen: boolean;
  speaking: boolean;
  weak: boolean;
  /**
   * Their camera is on, and no picture of it comes: the page stopped it (`takes`), or the line is too weak for it (#1934). The page shows
   * the avatar then, and never a picture that stands still
   */
  stopped: boolean;
  /**
   * Since when their hand is up, in milliseconds since 1970, by the clock of our server (#1935). Null: it is down
   */
  hand: number | null;
}

/**
 * `left`: our own `close`. `over`: the room is gone. `out`: our server took this person out. `elsewhere`: the same person came in on
 * another device. `lost`: the connection broke, and no reason came
 */
export type ClosedBecause = 'left' | 'over' | 'out' | 'elsewhere' | 'lost';

/**
 * `place`: the place opens nothing. It is too old, it was signed in the second of a "Leave", or the room is gone: the media server
 * gives one answer for all of them, and our server knows which. `network`: nothing gets through. `browser`: it cannot do it
 */
export type NoWay = 'place' | 'network' | 'browser';

export class CannotConnect extends Error {
  /**
   * @param isReached With `network`: the media server answered, and then no sound and no picture came through
   */
  constructor(
    readonly why: NoWay,
    readonly isReached = false,
  ) {
    super(why);
    this.name = 'CannotConnect';
  }
}

/**
 * Our server did not give the right to send this source
 */
export class NotAllowed extends Error {
  constructor(source: RoomSource) {
    super(source);
    this.name = 'NotAllowed';
  }
}

/**
 * Which pictures are stopped, in the order in which they stop (rooms design 6.10). Each word has the ones before it. `small`: those of the
 * others, without the largest one. `people`: all of the others. `screen`: the shared screen of somebody else. `own`: the camera of this
 * person
 */
export const STOPS = ['nothing', 'small', 'people', 'screen', 'own'] as const;
export type Stops = (typeof STOPS)[number];

export interface ConnectionState {
  /**
   * A connection that breaks is `closed` at once, and never goes on by itself: a new one needs a new place of our server (room-return.ts)
   */
  status: 'new' | 'connecting' | 'open' | 'closed';
  closed: ClosedBecause | null;
  people: readonly ConnectedPerson[];
  /**
   * The browser holds the sound back until a press
   */
  soundWaits: boolean;
  /**
   * What our server wrote on the room for everybody in it: the recording and its state (room-recording.ts). "": nothing
   */
  mark: string;
}

export const NEW_CONNECTION: ConnectionState = { status: 'new', closed: null, people: [], soundWaits: false, mark: '' };

/**
 * The line between this person and the media server, in the time since the last question
 */
export interface LineMeasure {
  /**
   * The part of the sound that the browser had to invent, because the line of this person did not bring it in time: from 0 to 1, of the
   * voice that came worst. 0 also when only the line of somebody else is weak, or when nobody else is there. Null: the line is full or
   * brings nothing, and no voice says so, or nobody can say whose line it is. It is not good then
   */
  invented: number | null;
  /**
   * Each packet waits in it, or nothing comes
   */
  isFull: boolean;
  /**
   * Nothing at all came for some seconds
   */
  isSilent: boolean;
  /**
   * A part of the own voice does not reach the media server
   */
  isUnheard: boolean;
  /**
   * The microphone is on and gives sound, and no packet of it went out since the last question. False in a browser that does not measure
   * what a microphone gives
   */
  isUnsent: boolean;
  /**
   * A voice breaks here, and each packet of it came over a good line: this computer has too much to do
   */
  isBusy: boolean;
}

export const GOOD_LINE: LineMeasure = { invented: 0, isFull: false, isSilent: false, isUnheard: false, isUnsent: false, isBusy: false };

export interface RoomConnection {
  getState: () => ConnectionState;
  subscribe: (listener: () => void) => () => void;
  /**
   * Call it in a press: a phone gives sound to a press only
   */
  unlockSound: () => Promise<void>;
  /**
   * @throws {CannotConnect} The connection is new again then, and takes another place
   */
  connect: (place: ConnectionPlace) => Promise<void>;
  /**
   * Sends a track, another one in its place, or nothing (null). The track stays the one of the caller: it is never stopped here.
   * Before `connect` and after the end, nothing is sent
   *
   * @throws {NotAllowed}
   */
  send: (source: RoomSource, track: MediaStreamTrack | null) => Promise<void>;
  /**
   * The name that the media server gave to what this person sends. Null: it is not there. The next one of the same kind has another name
   */
  trackId: (source: RoomSource) => string | null;
  /**
   * Shows the picture of a person in this element, also when a new one takes its place, until the returned stop
   */
  show: (cuid: string, source: 'camera' | 'screen', element: HTMLVideoElement) => () => void;
  /**
   * Which pictures come and go from now on, also those of people who come later
   */
  stops: (what: Stops) => void;
  /**
   * What came over the line since the last question
   */
  measures: () => Promise<LineMeasure>;
  /**
   * Also while `connect` is on its way: it ends then. The media server can hear of it some seconds later, so our server takes the person
   * out (RoomSession)
   */
  close: () => Promise<void>;
}

export type MakesConnection = () => Promise<RoomConnection>;

/**
 * The state of a connection, for the two classes
 */
export abstract class WatchedConnection extends Watched<ConnectionState> {
  constructor() {
    super(NEW_CONNECTION);
  }
}
