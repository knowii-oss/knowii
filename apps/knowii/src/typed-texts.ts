import type { TextKey } from '@knowii/common';

/**
 * A text that a member types: a message, a comment, a reply or an edit. It lives outside the field, so it stays when the field goes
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
  /**
   * Back to the text that it started with
   */
  reset: () => void;
  /**
   * For each try to send it as a new message or comment (#1981). Another one once the member emptied the field: what they write then is
   * another text. A try that runs keeps its own
   */
  readonly key: TextKey;
  /**
   * For a field that holds its words alone while they are on their way: it says what it has now. `set` does it too
   */
  endKeyWhenEmpty: (now: string) => void;
}

export function typedText(start = ''): TypedText {
  let text = start;
  let key: TextKey = { value: '' };
  const listeners = new Set<() => void>();
  const endKeyWhenEmpty = (now: string) => {
    // The name at the start of a reply is no word of the member
    if (now.trim() === '' || now.trim() === start.trim()) {
      key = { value: '' };
    }
  };
  const show = (next: string) => {
    if (next !== text) {
      text = next;
      listeners.forEach((listener) => listener());
    }
  };
  return {
    get: () => text,
    set: (next) => {
      endKeyWhenEmpty(next);
      show(next);
    },
    subscribe: (listener) => {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
    changed: () => text !== start,
    reset: () => show(start),
    get key() {
      return key;
    },
    endKeyWhenEmpty,
  };
}

/**
 * Several texts as one, with an empty line between them
 */
export const joinedWords = (...texts: string[]) => texts.filter((text) => text.trim() !== '').join('\n\n');

/**
 * The texts of one place that are not sent. In a chat: the message, one reply per thread, one edit per message. Under a post, an event, a
 * lesson or a resource (#1589): the comment, one reply per comment that it answers, one edit per comment
 */
export interface PlaceTexts {
  /**
   * The text of the field of a message or of a comment (null), or of the reply field of the chat thread with this cuid
   */
  field: (threadCuid: string | null) => TypedText;
  /**
   * The edit of a message or of a comment: what the member typed before, else its text of now
   */
  startEdit: (messageCuid: string, body: string) => TypedText;
  edit: (messageCuid: string) => TypedText | null;
  /**
   * Forgets an edit that is saved or cancelled. A newer edit of the same message stays
   */
  endEdit: (messageCuid: string, text: TypedText | null) => void;
  /**
   * What the member typed in a chat that takes nothing more: the message, the replies and the edits (#1935)
   */
  unsent: () => TypedText[];
  /**
   * The answer to a comment: what the member typed before, else its first words (the name of the person that it answers)
   */
  startReply: (commentCuid: string, start: string) => TypedText;
  reply: (commentCuid: string) => TypedText | null;
  endReply: (commentCuid: string, text: TypedText | null) => void;
  /**
   * The comment is gone while the member writes about it: their next visit finds the words, also when it does not load every comment
   */
  sayGone: (commentCuid: string) => void;
  /**
   * The words of the replies and the edits whose comment is gone. `isThere` says whether the page has a comment, or null when it does not
   * know
   */
  wordsOfGone: (isThere: (commentCuid: string, kind: 'reply' | 'edit') => boolean | null) => TypedText[];
  /**
   * Puts these words after the ones of the field of a new comment, and forgets where they were
   */
  moveToField: (words: readonly TypedText[]) => void;
  /**
   * The server saved or refused a text after the person left its page. The page can be open again: it does not show the words then
   */
  answeredAway: () => void;
  onAnsweredAway: (listener: () => void) => () => void;
}

/**
 * Texts that start with some words, by the cuid of what they are about
 */
function startedTexts() {
  const texts = new Map<string, TypedText>();
  return {
    start: (cuid: string, start: string): TypedText => {
      const known = texts.get(cuid);
      const text = known && (known.changed() || known.get() === start) ? known : typedText(start);
      texts.set(cuid, text);
      return text;
    },
    get: (cuid: string): TypedText | null => texts.get(cuid) ?? null,
    end: (cuid: string, text: TypedText | null): void => {
      if (texts.get(cuid) === text) {
        texts.delete(cuid);
      }
    },
    all: () => [...texts],
  };
}

function placeTexts(): PlaceTexts {
  const fields = new Map<string | null, TypedText>();
  const edits = startedTexts();
  const replies = startedTexts();
  const listeners = new Set<() => void>();
  const gone = new Set<string>();
  const field = (threadCuid: string | null) => {
    const text = fields.get(threadCuid) ?? typedText();
    fields.set(threadCuid, text);
    return text;
  };
  return {
    field,
    startEdit: edits.start,
    edit: edits.get,
    endEdit: edits.end,
    unsent: () => [...fields.values(), ...edits.all().map(([, text]) => text)].filter((text) => text.changed() && text.get().trim() !== ''),
    startReply: replies.start,
    reply: replies.get,
    endReply: replies.end,
    sayGone: (commentCuid) => gone.add(commentCuid),
    wordsOfGone: (isThere) =>
      [['reply', replies] as const, ['edit', edits] as const].flatMap(([kind, texts]) =>
        texts
          .all()
          .filter(([cuid, text]) => text.changed() && (isThere(cuid, kind) ?? !gone.has(cuid)) === false)
          .map(([, text]) => text),
      ),
    moveToField: (words) => {
      const target = field(null);
      target.set(joinedWords(target.get(), ...words.map((text) => text.get())));
      for (const texts of [replies, edits]) {
        texts.all().forEach(([cuid, text]) => words.includes(text) && texts.end(cuid, text));
      }
    },
    answeredAway: () => listeners.forEach((listener) => listener()),
    onAnsweredAway: (listener) => {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
  };
}

/**
 * Where a text is typed. The community has its address too: the page that the server refuses says no more than its address
 */
export interface TextPlace {
  communityCuid: string;
  communitySlug: string;
  /**
   * The chat space, the conversation, or the item that the comments are about
   */
  cuid: string;
  /**
   * The space, which the navigation of its community names. Null: a conversation of direct messages
   */
  spaceCuid: string | null;
}

const places = new Map<string, { place: TextPlace; texts: PlaceTexts }>();

function forgetPlaces(isClosed: (place: TextPlace) => boolean): void {
  places.forEach(({ place }, key) => {
    if (isClosed(place)) {
      places.delete(key);
    }
  });
}

/**
 * The texts of a place, for one account. They are in the memory of the tab: they stay when the page of the place goes away
 * and comes back ("Back", another space), until the tab loads the application again. Nothing is written in the browser.
 *
 * The tab forgets them where it forgets the pages of its history: all of them at a page for another account or for no
 * account (history-account.ts), and those of a space or of a community when a page says that the access ended
 * (history-spaces.ts)
 */
export function textsOf(accountCuid: string | null, place: TextPlace): PlaceTexts {
  const key = `${accountCuid ?? ''} ${place.cuid}`;
  const texts = places.get(key)?.texts ?? placeTexts();
  places.set(key, { place, texts });
  return texts;
}

/**
 * The texts of the spaces of a community that are not among the ones that the reader can open
 */
export function forgetTextsOfClosedSpaces(communityCuid: string, openSpaces: ReadonlySet<string>): void {
  forgetPlaces((place) => place.spaceCuid !== null && place.communityCuid === communityCuid && !openSpaces.has(place.spaceCuid));
}

/**
 * The texts of every place of a community, its conversations too
 */
export function forgetTextsOfCommunity(communitySlug: string): void {
  forgetPlaces((place) => place.communitySlug === communitySlug);
}

export function forgetTypedTexts(): void {
  places.clear();
}
