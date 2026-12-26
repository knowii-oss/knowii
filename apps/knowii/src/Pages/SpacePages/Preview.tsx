import { useState } from 'react';
import type { Community, FreePreview, NavigationSpaceGroup, Program } from '@knowii/common';
import {
  COMMUNITY_ABOUT_URL,
  COMMUNITY_URL,
  formatFileSize,
  knowiiApiClient,
  lockedSpaceEmoji,
  safeHttpUrl,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  useAppData,
} from '@knowii/common';
import { FaCheck, FaCircleCheck, FaFileArrowDown } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import type { BreadcrumbItem } from '@/Components/ui';
import {
  Badge,
  Button,
  Card,
  CardBody,
  CardHeader,
  LinkButton,
  MarkdownContent,
  PageHeading,
  RelativeTime,
  sentence,
} from '@/Components/ui';

interface Props {
  // WARNING: aligned with PageController.php (preview)
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  space: FreePreview['space'];
  page: Omit<FreePreview, 'materials' | 'has_quiz' | 'done' | 'space'>;
  materials: FreePreview['materials'];
  hasQuiz: boolean;
  done: boolean;
  // The program that the reader follows, or the one that holds this lesson as a step
  program: Program | null;
  inProgram: InProgram | null;
}

/**
 * A free lesson, or a free page, for a member who does not read its space (#1881, ADR 0086, design 9.4). The lesson and its
 * files, and nothing else of the space: no outline, no position, no other lesson, no quiz
 */
export default function FreePreviewPage({ community, spaceGroups, space, page, materials, done }: Props) {
  const spaceHref = space.locked ? route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }) : undefined;
  const emoji = space.locked ? lockedSpaceEmoji(space) : SPACE_TYPE_LABELS[space.type].emoji;
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: space.name, icon: <span aria-hidden="true">{emoji}</span>, ...(spaceHref ? { href: spaceHref } : {}) },
    { label: page.title },
  ];

  return (
    <AppLayout
      browserPageTitle={`${page.title} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={spaceGroups}
        activeSpaceCuid={space.locked ? space.cuid : undefined}
        contentWidth="readable"
      >
        <article className="readable-width flex min-w-0 flex-col gap-4">
          <header className="flex flex-col gap-2">
            {/* The place of "Lesson 1 of 7" on the page of the course: over the title, and under it on a phone */}
            <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted">
              <Badge variant="info">Free preview</Badge>
              {page.type === 'lesson' ? 'Lesson' : 'Page'}
            </p>
            <PageHeading dir="auto" className="max-md:order-first">
              {page.title}
            </PageHeading>
            <p className="text-xs wrap-anywhere text-muted">
              Updated <RelativeTime date={page.updated_at} />
              {page.author && (
                <>
                  {' '}
                  by <span dir="auto">{page.author.name}</span>
                </>
              )}
            </p>
          </header>

          {page.video && <VideoPlayer video={page.video} title={page.title} />}

          <MarkdownContent html={page.body_html ?? ''} className="break-words" />

          <Materials materials={materials} />

          <div className="mt-4 flex flex-col gap-6 border-t border-border pt-6">
            {page.type === 'lesson' && <OwnMark key={page.cuid} communityCuid={community.cuid} pageCuid={page.cuid} loaded={done} />}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-3">
              <p>
                {page.type === 'lesson'
                  ? sentence`This is a free lesson of ${space.name}.`
                  : sentence`This is a free page of ${space.name}.`}
              </p>
              <LinkButton
                href={spaceHref ?? route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })}
                variant="secondary"
                className="max-md:h-11"
              >
                {spaceHref ? PROGRAM_WORDS.wayIn : PROGRAM_WORDS.askTheTeam}
              </LinkButton>
            </div>
          </div>
        </article>
      </CommunityShell>
    </AppLayout>
  );
}

/**
 * The files and the links of the lesson, to read only
 */
function Materials({ materials }: { materials: FreePreview['materials'] }) {
  if (materials.length === 0) {
    return null;
  }

  return (
    <Card as="section" aria-labelledby="lesson-materials">
      <CardHeader title={<span id="lesson-materials">Materials</span>} icon={<FaFileArrowDown aria-hidden="true" />} />
      <CardBody>
        <ul aria-labelledby="lesson-materials" className="flex flex-col divide-y divide-border rounded-lg border border-border bg-well">
          {materials.map((material) => {
            const isFile = material.kind === 'file';
            const href = isFile ? material.download_path : safeHttpUrl(material.url ?? '');
            return (
              <li key={material.cuid} className="flex min-w-0 flex-col px-4 py-2">
                {href ? (
                  <a
                    href={href}
                    {...(isFile ? { download: material.file_name ?? true } : { target: '_blank', rel: 'noopener noreferrer' })}
                    className="touch-target font-bold break-words hover:underline"
                  >
                    <span dir="auto">{material.title}</span>
                    <span className="sr-only">{isFile ? ' (download)' : ' (opens in a new tab)'}</span>
                  </a>
                ) : (
                  <span dir="auto" className="font-bold break-words">
                    {material.title}
                  </span>
                )}
                <span className="text-xs break-all text-muted">
                  {isFile
                    ? `${material.file_name ?? 'File'}${material.size_bytes === null ? '' : ` · ${formatFileSize(material.size_bytes)}`}`
                    : material.url}
                </span>
              </li>
            );
          })}
        </ul>
      </CardBody>
    </Card>
  );
}

/**
 * The own mark of the reader on this lesson. The button stays the same element, so it keeps the focus
 */
function OwnMark({ communityCuid, pageCuid, loaded }: { communityCuid: string; pageCuid: string; loaded: boolean }) {
  const { showToast } = useAppData();
  const [done, setDone] = useState(loaded);
  const [saving, setSaving] = useState(false);

  const change = async () => {
    if (saving) {
      return;
    }
    setSaving(true);
    const { markDone, takeMarkBack } = knowiiApiClient.communities.freePreviews;
    const result = await (done ? takeMarkBack(communityCuid, pageCuid) : markDone(communityCuid, pageCuid));
    setSaving(false);
    if (result.ok) {
      setDone(!done);
      return;
    }
    showToast({ severity: 'error', summary: result.status === 404 ? 'This lesson is not free any more.' : result.message });
  };

  return (
    <div className="flex flex-wrap items-center">
      <p role="status" className={done ? 'mr-3 flex items-center gap-2 font-bold' : ''}>
        {done && (
          <>
            <FaCircleCheck aria-hidden="true" className="text-success" />
            Lesson done
          </>
        )}
      </p>
      <Button
        variant={done ? 'ghost' : 'primary'}
        size={done ? 'sm' : 'md'}
        className="max-md:h-11"
        aria-busy={saving || undefined}
        onClick={() => void change()}
      >
        {!done && <FaCheck aria-hidden="true" />}
        {done ? 'Undo' : PROGRAM_WORDS.markAsDone}
      </Button>
    </div>
  );
}
