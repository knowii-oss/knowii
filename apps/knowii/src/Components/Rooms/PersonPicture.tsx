import type { CSSProperties } from 'react';
import { useEffect, useRef } from 'react';
import type { Author } from '@knowii/common';
import { FaMicrophoneSlash, FaThumbtack, FaVolumeHigh, FaWifi } from 'react-icons/fa6';
import { Avatar, cn } from '@/Components/ui';
import type { ConnectedPerson, RoomConnection } from './connection';
import { ROOM_WORDS } from './room-words';
import { HandSign } from './RoomHands';

export interface PersonPictureProps {
  connection: RoomConnection;
  person: ConnectedPerson;
  /**
   * Null: our server did not tell the name yet
   */
  author: Author | null;
  size: 'normal' | 'small';
  isPinned: boolean;
  /**
   * Null: nothing to choose, because nobody else is there
   */
  onPin: (() => void) | null;
  style?: CSSProperties;
  className?: string;
}

/**
 * One person in a live room (#1933, rooms design 6 and 13): the picture, or the avatar, with the name and the state in words. A person
 * who speaks has a border and a sign, not a color only, and so has a weak connection
 */
export function PersonPicture({ connection, person, author, size, isPinned, onPin, style, className }: PersonPictureProps) {
  const element = useRef<HTMLVideoElement>(null);
  const { cuid, camera, isMe } = person;
  const isSeen = camera && !person.stopped;
  useEffect(() => (camera && element.current ? connection.show(cuid, 'camera', element.current) : undefined), [connection, cuid, camera]);
  const name = isMe ? ROOM_WORDS.you : (author?.name ?? ROOM_WORDS.someone);
  const whose = isMe ? ROOM_WORDS.yourPictureLower : name;
  const isSmall = size === 'small';
  const states = [
    person.speaking && ROOM_WORDS.speaking,
    !person.microphone && ROOM_WORDS.microphoneOff,
    person.weak && ROOM_WORDS.weak,
    camera && !isSeen && ROOM_WORDS.pictureStopped,
    person.hand !== null && ROOM_WORDS.handUp,
  ].filter(Boolean);

  return (
    <li
      style={style}
      className={cn(
        'group relative isolate flex min-w-0 items-center justify-center overflow-hidden rounded-xl bg-surface',
        person.speaking ? 'outline-3 -outline-offset-3 outline-success' : 'outline-1 -outline-offset-1 outline-border',
        className,
      )}
    >
      {/* It stays under the avatar when it is stopped: the page sees there when it moves again */}
      {camera && (
        <video
          ref={element}
          autoPlay
          playsInline
          muted
          aria-hidden="true"
          className={cn('absolute inset-0 -z-10 size-full object-cover', isMe && '-scale-x-100', !isSeen && 'opacity-0')}
        />
      )}
      {!isSeen && <Avatar name={author?.name} imageUrl={author?.avatar_url} size={isSmall ? 'md' : 'xl'} />}
      {person.hand !== null && <HandSign isSmall={isSmall} />}
      <p
        className={cn(
          'absolute bottom-1.5 left-1.5 flex max-w-[calc(100%-0.75rem)] items-center gap-1.5 rounded-md bg-background/85 font-bold text-primary',
          isSmall ? 'px-1.5 text-xs leading-5' : 'px-2 py-0.5 text-sm',
        )}
      >
        {person.speaking && <FaVolumeHigh aria-hidden="true" className="shrink-0 text-success" />}
        {!person.microphone && <FaMicrophoneSlash aria-hidden="true" className="shrink-0" />}
        {person.weak && (
          <span aria-hidden="true" className="flex shrink-0 items-center">
            <FaWifi className="text-warning" />
            {/* A small picture has no room for the words: the mark says it, not the color alone */}
            {isSmall && '!'}
          </span>
        )}
        <span dir="auto" className="truncate">
          {isSmall ? name.split(' ')[0] : name}
        </span>
        <span className="sr-only">{states.map((state) => `, ${state}`).join('')}</span>
        {person.weak && !isSmall && (
          <span aria-hidden="true" className="shrink-0 font-normal">
            {ROOM_WORDS.weak}
          </span>
        )}
      </p>
      {onPin && isSmall && (
        // The whole small picture is the button
        <button
          type="button"
          onClick={onPin}
          aria-label={ROOM_WORDS.pin(whose)}
          className="absolute inset-0 cursor-pointer rounded-xl focus-visible:-outline-offset-4"
        />
      )}
      {onPin && !isSmall && (
        <button
          type="button"
          onClick={onPin}
          aria-label={isPinned ? ROOM_WORDS.unpin(whose) : ROOM_WORDS.pin(whose)}
          title={isPinned ? ROOM_WORDS.unpin(whose) : ROOM_WORDS.pin(whose)}
          className={cn(
            'absolute top-1.5 right-1.5 flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-2 rounded-lg bg-background/85 px-3 text-sm font-bold hover:bg-background',
            // With a mouse, it shows when the pointer or the focus is there
            !isPinned && 'pointer-fine:opacity-0 pointer-fine:group-hover:opacity-100 pointer-fine:focus-visible:opacity-100',
          )}
        >
          <FaThumbtack aria-hidden="true" />
          {isPinned && ROOM_WORDS.pinned}
        </button>
      )}
    </li>
  );
}
