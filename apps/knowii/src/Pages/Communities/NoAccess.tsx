import { useEffect } from 'react';
import { Link } from '@inertiajs/react';
import type { JoinableCommunity, NoAccessPageProps } from '@knowii/common';
import { COMMUNITY_URL, DASHBOARD_URL } from '@knowii/common';
import { FaLock, FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { JoinCommunity } from '@/Components/Communities/JoinCommunity';
import {
  NO_ACCESS_BY_INVITATION,
  NO_ACCESS_GENERAL_REASON,
  NO_ACCESS_HOME_LINK,
  NO_ACCESS_PUBLIC_PAGE_LINK,
  NO_ACCESS_TITLE,
  noAccessReason,
  openCommunityReason,
  PROGRAM_LINK_CLOSED_REASON,
  PROGRAM_LINK_REASON,
  programLinkTitle,
} from '@/Components/Communities/no-access-texts';
import type { BreadcrumbItem } from '@/Components/ui';
import { focusInView, LinkButton, NoAccessPanel } from '@/Components/ui';
import { pageTitle } from '@/page-title';

// The link and the button of the next step: 44 px high on a phone (WCAG 2.5.8, like the other links outside running text)
const NEXT_STEP_TARGET = 'touch-target';

// Nobody can join now (#1910): no free place, or a pause of the joins
const isClosed = (community: JoinableCommunity): boolean => community.is_full === true || community.joins_paused_until !== undefined;

/**
 * The page without access (#1561): a signed-in person who is not a member opens a page of a community that is for its
 * members. The answer stays a 403. The server sends the community (its public shape) only when this person may see its
 * public page: then the page names it and offers the next step ("Join" for an open community, a link to its public page
 * for a community by invitation). Else it names nothing of the community, and leads to the communities of the person.
 *
 * A public and open community has a door at each page for its members (#1910): the page names it and offers "Join". A link to a program of
 * an open community is a way in too (#1883): the page says where the link leads.
 */
export default function NoAccessPage(props: NoAccessPageProps) {
  switch (props.kind) {
    case 'program':
      return <ProgramLink community={props.community} />;
    case 'open':
      return <OpenDoor community={props.community} />;
    default:
      return <NoAccess {...props} />;
  }
}

/**
 * The door of a public and open community (#1910). The server says only what "Join" needs, the same for each address. So the name at
 * the top is not a link: the page does not know whether this person can read anything of the community yet.
 */
function OpenDoor({ community }: { community: JoinableCommunity }) {
  return (
    <AppLayout
      browserPageTitle={NO_ACCESS_TITLE}
      breadcrumbItems={[{ label: community.name }, { label: NO_ACCESS_TITLE }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <NoAccessPanel
        icon={<FaLock />}
        title={NO_ACCESS_TITLE}
        reason={openCommunityReason(community.name, isClosed(community))}
        className="mx-auto mt-6 max-w-3xl"
      >
        {/* The server chooses the page after the join: this one, when it is in a space that the new member reads, else the first page of the community */}
        <div className="max-w-full [&_button]:min-h-11 md:[&_button]:min-h-0">
          <JoinCommunity community={community} />
        </div>
        <Link href={route(DASHBOARD_URL)} className="simple-link touch-target">
          {NO_ACCESS_HOME_LINK}
        </Link>
      </NoAccessPanel>
    </AppLayout>
  );
}

/**
 * The way in of a link to a program (#1883). The server read no program: the page is the same for a draft and for an address of
 * nothing. The name at the top is not a link: without a public page, the community has no page for this person yet.
 */
function ProgramLink({ community }: { community: JoinableCommunity }) {
  const title = programLinkTitle(community.name);
  useEffect(() => {
    const heading = pageTitle();
    if (heading) {
      focusInView(heading);
    }
  }, []);

  return (
    <AppLayout
      browserPageTitle={title}
      breadcrumbItems={[{ label: community.name }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <NoAccessPanel
        icon={<FaRoute />}
        title={title}
        reason={isClosed(community) ? PROGRAM_LINK_CLOSED_REASON : PROGRAM_LINK_REASON}
        className="mx-auto max-w-3xl sm:mt-6"
      >
        <div className="max-w-full max-sm:w-full [&_button]:min-h-11">
          <JoinCommunity community={community} fromProgramLink />
        </div>
        <Link href={route(DASHBOARD_URL)} className="simple-link touch-target">
          {NO_ACCESS_HOME_LINK}
        </Link>
      </NoAccessPanel>
    </AppLayout>
  );
}

function NoAccess({ kind, community }: Exclude<NoAccessPageProps, { kind: 'open' | 'program' }>) {
  const breadcrumbItems: BreadcrumbItem[] = community
    ? [
        {
          label: community.name,
          href: route(COMMUNITY_URL, { communitySlug: community.slug }),
        },
        { label: NO_ACCESS_TITLE },
      ]
    : [{ label: NO_ACCESS_TITLE }];

  return (
    <AppLayout
      browserPageTitle={NO_ACCESS_TITLE}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <NoAccessPanel
        icon={<FaLock />}
        title={NO_ACCESS_TITLE}
        reason={community ? noAccessReason(kind, community.name) : NO_ACCESS_GENERAL_REASON}
        className="mx-auto mt-6 max-w-3xl"
      >
        {community && community.join_policy === 'open' && (
          // The join reloads the same address: the server then answers the content of the page (#1486)
          <div className="[&_button]:min-h-11 md:[&_button]:min-h-0">
            <JoinCommunity community={community} />
          </div>
        )}
        {community && community.join_policy !== 'open' && (
          <>
            <p className="text-base">{NO_ACCESS_BY_INVITATION}</p>
            <LinkButton href={route(COMMUNITY_URL, { communitySlug: community.slug })} variant="secondary" className={NEXT_STEP_TARGET}>
              {NO_ACCESS_PUBLIC_PAGE_LINK}
            </LinkButton>
          </>
        )}
        {!community && (
          <LinkButton href={route(DASHBOARD_URL)} variant="secondary" className={NEXT_STEP_TARGET}>
            {NO_ACCESS_HOME_LINK}
          </LinkButton>
        )}
      </NoAccessPanel>
    </AppLayout>
  );
}
