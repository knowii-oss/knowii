import { Link } from '@inertiajs/react';
import type { CommunityResource } from '@knowii/common';
import { resourceLevelSchemaOptions, resourceTypeSchemaOptions, safeHttpUrl } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { buttonClasses } from '@/Components/ui';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { CaptureStatus } from './CaptureStatus';
import { ResourceTypeIcon } from './ResourceTypeIcon';

export interface ResourceCardProps {
  resource: CommunityResource;
  href: string;
  /**
   * The level of the name: under the title of a card (the default), or right under the title of the page
   */
  titleAs?: 'h2' | 'h3';
}

/**
 * A resource in a list: cover thumbnail, icon of the type, name, description, and one line with the level and the type
 * ("Beginner · Article", #1592). The cover comes from the Knowii origin (ADR 0016); it is decorative, the name says what
 * the resource is.
 */
export function ResourceCard({ resource, href, titleAs: Title = 'h3' }: ResourceCardProps) {
  const name = resource.name || resource.resource.name;
  const description = resource.description || resource.resource.description;
  const externalUrl = safeHttpUrl(resource.resource.url);
  const cover = resource.resource.cover_image_thumbnail_url;
  // No level: nothing to say
  const level = resource.level === 'unknown' ? undefined : resourceLevelSchemaOptions.find((option) => option.level === resource.level);
  const type = resourceTypeSchemaOptions.find((option) => option.type === resource.type);
  const meta = [level?.name, type?.name].filter(Boolean).join(' · ');

  return (
    <div className="flex h-full items-start gap-3 rounded-lg border border-border bg-well p-3 transition-colors hover:border-overlay/40">
      {cover && <img src={cover} alt="" loading="lazy" className="h-16 w-24 shrink-0 rounded-md bg-overlay/10 object-cover" />}
      <Link href={href} preserveState={true} className="min-w-0 grow rounded wrap-anywhere">
        <Title className="flex items-center gap-2 text-base font-bold">
          {/* The line under the description names the type */}
          <span aria-hidden="true" className="shrink-0">
            <ResourceTypeIcon type={resource.type} className="text-sm text-muted" />
          </span>
          <span dir="auto" className="min-w-0 wrap-anywhere">
            {name}
          </span>
        </Title>
        {description && (
          <p dir="auto" className="my-1 line-clamp-2 text-sm text-muted">
            {description}
          </p>
        )}
        {meta && <p className="text-xs text-muted">{meta}</p>}
        <CaptureStatus status={resource.capture_status} />
      </Link>
      {externalUrl && (
        <a
          href={externalUrl}
          target="_blank"
          rel="noreferrer"
          aria-label={`Open "${name}" in a new tab`}
          className={buttonClasses({ variant: 'secondary', size: 'sm', iconOnly: true })}
        >
          <FaArrowUpRightFromSquare aria-hidden="true" />
        </a>
      )}
      <ContentMenu
        label={`More actions for ${name}`}
        report={{ kind: 'resource', cuid: resource.cuid, author: resource.curator ?? null }}
      />
    </div>
  );
}
