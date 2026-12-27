import type { Community, FreePreviewLink, LockedSpace, NavigationSpaceGroup, LockedAccess, SpaceLockScreen } from '@knowii/common';
import { COMMUNITY_URL, lockedSpaceEmoji } from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { LockScreen } from '@/Components/Spaces/LockScreen';
import type { BreadcrumbItem } from '@/Components/ui';

interface Props {
  // WARNING: aligned with LockedSpaceException.php
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  // The locked shape of the space: the reload of the navigation reads it again (CommunityShell)
  space: LockedSpace;
  lockScreen: SpaceLockScreen;
  // The free lessons of the space (#1881, ADR 0086): the reloads of the navigation read them again (CommunityShell)
  freePreviews: FreePreviewLink[];
  access: LockedAccess[];
}

// What the lock page says about the access of the member follows with the navigation
const TREE_PROPS = ['access'];

/**
 * The lock page (#1421, ADR 0082, design 6.2): the answer (403) of every page under a space that the managers show
 * locked, for a member of the community who cannot read it. The same page for the space and for any address under it.
 * No composer, no list, no count, no member, no "Join": the reader is a member already. It joins no channel of the space:
 * the community channel of `CommunityShell` reloads it, and when the access comes the server answers with the space.
 */
export default function LockedSpacePage({ community, spaceGroups, space, lockScreen, freePreviews, access }: Props) {
  const emoji = lockedSpaceEmoji(space);
  // The reload of CommunityShell sends `space` again, not `lockScreen`: the lock screen shows the space of now, and a
  // title that is the name of the space (no title written) follows a rename
  const current: SpaceLockScreen = {
    ...lockScreen,
    space,
    title: lockScreen.title === lockScreen.space.name ? space.name : lockScreen.title,
  };

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: space.name, ...(emoji !== '' ? { icon: <span aria-hidden="true">{emoji}</span> } : {}) },
  ];

  return (
    <AppLayout
      browserPageTitle={`${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={spaceGroups}
        activeSpaceCuid={space.cuid}
        contentWidth="readable"
        treeProps={TREE_PROPS}
      >
        <LockScreen
          lockScreen={current}
          access={access}
          communitySlug={community.slug}
          tryFirst={{ communityName: community.name, pages: freePreviews }}
        />
      </CommunityShell>
    </AppLayout>
  );
}
