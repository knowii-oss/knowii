import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import type { CommunityResource } from '@knowii/common';
import { MEMBER_URL, resourceLevelSchemaOptions, resourceTypeSchemaOptions, safeHttpUrl, useAppData } from '@knowii/common';
import { FaArrowUpRightFromSquare, FaLink, FaRotateRight } from 'react-icons/fa6';
import { Button, buttonClasses, cn, RelativeTime } from '@/Components/ui';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { ReportMenu } from '@/Components/Reports/ReportMenu';
import { CaptureStatus } from './CaptureStatus';
import { ResourceTypeIcon } from './ResourceTypeIcon';

export interface ResourceDetailsProps {
  communitySlug: string;
  resource: CommunityResource;
  // The address to share: the page of the resource in the community
  shareUrl: string;
  /**
   * Start the capture again (ADR 0018). Absent when the member may not do it
   */
  onCaptureAgain?: (() => void) | undefined;
  // A request to capture again runs
  captureStarting?: boolean;
  /**
   * The program that the reader follows (#1865), under the title. On a phone, both then come before the picture
   */
  program?: ReactNode;
}

const chipClasses = 'rounded-full border border-border px-2 py-0.5';

function hostOf(url: string | null): string | null {
  try {
    return url ? new URL(url).hostname.replace(/^www\./, '') : null;
  } catch {
    return null;
  }
}

/**
 * The page of a resource (#1133): what the community says about it, what the page says about itself, who added it,
 * and the links to open and share it. The captured article comes with #1247.
 */
