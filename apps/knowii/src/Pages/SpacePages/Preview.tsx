import { useState } from 'react';
import type { Community, FreePreview, NavigationSpaceGroup, Program } from '@knowii/common';
import {
  COMMUNITY_ABOUT_URL,
  COMMUNITY_URL,
  HttpStatus,
  knowiiApiClient,
  lockedSpaceEmoji,
  PAGE_URL,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  useAppData,
} from '@knowii/common';
import { FaCheck, FaCircleCheck, FaListCheck } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { InProgramLine } from '@/Components/Programs/InProgramLine';
import { outdatedToast, refusalToast, showRefusal } from '@/Components/Programs/mark-refusal';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { ProgramOutline } from '@/Components/Programs/ProgramOutline';
import { StepEnd } from '@/Components/Programs/StepEnd';
import { useProgramBeside } from '@/Components/Programs/use-program-beside';
import { OUTLINE_COLUMN_QUERY } from '@/Components/SpacePages/CourseOutline';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { LessonMaterials } from '@/Components/SpacePages/LessonMaterials';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import type { BreadcrumbItem } from '@/Components/ui';
import { Badge, Button, cn, LinkButton, MarkdownContent, PageHeading, RelativeTime, useMediaQuery } from '@/Components/ui';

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
 * files, and nothing else of the space: no outline, no position, no other lesson, no question of the quiz. With a program that
 * the person follows, the program is beside it, as on the page of the course (#1866).
 */
export default function FreePreviewPage(props: Props) {
  const { community, spaceGroups, space, page, inProgram } = props;
  const beside = useProgramBeside(community, props.program, { type: 'page', cuid: page.cuid });
  const outlineLayout = useMediaQuery(OUTLINE_COLUMN_QUERY) ? 'column' : 'disclosure';
  const spaceHref = space.locked ? route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }) : undefined;
  const emoji = space.locked ? lockedSpaceEmoji(space) : SPACE_TYPE_LABELS[space.type].emoji;
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    beside
      ? programCrumb(community, beside.program)
      : { label: space.name, icon: <span aria-hidden="true">{emoji}</span>, ...(spaceHref ? { href: spaceHref } : {}) },
    { label: page.title },
  ];
  const outline = beside && <ProgramOutline community={community} program={beside.program} step={beside.step} layout={outlineLayout} />;

  return (
    <AppLayout
      browserPageTitle={`${page.title} - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={spaceGroups}
        activeSpaceCuid={space.locked ? space.cuid : undefined}
        contentWidth={outline ? 'wide' : 'readable'}
      >
        <div className={cn('flex', outlineLayout === 'column' ? 'flex-row items-start gap-8' : 'flex-col gap-4')}>
          <article className="readable-width flex min-w-0 flex-col gap-4">
            <header className="flex flex-col gap-2">
              {/* The place of "Lesson 1 of 7" on the page of the course: over the title, and under it on a phone */}
              <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted">
                <Badge variant="info">{FREE_PREVIEW_WORDS.label}</Badge>
                <span>{beside ? PROGRAM_WORDS.aboutStep(beside.step.type, beside.step.minutes) : FREE_PREVIEW_WORDS.kind[page.type]}</span>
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
              {!beside && inProgram && (
                <InProgramLine
                  inProgram={inProgram}
                  href={route(PAGE_URL, {
                    communitySlug: community.slug,
                    spaceSlug: space.slug,
                    pageSlug: page.slug,
                    program: inProgram.slug,
                  })}
                />
              )}
            </header>
            {outlineLayout === 'disclosure' && outline}

            {page.video && <VideoPlayer video={page.video} title={page.title} />}

            <MarkdownContent html={page.body_html ?? ''} className="break-words" />

            <LessonMaterials materials={props.materials} />

            {props.hasQuiz && (
              <p className="flex items-start gap-2 text-muted">
                <FaListCheck aria-hidden="true" className="mt-1 shrink-0" />
                {FREE_PREVIEW_WORDS.hasQuiz(page.type)}
              </p>
            )}

            {beside ? (
              <StepEnd community={community} spaceGroups={spaceGroups} beside={beside} />
            ) : (
              <div className="mt-4 flex flex-col gap-6 border-t border-border pt-6">
                {page.type === 'lesson' && (
                  <OwnMark key={page.cuid} communityCuid={community.cuid} pageCuid={page.cuid} loaded={props.done} />
                )}
                <div className="flex flex-wrap items-center gap-x-4 gap-y-3">
                  <p>{FREE_PREVIEW_WORDS.freeOf(page.type, space.name)}</p>
                  <LinkButton
                    href={spaceHref ?? route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })}
                    variant="secondary"
                    className="max-md:h-11"
                  >
                    {spaceHref ? PROGRAM_WORDS.wayIn : PROGRAM_WORDS.askTheTeam}
                  </LinkButton>
                </div>
              </div>
            )}
          </article>
          {outlineLayout === 'column' && outline}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}

/**
 * The own mark of the reader on this lesson. The button stays the same element, so it keeps the focus
 */
function OwnMark({ communityCuid, pageCuid, loaded }: { communityCuid: string; pageCuid: string; loaded: boolean }) {
  const { showToast } = useAppData();
  const [done, setDone] = useState(loaded);
  const [source, setSource] = useState(loaded);
  // A reload brings the mark of now: another tab, or the end of a program that was beside the lesson
  if (source !== loaded) {
    setSource(loaded);
    setDone(loaded);
  }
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
    void showRefusal(
      showToast,
      result,
      result.status === HttpStatus.NOT_FOUND
        ? outdatedToast(result, FREE_PREVIEW_WORDS.notFree('lesson'))
        : refusalToast(result, done ? FREE_PREVIEW_WORDS.stillMarked : FREE_PREVIEW_WORDS.notMarked),
    );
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
        {done ? FREE_PREVIEW_WORDS.undo : PROGRAM_WORDS.markAsDone}
      </Button>
    </div>
  );
}
