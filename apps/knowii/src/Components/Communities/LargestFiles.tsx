import { Link } from '@inertiajs/react';
import type { StorageFile, StorageKind } from '@knowii/common';
import { bytesInWords } from '@knowii/common';
import { FaFileLines, FaFilm, FaImage, FaNewspaper } from 'react-icons/fa6';
import { useAccountTimeZone } from '@/Components/ui';
import { fileName, nightInWords, placeDetails, placeName } from './storage-words';

const ICONS: Record<StorageKind, typeof FaImage> = {
  replays: FaFilm,
  images: FaImage,
  course_files: FaFileLines,
  article_images: FaNewspaper,
};

/**
 * The largest files (#1909), each one with the place where a person deletes it. An image of a private conversation has its size
 * only
 */
export function LargestFiles({ files }: { files: StorageFile[] }) {
  const zone = useAccountTimeZone();

  return (
    <ul className="-my-3 flex flex-col divide-y divide-border">
      {files.map((file, index) => {
        const Icon = ICONS[file.kind];
        return (
          <li key={index} className="flex items-start gap-3 py-3">
            <span aria-hidden="true" className="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-well text-muted">
              <Icon className="size-4" />
            </span>
            <div className="min-w-0 grow text-sm">
              <p dir={file.name === null ? undefined : 'auto'} className="font-bold wrap-anywhere">
                {fileName(file)}
              </p>
              {file.kind === 'article_images' && <p className="text-muted">The images of the article</p>}
              {file.place !== null && (
                <>
                  <Link href={file.place.url} className="simple-link touch-target wrap-anywhere">
                    {placeName(file.place)}
                  </Link>
                  <p className="wrap-anywhere text-muted">{placeDetails(file.place)}</p>
                </>
              )}
              {file.is_private && (
                <p className="text-muted">
                  {file.kind === 'replays' ? 'Only the people who can open its event see it' : 'Only the people of the conversation see it'}
                </p>
              )}
              {file.goes_on !== null && <p className="text-muted">It goes by itself in the night of {nightInWords(file.goes_on, zone)}</p>}
            </div>
            <p className="shrink-0 text-sm font-bold tabular-nums">{bytesInWords(file.bytes)}</p>
          </li>
        );
      })}
    </ul>
  );
}
