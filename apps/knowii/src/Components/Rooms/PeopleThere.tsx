import type { EventRoom, RoomPerson } from '@knowii/common';
import { Avatar } from '@/Components/ui';
import { ROOM_WORDS } from './room-words';

const NAMED = 3;

/**
 * Everybody else in the room. This person is there too for a moment after a tab that crashed, or on another device: "Ada is there." would
 * be strange to read for Ada
 */
export const othersOf = (room: EventRoom | null, me: string): RoomPerson[] => (room?.people ?? []).filter((one) => one.author.cuid !== me);

/**
 * Who is in a live room now (#1933), on the page of the event and at the door: "Ada, Ben, Cem and 2 more are there.", and the
 * pictures of all of them. The server gives the names only to a person who may join or run the room
 */
export function PeopleThere({ people, form }: { people: readonly RoomPerson[]; form: 'words' | 'pictures' }) {
  if (people.length === 0) {
    return null;
  }
  if (form === 'words') {
    const names = people.slice(0, NAMED).map((one) => one.author.name);
    return <>{ROOM_WORDS.there(names, people.length)}</>;
  }
  return (
    <ul aria-label={ROOM_WORDS.peopleTitle} className="flex flex-wrap items-center gap-1.5">
      {people.map(({ author }) => (
        <li key={author.cuid}>
          <Avatar name={author.name} imageUrl={author.avatar_url} size="sm" />
          <span dir="auto" className="sr-only">
            {author.name}
          </span>
        </li>
      ))}
    </ul>
  );
}
