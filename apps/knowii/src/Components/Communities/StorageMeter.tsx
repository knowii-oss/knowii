import type { CommunityStorage, StorageKind } from '@knowii/common';
import { bytesInWords, limitInWords } from '@knowii/common';
import { cn } from '@/Components/ui';
import { countInWords, KIND_NAMES } from './storage-words';

// Colors of the tags (ADR 0060), as far from each other as four of them can be, also for a person who sees red and green as one
// color. The list below the bar has the same order.
// They stay in a contrast theme of the system: the color is what joins a part of the bar and its line
const KIND_CLASSES: Record<StorageKind, string> = {
  replays: 'forced-color-adjust-none bg-tag-purple',
  images: 'forced-color-adjust-none bg-tag-orange',
  course_files: 'forced-color-adjust-none bg-tag-gray',
  article_images: 'forced-color-adjust-none bg-tag-green',
};

export interface StorageMeterProps {
  storage: CommunityStorage;
  /**
   * One line for each kind of file
   */
  showsKinds?: boolean;
}

/**
 * How much the files take (#1909). The words carry all of it, and the bar is for the eye only. Without a limit there is no bar,
 * and nobody reads about a limit.
 */
export function StorageMeter({ storage, showsKinds = false }: StorageMeterProps) {
  const { used_bytes: used, limit_bytes: limit, kinds } = storage;

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-col gap-2">
        <p>
          <strong className="text-2xl font-extrabold">{bytesInWords(used)}</strong>{' '}
          <span className="text-muted">{limit === null ? 'used' : `of ${limitInWords(limit)} used`}</span>
        </p>
        {limit !== null && (
          <span
            aria-hidden="true"
            data-testid="storage-bar"
            className="flex h-3 gap-px overflow-hidden rounded-full bg-overlay/15 forced-colors:border"
          >
            {kinds
              .filter((one) => one.bytes > 0)
              .map((one) => (
                <span
                  key={one.kind}
                  className={cn('min-w-0.5', KIND_CLASSES[one.kind])}
                  style={{ width: `${Math.min(100, (100 * one.bytes) / limit)}%` }}
                />
              ))}
          </span>
        )}
      </div>
      {showsKinds && (
        <ul className="flex flex-col gap-3">
          {kinds.map((one) => (
            <li key={one.kind} className="flex items-start gap-2 text-sm">
              {limit !== null && <span aria-hidden="true" className={cn('mt-1 size-3 shrink-0 rounded-sm', KIND_CLASSES[one.kind])} />}
              <span className="min-w-0 grow">
                {KIND_NAMES[one.kind]}
                <span className="block text-muted">{countInWords(one.kind, one.files)}</span>
              </span>
              <span className="shrink-0 font-bold tabular-nums">{bytesInWords(one.bytes)}</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