export function ResourceDetails({
  communitySlug,
  resource,
  shareUrl,
  onCaptureAgain,
  captureStarting = false,
  program = null,
}: ResourceDetailsProps) {
  const { showToast } = useAppData();
  // The member page is for members: a visitor sees the name of the curator, not a link (#1387)
  const isVisitor = useIsVisitor();
  const page = resource.resource;
  const name = resource.name || page.name;
  const articleUrl = safeHttpUrl(page.url);
  const host = hostOf(articleUrl);
  // No level: nothing to say (#1592)
  const level = resource.level === 'unknown' ? undefined : resourceLevelSchemaOptions.find((option) => option.level === resource.level);
  const type = resourceTypeSchemaOptions.find((option) => option.type === resource.type);
  const readingTime = resource.capture?.reading_time ?? null;
  const curator = resource.curator;

  const copyLink = async () => {
    try {
      await navigator.clipboard.writeText(shareUrl);
      showToast({ severity: 'success', summary: 'Link copied' });
    } catch {
      showToast({ severity: 'error', summary: 'Could not copy the link', detail: shareUrl });
    }
  };

  return (
    <article className="flex flex-col gap-5">
      {page.cover_image_thumbnail_url && (
        <img
          src={page.cover_image_thumbnail_url}
          alt={page.cover_image_alt ?? ''}
          className="max-h-72 w-full rounded-lg bg-overlay/10 object-cover"
        />
      )}

      <header className={cn('flex flex-col gap-2', Boolean(program) && 'max-md:order-first')}>
        <div className="flex items-start justify-between gap-2">
          <h1 dir="auto" className="min-w-0 text-2xl leading-7 font-extrabold tracking-tight wrap-anywhere sm:text-3xl sm:leading-9">
            {name}
          </h1>
          <ReportMenu target={{ kind: 'resource', cuid: resource.cuid, author: curator ?? null }} />
        </div>
        {host && (
          <p className="flex items-center gap-2 text-sm text-muted">
            {page.favicon_url && <img src={page.favicon_url} alt="" className="size-4 rounded-sm" />}
            {host}
          </p>
        )}
        <p className="flex flex-wrap gap-2 text-xs text-muted">
          {level && (
            <span className={chipClasses}>
              <span aria-hidden="true">{level.icon} </span>
              {level.name}
            </span>
          )}
          {type && (
            <span className={`${chipClasses} inline-flex items-center gap-1`}>
              <ResourceTypeIcon type={type.type} />
              <span aria-hidden="true">{type.name}</span>
            </span>
          )}
          {readingTime !== null && readingTime > 0 && <span className={chipClasses}>{readingTime} min read</span>}
        </p>
      </header>
      {program && <div className="max-md:order-first">{program}</div>}

      {(resource.capture_status === 'pending' || resource.capture_status === 'capturing') && (
        <CaptureStatus status={resource.capture_status} />
      )}
      {resource.capture_status === 'failed' && (
        <section
          aria-labelledby="resource-capture-failed"
          className="flex flex-col items-start gap-2 rounded-lg border border-border bg-well p-4"
        >
          <h2 id="resource-capture-failed" className="text-sm font-bold">
            <CaptureStatus status="failed" />
          </h2>
          {resource.capture_failure_reason && <p className="text-sm text-muted">{resource.capture_failure_reason}</p>}
          {onCaptureAgain && (
            <Button variant="secondary" size="sm" onClick={onCaptureAgain} loading={captureStarting}>
              <FaRotateRight aria-hidden="true" />
              Save a copy of the page
            </Button>
          )}
        </section>
      )}

      {resource.capture_status === 'skipped' && (
        <p className="flex items-center gap-2 text-sm text-muted">
          <FaLink aria-hidden="true" className="shrink-0" />
          <span>Knowii did not open this page. The member who added it kept only the link.</span>
        </p>
      )}

      {resource.description && (
        <p dir="auto" className="text-base">
          {resource.description}
        </p>
      )}

      {resource.capture_status !== 'skipped' && (page.description || page.name !== name) && (
        <section aria-labelledby="resource-from-the-page" className="rounded-lg border border-border bg-well p-4">
          <h2 id="resource-from-the-page" className="mb-2 text-sm font-bold text-muted">
            From the page
          </h2>
          {page.name !== name && (
            <p dir="auto" className="font-bold">
              {page.name}
            </p>
          )}
          {page.description && (
            <p dir="auto" className="text-sm text-muted">
              {page.description}
            </p>
          )}
        </section>
      )}

      {page.keywords.length > 0 && (
        <ul aria-label="Keywords" className="flex flex-wrap gap-2 text-xs">
          {page.keywords.map((keyword) => (
            <li key={keyword} className={chipClasses}>
              {keyword}
            </li>
          ))}
        </ul>
      )}

      <p className="text-sm wrap-anywhere text-muted">
        Added by{' '}
        {curator ? (
          <>
            {curator.username && !isVisitor ? (
              <Link
                dir="auto"
                href={route(MEMBER_URL, { communitySlug, username: curator.username })}
                preserveState={true}
                className="font-bold text-primary underline"
              >
                {curator.name}
              </Link>
            ) : (
              <span dir="auto" className="font-bold text-primary">
                {curator.name}
              </span>
            )}{' '}
          </>
        ) : (
          // The curator deleted the account (#1261): the resource stays
          <span className="font-bold">Deleted member </span>
        )}
        <RelativeTime date={resource.created_at} />
        {page.published_at && (
          <>
            {' '}
            · published <RelativeTime date={page.published_at} />
          </>
        )}
      </p>

      <div className="flex flex-wrap gap-2">
        {articleUrl && (
          <a href={articleUrl} target="_blank" rel="noreferrer" className={buttonClasses({ variant: 'primary' })}>
            <FaArrowUpRightFromSquare aria-hidden="true" />
            Open the article
          </a>
        )}
        <Button variant="secondary" onClick={copyLink}>
          <FaLink aria-hidden="true" />
          Copy the link
        </Button>
        {onCaptureAgain && resource.capture_status === 'captured' && (
          // A new copy of the page, for example after the site changed it (#1247)
          <Button variant="ghost" onClick={onCaptureAgain} loading={captureStarting}>
            <FaRotateRight aria-hidden="true" />
            Save a new copy of the page
          </Button>
        )}
        {onCaptureAgain && resource.capture_status === 'skipped' && (
          // A link kept without capture (#1294): the member who added it can ask for the copy later
          <Button variant="ghost" onClick={onCaptureAgain} loading={captureStarting}>
            <FaRotateRight aria-hidden="true" />
            Save a copy of the page
          </Button>
        )}
      </div>
    </article>
  );
}
