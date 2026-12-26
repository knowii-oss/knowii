import type { Community, NavigationSpaceGroup, Space, SpaceLockScreen } from '@knowii/common';
import { COMMUNITY_URL, SPACE_TYPE_LABELS, SPACE_URL } from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { LockScreenForm } from '@/Components/Spaces/LockScreenForm';
import type { BreadcrumbItem } from '@/Components/ui';
import { PageHeading } from '@/Components/ui';

interface Props {
  // WARNING: aligned with SpaceLockScreenController::edit
  community: Community;
  // With `show_locked`: the reader manages the spaces
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  // As its writers read it: `body`, `image_upload_cuid`, `show_locked`, `updated_at`
  lockScreen: SpaceLockScreen;
  // False: the space is not for access groups, or the community is personal. The text is then a draft
  canShowLocked: boolean;
}

/**
 * The lock screen editor (#1421, ADR 0082, design 6.4): a page, because a text, an image and a list of five ways in do
 * not fit a dialog on a phone. For the people who write the lock screen; the server answers the others as every page of
 * the space does.
 */
export default function LockScreenEditorPage({ community, space, spaceGroups, lockScreen, canShowLocked }: Props) {
  const slugs = { communitySlug: community.slug, spaceSlug: space.slug };

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    {
      label: space.name,
      href: route(SPACE_URL, slugs),
      icon: <span aria-hidden="true">{space.emoji || SPACE_TYPE_LABELS[space.type].emoji}</span>,
    },
    { label: 'Lock screen' },
  ];

  return (
    <AppLayout
      browserPageTitle={`Lock screen - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups} activeSpaceCuid={space.cuid}>
        <div className="flex flex-col gap-6">
          <PageHeading>
            Lock screen of <span dir="auto">{space.name}</span>
          </PageHeading>
          <LockScreenForm community={community} space={space} lockScreen={lockScreen} canShowLocked={canShowLocked} />
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
