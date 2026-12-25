import type { ModerationCaseContextLine } from '@knowii/common';
import { MODERATION_WORDS } from './moderation-words';

export interface MessageWindowProps {
  lines: ModerationCaseContextLine[];
  /**
   * A date in words, in the zone of the reader
   */
  date: (value: Date | string | null) => string;
}

/**
 * The messages before a reported direct message (#1394, reports design 5.3), oldest first, for the people who decide. The
 * server chooses them: the messages of the author and of the people who reported, with their text; one line without a name
 * and without a text for the messages of the other participants. Plain text, as the copy of the reported message.
 */
export function MessageWindow({ lines, date }: MessageWindowProps) {
  if (lines.length === 0) {
    return null;
  }
  return (
    <div className="flex flex-col gap-2">
      <h3 id="case-window" className="text-sm font-semibold">
        {MODERATION_WORDS.windowHeading}
      </h3>
      <ol aria-labelledby="case-window" className="flex flex-col gap-2 border-l-2 border-border pl-3">
        {lines.map((line, index) => (
          // The lines are a snapshot of the server, without an identifier: they never change their order
          <li key={index} className="text-sm">
            {line.kind === 'other' ? (
              <p className="text-muted italic">{MODERATION_WORDS.windowOther}</p>
            ) : (
              <>
                <p className="flex flex-wrap gap-x-2">
                  <span dir="auto" className="min-w-0 font-semibold wrap-anywhere">
                    {line.author?.name ?? MODERATION_WORDS.deletedMember}
                  </span>
                  <span className="text-muted">{date(line.created_at)}</span>
                </p>
                {line.is_deleted ? (
                  <p className="text-muted italic">{MODERATION_WORDS.windowDeleted}</p>
                ) : (
                  <p dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                    {line.body}
                  </p>
                )}
              </>
            )}
          </li>
        ))}
      </ol>
    </div>
  );
}
