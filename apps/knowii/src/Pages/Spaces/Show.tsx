import { useEffect } from 'react';
import { Link, router } from '@inertiajs/react';
import type {
  ChatMessage,
  ClosedGates,
  Community,
  CommunityResource,
  CourseProgress,
  EventScope,
  Page,
  Paginated,
  Post,
  Program,
  Space,
  SpaceEvent,
  NavigationSpaceGroup,
  SpacePermissions,
} from '@knowii/common';
import { COMMUNITY_SETTINGS_URL, COMMUNITY_URL, safeHttpUrl, SPACE_TYPE_LABELS, SPACE_URL, useFeature, useTypedPage } from '@knowii/common';
import { FaArrowUpRightFromSquare, FaGear } from 'react-icons/fa6';
import { cameFromHistory } from '@/history-moves';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { InProgramLine } from '@/Components/Programs/InProgramLine';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { StepBar } from '@/Components/Programs/StepBar';
import { useProgramBeside } from '@/Components/Programs/use-program-beside';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { SpaceHeader } from '@/Components/Spaces/SpaceHeader';
import type { BreadcrumbItem } from '@/Components/ui';
import { buttonClasses, EmptyState } from '@/Components/ui';
import { PostList } from '@/Components/Posts/PostList';
import { ResourceList } from '@/Components/Resources/ResourceList';
import { EventList } from '@/Components/Events/EventList';
import { PageList } from '@/Components/SpacePages/PageList';
import { CourseMaterials } from '@/Components/SpacePages/CourseMaterials';
import { ChatSpace } from '@/Components/Chat/ChatSpace';
import { followSpaceOf } from '@/Components/Notifications/thread-follow-words';

// The prop that holds the marks "Free preview" (#1881)
const MARKED_PROPS = ['pages'];
const NO_PROPS: string[] = [];

interface Props {
  // WARNING: aligned with SpaceController.php
  community: Community;
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  permissions: SpacePermissions;
  // Discussion spaces only: the first page of posts
  posts: Paginated<Post> | null;
  // Resources spaces only: the first page of resources (ADR 0015)
  resources: Paginated<CommunityResource> | null;
  // Events spaces only (#1514): the first page of the list that `eventsScope` names ("upcoming" or "past")
  events: Paginated<SpaceEvent> | null;
  eventsScope: EventScope | null;
  // Page spaces (#1179): the titles, in their order
  pages: Page[] | null;
  // Course spaces (#1304): the progress of the member, null for a reader who is not a member
  progress: CourseProgress | null;
  // Chat spaces (#1185): the newest messages and where the unread ones start
  chat: { messages: ChatMessage[]; has_more: boolean; first_unread_cuid: string | null } | null;
  // The program that the reader follows from step to step (#1865), when the space is one of its steps
  program: Program | null;
  inProgram: InProgram | null;
  // Course spaces (#1910): what the plan of the community does not give, for the people who write the programs
  closed_gates?: ClosedGates;
}

const EMPTY_STATES: Record<Space['type'], { title: string; description: string }> = {
  discussion: { title: 'No posts yet', description: 'Posts and their comments will show here.' },
  chat: { title: 'No messages yet', description: 'Messages and threads will show here, in real time.' },
  pages: { title: 'No pages yet', description: 'The pages of this space will show here, in order.' },
  course: { title: 'No lessons yet', description: 'The lessons of this course will show here, in order.' },
  resources: FIRST_STEPS_WORDS.noResources,
  link: { title: 'No address', description: 'This link has no valid address. The team can fix it.' },
  // The list of an events space has its own empty states, one per scope (EventList, #1514)
  events: { title: 'No events yet', description: 'The events of this space will show here.' },
};

/**
 * A link space (#1294, ADR 0026) has no content. The navigation opens its page at once; a member who comes to this
 * page from a bookmark sees where the link goes before leaving Knowii (no automatic redirect).
 */
function LinkSpace({ space }: { space: Space }) {
  const url = safeHttpUrl(space.url);
  if (!url) {
    return <EmptyState icon={SPACE_TYPE_LABELS.link.emoji} title={EMPTY_STATES.link.title} description={EMPTY_STATES.link.description} />;
  }
  return (
    <section aria-labelledby="link-space-title" className="flex flex-col items-start gap-3 rounded-xl border border-border p-6">
      <h2 id="link-space-title" className="text-lg font-bold">
        This link opens a page outside Knowii
      </h2>
      <p className="break-all text-muted">{url}</p>
      <a href={url} target="_blank" rel="noopener noreferrer" className={buttonClasses({ variant: 'primary' })}>
        <FaArrowUpRightFromSquare aria-hidden="true" />
        Open the page <span className="sr-only">(in a new tab)</span>
      </a>
    </section>
  );
}

