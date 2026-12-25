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

const rooms = new Map<string, RoomTexts>();

/**
 * The texts of a room, for one account. They are in the memory of the tab: they stay when the page of the room goes away
 * and comes back ("Back", another space), until the tab loads the application again. Nothing is written in the browser
 */
export function textsOfRoom(accountCuid: string | null, roomCuid: string): RoomTexts {
  const key = `${accountCuid ?? ''} ${roomCuid}`;
  const texts = rooms.get(key) ?? roomTexts();
  rooms.set(key, texts);
  return texts;
}

/**
 * For the tests: each one starts without a text
 */
export function forgetTypedTexts(): void {
  rooms.clear();
}
