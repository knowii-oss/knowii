import type { Author } from '@knowii/common';
import { EVENT_WORDS } from './event-words';
import { EventMemberLine } from './EventMemberLine';

export interface EventHostProps {
  /**
   * Null when the account of the host was deleted
   */
  host: Author | null;
  /**
   * The member who created the event, for the owner and the admins when it is not the host (ADR 0053 point 5). Null or
   * absent for the other readers
   */
  createdBy?: Author | null | undefined;
  communitySlug: string;
}

/**
 * The host of an event (#1514, design 6.2): the avatar, the name and the username. The name links to the member page when
 * the server says that the reader can open it (`can_open`, #1586): a visitor and a person who is not a member read the name
 * as text (ADR 0044 point 6), and so does a member when the host left the community. Under it, for
 * the owner and the admins, "Created by" and the member who created the event when it is another member (ADR 0053
 * point 5): the server gives it to nobody else.
 */
export function EventHost({ host, createdBy, communitySlug }: EventHostProps) {
  return (
    <section aria-labelledby="event-host-title" className="flex flex-col gap-2">
      <h2 id="event-host-title" className="text-sm font-bold text-muted">
        {EVENT_WORDS.host}
      </h2>
      {host ? (
        <p>
          <EventMemberLine member={host} communitySlug={communitySlug} link={host.can_open === true} />
        </p>
      ) : (
        <p className="font-bold">{EVENT_WORDS.deletedMember}</p>
      )}
      {createdBy && (
        <p data-slot="event-created-by" className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted">
          <span>{EVENT_WORDS.createdBy}</span>
          <EventMemberLine member={createdBy} communitySlug={communitySlug} link={createdBy.can_open === true} />
        </p>
      )}
    </section>
  );
}