export default function SpacePage(props: Props) {
  const hasPrograms = useFeature('programs');
  const page = useTypedPage();
  const { community, space } = props;
  const beside = useProgramBeside(
    community,
    props.program,
    { type: 'space', cuid: space.cuid },
    props.pages && props.progress
      ? { lessons: props.pages.filter((item) => item.kind !== 'section'), completed: props.progress.completed_lessons, current: null }
      : undefined,
  );
  const typeLabel = SPACE_TYPE_LABELS[space.type];
  // On a small screen, a chat fills the screen (#1582)
  const isChat = space.type === 'chat' && props.chat !== null;

  // The threads say when the member muted the space: they can have changed it since the tab kept this page
  useEffect(() => {
    if (isChat && community.is_member === true && cameFromHistory()) {
      router.reload({ only: ['spaceGroups'] });
    }
  }, [isChat, community.is_member, space.cuid]);

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    // The way back is to the program, as on the page of every other step
    ...(beside ? [programCrumb(community, beside.program)] : []),
    { label: space.name, icon: <span aria-hidden="true">{space.emoji || typeLabel.emoji}</span> },
  ];

  return (
    <AppLayout
      browserPageTitle={`${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      fillsScreen={isChat}
      pageActions={
        props.permissions.canManageSpaces ? (
          <Link
            href={route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug })}
            preserveState={true}
            className={buttonClasses({ variant: 'ghost', size: 'sm' })}
          >
            <FaGear aria-hidden="true" />
            Manage spaces
          </Link>
        ) : null
      }
    >
      <CommunityShell
        community={community}
        spaceGroups={props.spaceGroups}
        activeSpaceCuid={space.cuid}
        // A grid of resources uses the width, and so does the column of a thread beside a chat (#1582); a list of posts reads
        // better in a column
        contentWidth={space.type === 'resources' || isChat ? 'wide' : 'readable'}
        fillsScreen={isChat}
        // The marks "Free preview" of the list, which the people who manage the pages see (#1881)
        treeProps={props.permissions.canManagePages ? MARKED_PROPS : NO_PROPS}
      >
        <div className={isChat ? 'readable-width' : undefined}>
          {beside && <StepBar spaceName={space.name} community={community} spaceGroups={props.spaceGroups} beside={beside} />}
          {!beside && props.inProgram && (
            <div className="mb-3">
              <InProgramLine
                inProgram={props.inProgram}
                href={route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug, program: props.inProgram.slug })}
              />
            </div>
          )}
          <SpaceHeader community={community} space={space} folds={isChat && (beside ? 'low' : true)} />
        </div>

        {space.type === 'discussion' && props.posts ? (
          <PostList
            community={community}
            space={space}
            initialPosts={props.posts}
            canContribute={props.permissions.canContribute}
            canReact={props.permissions.canReact}
            canModerate={props.permissions.canModerate}
          />
        ) : space.type === 'chat' && props.chat ? (
          <ChatSpace
            community={community}
            space={space}
            initialMessages={props.chat.messages}
            hasMore={props.chat.has_more}
            firstUnreadCuid={props.chat.first_unread_cuid}
            currentUserCuid={page.props.auth.user?.cuid ?? null}
            canWrite={props.permissions.canContribute}
            canReact={props.permissions.canReact}
            follow={community.is_member === true ? followSpaceOf(space, props.spaceGroups) : undefined}
            presenceEnabled={community.is_member === true}
            showsOnlineStatus={page.props.auth.user?.show_online_status !== false}
          />
        ) : (space.type === 'pages' || space.type === 'course') && props.pages ? (
          <div className="flex flex-col gap-6">
            <PageList
              community={community}
              space={space}
              pages={props.pages}
              canManagePages={props.permissions.canManagePages}
              // The rule of the server (ProgramPolicy): a personal community has no programs, and no one has on an instance
              // without them (#1908). With a plan that has none, the page "Programs" says it (#1910)
              canMakeProgram={
                hasPrograms &&
                props.permissions.canManageSpaces &&
                community.visibility !== 'personal' &&
                props.closed_gates?.programs === undefined
              }
              progress={props.progress}
              // A page of another space is no part of the step
              program={beside?.course && beside.program.slug}
            />
            {/* The files and links of the course and of its sections (#1336); the ones of a lesson are on its page */}
            {space.type === 'course' && (
              <CourseMaterials
                title="Course materials"
                communityCuid={community.cuid}
                spaceCuid={space.cuid}
                targets={[
                  { pageCuid: null, label: 'Whole course' },
                  ...props.pages.filter((item) => item.kind === 'section').map((item) => ({ pageCuid: item.cuid, label: item.title })),
                ]}
                canManage={props.permissions.canManagePages}
              />
            )}
          </div>
        ) : space.type === 'resources' && props.resources ? (
          <ResourceList
            community={community}
            space={space}
            initialResources={props.resources}
            canContribute={props.permissions.canContribute}
          />
        ) : space.type === 'events' && props.events ? (
          <EventList
            // No key: a change of scope ("Upcoming", "Past") keeps the two links and their focus. The list starts its
            // cards again itself
            community={community}
            space={space}
            initialEvents={props.events}
            scope={props.eventsScope ?? 'upcoming'}
            canContribute={props.permissions.canContribute}
          />
        ) : space.type === 'link' ? (
          <LinkSpace space={space} />
        ) : (
          <EmptyState icon={typeLabel.emoji} title={EMPTY_STATES[space.type].title} description={EMPTY_STATES[space.type].description} />
        )}
      </CommunityShell>
    </AppLayout>
  );
}
