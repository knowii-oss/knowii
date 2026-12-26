import type { HTMLAttributes, ReactNode } from 'react';
import type { FreePreviewMaterial } from '@knowii/common';
import { formatFileSize, safeHttpUrl } from '@knowii/common';
import { FaFileArrowDown, FaLink } from 'react-icons/fa6';
import { SignInPrompt } from '@/Components/Reader/Reader';
import { Card, CardBody, CardHeader, cn } from '@/Components/ui';

/**
 * What a row shows. The address of a file comes from the page: the routes of a course and those of a free lesson are not the same
 */
type MaterialOfRow = Omit<FreePreviewMaterial, 'download_path' | 'mime_type'>;

interface MaterialRowProps extends HTMLAttributes<HTMLLIElement> {
  material: MaterialOfRow;
  /**
   * The address of the file. Null: the reader has to sign in first
   */
  fileHref: string | null;
  /**
   * The controls at the end of the row, for the people who manage the materials
   */
  actions?: ReactNode;
}

const titleLink = 'touch-target font-bold break-words hover:underline';

/**
 * A file or a link of a course or of a lesson (#1336). An address that is not http or https is no link
 */
export function MaterialRow({ material, fileHref, actions, className, ...row }: MaterialRowProps) {
  const isFile = material.kind === 'file';
  const href = isFile ? fileHref : safeHttpUrl(material.url ?? '');
  const Icon = isFile ? FaFileArrowDown : FaLink;
  const title = <span dir="auto">{material.title}</span>;

  return (
    <li {...row} className={cn('flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2', className)}>
      <Icon aria-hidden="true" className="shrink-0 text-muted" />
      {/* Without controls, a long name breaks beside the icon and never goes under it */}
      <span className={cn('flex min-w-0 grow flex-col', !actions && 'basis-0')}>
        {href && isFile ? (
          <a href={href} download={material.file_name ?? true} className={titleLink}>
            {title}
            <span className="sr-only"> (download)</span>
          </a>
        ) : href ? (
          <a href={href} target="_blank" rel="noopener noreferrer" className={titleLink}>
            {title}
            <span className="sr-only"> (opens in a new tab)</span>
          </a>
        ) : (
          <span className="font-bold break-words">{title}</span>
        )}
        {isFile && fileHref === null && <SignInPrompt>Sign in to download</SignInPrompt>}
        <span className="text-xs break-all text-muted">
          {isFile
            ? `${material.file_name ?? 'File'}${material.size_bytes === null ? '' : ` · ${formatFileSize(material.size_bytes)}`}`
            : (material.url ?? '')}
        </span>
      </span>
      {actions}
    </li>
  );
}

/**
 * The files and the links of one lesson, to read only: the page gives them (#1881). `CourseMaterials` loads its own from the
 * route of the space, and has the controls
 */
export function LessonMaterials({ materials }: { materials: FreePreviewMaterial[] }) {
  if (materials.length === 0) {
    return null;
  }

  return (
    <Card as="section" aria-labelledby="lesson-materials">
      <CardHeader title={<span id="lesson-materials">Materials</span>} icon={<FaFileArrowDown aria-hidden="true" />} />
      <CardBody>
        <ul aria-labelledby="lesson-materials" className="flex flex-col divide-y divide-border rounded-lg border border-border bg-well">
          {materials.map((material) => (
            <MaterialRow key={material.cuid} material={material} fileHref={material.download_path} />
          ))}
        </ul>
      </CardBody>
    </Card>
  );
}
