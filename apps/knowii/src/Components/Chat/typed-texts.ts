/**
 * A text that a member types: a message, a reply or an edit. It lives outside the field, so it stays when the field goes
 * away and comes back in another place (#1582)
 */
export interface TypedText {
  get: () => string;
  set: (text: string) => void;
  subscribe: (listener: () => void) => () => void;
  /**
   * Whether the member changed the text that it started with
   */
  changed: () => boolean;
}

export function typedText(start = ''): TypedText {
  let text = start;
  const listeners = new Set<() => void>();
  return {
    get: () => text,
    set: (next) => {
      if (next !== text) {
        text = next;
        listeners.forEach((listener) => listener());
      }
    },
    subscribe: (listener) => {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
    changed: () => text !== start,
  };
}

/**
 * The texts of one room that are not sent: the message, one reply per thread, one edit per message
 */
export interface RoomTexts {
  /**
   * The text of the message field (null), or of the reply field of the thread with this cuid
   */
  field: (threadCuid: string | null) => TypedText;
  /**
   * The edit of a message: what the member typed before, else the text of the message
   */
  startEdit: (messageCuid: string, body: string) => TypedText;
  edit: (messageCuid: string) => TypedText | null;
  /**
   * Forgets an edit that is saved or cancelled. A newer edit of the same message stays
   */
  endEdit: (messageCuid: string, text: TypedText | null) => void;
}

function roomTexts(): RoomTexts {
  const fields = new Map<string | null, TypedText>();
  const edits = new Map<string, TypedText>();
  return {
    field: (threadCuid) => {
      const text = fields.get(threadCuid) ?? typedText();
      fields.set(threadCuid, text);
      return text;
    },
    startEdit: (messageCuid, body) => {
      const known = edits.get(messageCuid);
      const text = known?.changed() ? known : typedText(body);
      edits.set(messageCuid, text);
      return text;
    },
    edit: (messageCuid) => edits.get(messageCuid) ?? null,
    endEdit: (messageCuid, text) => {
      if (edits.get(messageCuid) === text) {
        edits.delete(messageCuid);
      }
    },
  };
}

/**
 * Where a room is. The community has its address too: the page that the server refuses says no more than its address
 */
export interface RoomPlace {
  communityCuid: string;
  communitySlug: string;
  roomCuid: string;
  /**
   * A chat space, which the navigation of its community names. Else a conversation of direct messages
   */
  isSpace: boolean;
}

const rooms = new Map<string, { place: RoomPlace; texts: RoomTexts }>();

function forgetRooms(isClosed: (place: RoomPlace) => boolean): void {
  rooms.forEach(({ place }, key) => {
    if (isClosed(place)) {
      rooms.delete(key);
    }
  });
}

/**
 * The texts of a room, for one account. They are in the memory of the tab: they stay when the page of the room goes away
 * and comes back ("Back", another space), until the tab loads the application again. Nothing is written in the browser.
 *
 * The tab forgets them where it forgets the pages of its history: all of them at a page for another account or for no
 * account (history-account.ts), and those of a space or of a community when a page says that the access ended
 * (history-spaces.ts)
 */
export function textsOfRoom(accountCuid: string | null, place: RoomPlace): RoomTexts {
  const key = `${accountCuid ?? ''} ${place.roomCuid}`;
  const texts = rooms.get(key)?.texts ?? roomTexts();
  rooms.set(key, { place, texts });
  return texts;
}

/**
 * The texts of the spaces of a community that are not among the ones that the reader can open
 */
export function forgetTextsOfClosedSpaces(communityCuid: string, openSpaces: ReadonlySet<string>): void {
  forgetRooms((place) => place.isSpace && place.communityCuid === communityCuid && !openSpaces.has(place.roomCuid));
}

/**
 * The texts of every room of a community, its conversations too
 */
export function forgetTextsOfCommunity(communitySlug: string): void {
  forgetRooms((place) => place.communitySlug === communitySlug);
}

export function forgetTypedTexts(): void {
  rooms.clear();
}
