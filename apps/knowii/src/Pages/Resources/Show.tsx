import AppLayout from '@/Layouts/AppLayout';
import type {
  Comment,
  Community,
  CommunityResource,
  ContentRemovalInput,
  Pagination,
  Space,
  NavigationSpaceGroup,
  Program,
} from '@knowii/common';
import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import {
  COMMUNITY_URL,
  knowiiApiClient,
  RESOURCE_URL,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  useAppData,
  useSocket,
  useTypedPage,
} from '@knowii/common';
import type { BreadcrumbItem } from '@/Components/ui';
import { Button } from '@/Components/ui';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import { ModerationRulesProvider } from '@/Components/Moderation/ModerationRules';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { FaTrash } from 'react-icons/fa6';
import { breadcrumbHome } from '../../Components/BreadcrumbHome';
import { PRODUCT_ICONS } from '@/Components/product-icons';
import type { CapturedArticleData } from '@/Components/Resources/CapturedArticle';
import { CapturedArticle } from '@/Components/Resources/CapturedArticle';
import { ResourceChangesForm } from '@/Components/Resources/ResourceChangesForm';
import { ResourceDetails } from '@/Components/Resources/ResourceDetails';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { InProgramLine } from '@/Components/Programs/InProgramLine';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { StepEnd } from '@/Components/Programs/StepEnd';
import { useProgramBeside } from '@/Components/Programs/use-program-beside';
import { WithProgram } from '@/Components/Programs/WithProgram';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { readersOf } from '@/Components/Spaces/readers';
import { CommentSection } from '@/Components/Comments/CommentSection';

interface Props {
  // WARNING: aligned with CommunityResourceController.php
  community: Community;
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  resource: CommunityResource;
  // Comments on the resource (#1034)
  comments: Comment[];
  // The first page of the comments (ADR 0073)
  commentsPagination: Pagination;
  // The captured article (#1247): members only, null otherwise
  article: CapturedArticleData | null;
  permissions: { canComment: boolean; canModerate: boolean; canCapture: boolean; canUpdate: boolean; canDelete: boolean };
  // The program that the reader follows from step to step (#1865), when the address has it; null without one
  program: Program | null;
  // The program that the reader follows and that has this resource as a step, when the address has no program
  inProgram: InProgram | null;
}

/**
 * A resource of a resources space (ADR 0015, #1133).
 */
export default function ResourcePage(props: Props) {
  const { community, space, resource } = props;
  const beside = useProgramBeside(community, props.program, { type: 'resource', cuid: resource.cuid });
  const name = resource.name || resource.resource.name;
  const page = useTypedPage();
  const { showToast } = useAppData();
  const [captureStarting, setCaptureStarting] = useState(false);
  const [confirmingDeletion, setConfirmingDeletion] = useState(false);
  const [deleting, setDeleting] = useState(false);
  // The member who added it reads why the team deletes it (#1394). Its cuid is the one of their profile: the username names
  // the person
  const curator = resource.curator;
  const toldCurator = curator !== null && curator.username !== page.props.auth.user?.username ? curator.name : null;
  const spaceChannel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );

  // The capture job saves the resource at each step (ADR 0018): the page loads it again
  useSocket({
    channel: spaceChannel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !!page.props.auth.user,
    event: ['community.resource.updated', 'community.resource.deleted'],
    callback: (event, payload) => {
      if (payload.resource_cuid !== resource.cuid) {
        return;
      }
      if (event === 'community.resource.deleted') {
        router.visit(route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }));
        return;
      }
      router.reload({ only: ['resource'] });
    },
  });

  const captureAgain = async () => {
    setCaptureStarting(true);
    const result = await knowiiApiClient.resources.capture(community.cuid, space.cuid, resource.cuid);
    setCaptureStarting(false);
    if (result.ok) {
      router.reload({ only: ['resource'] });
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  // Delete the resource (#324), then go back to the space
  const deleteResource = async (reason: ContentRemovalInput | null): Promise<RemovalErrors | void> => {
    setDeleting(true);
    const result = await knowiiApiClient.resources.delete(community.cuid, space.cuid, resource.cuid, reason ?? {});
    setDeleting(false);
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      if (errors) {
        return errors;
      }
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    setConfirmingDeletion(false);
    showToast({ severity: 'success', summary: 'Resource deleted' });
    router.visit(route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }));
  };

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
    },
    beside
      ? programCrumb(community, beside.program)
      : {
          label: space.name,
          href: route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }),
          icon: <span aria-hidden="true">{space.emoji || SPACE_TYPE_LABELS[space.type].emoji}</span>,
        },
    { label: name, icon: <PRODUCT_ICONS.resource aria-hidden="true" /> },
  ];

  return (
    <AppLayout
      browserPageTitle={`${name} - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={props.spaceGroups}
        activeSpaceCuid={space.cuid}
        contentWidth={beside ? 'wide' : 'readable'}
      >
        <WithProgram community={community} beside={beside}>
          {(bar) => (
            <>
              <ResourceDetails
                communitySlug={community.slug}
                resource={resource}
                shareUrl={route(RESOURCE_URL, { communitySlug: community.slug, spaceSlug: space.slug, resourceSlug: resource.slug })}
                onCaptureAgain={props.permissions.canCapture ? captureAgain : undefined}
                captureStarting={captureStarting}
                program={
                  bar ??
                  (!beside && props.inProgram && (
                    <InProgramLine
                      inProgram={props.inProgram}
                      href={route(RESOURCE_URL, {
                        communitySlug: community.slug,
                        spaceSlug: space.slug,
                        resourceSlug: resource.slug,
                        program: props.inProgram.slug,
                      })}
                    />
                  ))
                }
              />

              {props.permissions.canUpdate && (
                <ResourceChangesForm
                  // A new type from the capture or from another member resets the form
                  key={`${resource.type}-${resource.level}`}
                  communityCuid={community.cuid}
                  spaceCuid={space.cuid}
                  resource={resource}
                  onSaved={() => router.reload({ only: ['resource'] })}
                />
              )}

              {props.permissions.canDelete && (
                <div className="mt-4 flex justify-end">
                  <Button variant="ghost" size="sm" wraps onClick={() => setConfirmingDeletion(true)}>
                    <FaTrash aria-hidden="true" />
                    Delete the resource
                  </Button>
                </div>
              )}

              <CapturedArticle article={props.article} excerpt={resource.resource.excerpt} />

              {beside && <StepEnd community={community} spaceGroups={props.spaceGroups} beside={beside} />}

              {/* The comments start with a line: the buttons above keep their room */}
              <div className="mt-6">
                <CommentSection
                  community={community}
                  subject={{ communityCuid: community.cuid, spaceCuid: space.cuid, resourceCuid: resource.cuid }}
                  initialComments={props.comments}
                  initialPagination={props.commentsPagination}
                  currentUserCuid={page.props.auth.user?.cuid ?? null}
                  canComment={props.permissions.canComment}
                  readers={readersOf(community, space)}
                  canModerate={props.permissions.canModerate}
                />
              </div>
            </>
          )}
        </WithProgram>
      </CommunityShell>

      {/* Outside CommunityShell, which gives the rules to its content only */}
      <ModerationRulesProvider community={community}>
        <DeleteContentDialog
          open={confirmingDeletion}
          onClose={() => setConfirmingDeletion(false)}
          title="Delete this resource?"
          description="Its comments, its reactions and the copy of the page are deleted too. This cannot be undone."
          authorName={toldCurator}
          busy={deleting}
          onDelete={deleteResource}
        />
      </ModerationRulesProvider>
    </AppLayout>
  );
}
