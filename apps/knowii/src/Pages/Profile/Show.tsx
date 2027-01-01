import AppLayout from '@/Layouts/AppLayout';
import type {
  AccountDeletionState,
  AccountEntitlements,
  ActionProofState,
  ConnectedAccount,
  OwnedCommunity,
  Paginated,
  Session,
  UserRecording,
} from '@knowii/common';
import { API_TOKENS_URL, useTypedPage } from '@knowii/common';
import UpdateProfileInformationForm from '@/Pages/Profile/Partials/UpdateProfileInformationForm';
import UpdateAvatarForm from '@/Pages/Profile/Partials/UpdateAvatarForm';
import OnlineStatusForm from '@/Pages/Profile/Partials/OnlineStatusForm';
import MemberListForm from '@/Pages/Profile/Partials/MemberListForm';
import UpdatePasswordForm from '@/Pages/Profile/Partials/UpdatePasswordForm';
import TwoFactorAuthenticationForm from '@/Pages/Profile/Partials/TwoFactorAuthenticationForm';
import LogoutOtherBrowserSessionsForm from '@/Pages/Profile/Partials/LogoutOtherBrowserSessionsForm';
import DeleteUserForm from '@/Pages/Profile/Partials/DeleteUserForm';
import ConnectedAccountsForm from '@/Pages/Profile/Partials/ConnectedAccountsForm';
import EntitlementsCard from '@/Pages/Profile/Partials/EntitlementsCard';
import RecordingsList from '@/Pages/Profile/Partials/RecordingsList';
import { RECORDINGS_ANCHOR } from '@/Components/Notifications/notification-link';
import ActionProofNotice from '@/Components/ActionProofNotice';
import ActionSection from '@/Components/ActionSection';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { Divider, LinkButton, PageHeading } from '@/Components/ui';
import { AccountTabs } from '@/Pages/Profile/Partials/AccountTabs';
import { opensMemberPages } from '@/member-account';
import { PAGE_NAMES } from '@/page-names';
import { FaGear } from 'react-icons/fa6';
import { useRoute } from 'ziggy-js';

interface Props {
  confirmsTwoFactorAuthentication: boolean;
  sessions: Session[];
  // Only when the instance has an OpenID Connect provider (#1385)
  connectedAccounts?: ConnectedAccount[];
  hasPassword?: boolean;
  // Whether the account has a password, with or without a provider: the profile form asks for it with a change of the
  // email address (#1706)
  accountHasPassword?: boolean;
  // Only when the instance reads entitlements and the member connected the provider account (#1386)
  entitlements?: AccountEntitlements;
  // Which proof the deletion of the account needs, and the result of a new sign-in (#1521)
  accountDeletion?: AccountDeletionState;
  // The shared communities that go with the account (#1910)
  ownedCommunities?: OwnedCommunity[];
  // Only for a person who said yes to a recording (#1941): the first page
  recordings?: Paginated<UserRecording>;
  // Only for a person who is in a replay (#1941): the question before the account goes
  ownReplays?: UserRecording[];
  // Their requests about a replay without an answer: they go with the account (#1941)
  openReplayRequests?: number;
  // The proof that the sensitive actions of the page ask for (ADR 0078)
  actionProof?: ActionProofState;
}

export default function UserProfile(props: Props) {
  const page = useTypedPage();
  const route = useRoute();
  // The API of the account answers after the check of the address (#1580)
  const isMember = opensMemberPages(page.props);

  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={PAGE_NAMES.account}
      breadcrumbItems={[{ label: PAGE_NAMES.account, icon: <FaGear /> }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <PageHeading className="mb-3">{PAGE_NAMES.account}</PageHeading>
      <AccountTabs />
      <ActionProofNotice proof={props.actionProof} />
      {isMember && page.props.auth.user && (
        <>
          <UpdateAvatarForm name={page.props.auth.user.name} avatarUrl={page.props.auth.user.avatar_url} />
          <Divider className="my-10" />
        </>
      )}

      {page.props.jetstream.canUpdateProfileInformation && page.props.auth.user && (
        <UpdateProfileInformationForm user={page.props.auth.user} hasPassword={props.accountHasPassword} proof={props.actionProof} />
      )}
      <Divider className="my-10" />

      {isMember && page.props.auth.user && (
        <>
          <OnlineStatusForm showOnlineStatus={page.props.auth.user.show_online_status !== false} />
          <Divider className="my-10" />
          <MemberListForm showInMemberList={page.props.auth.user.show_in_member_list !== false} />
          <Divider className="my-10" />
        </>
      )}

      {isMember && props.recordings !== undefined && (
        <>
          <div id={RECORDINGS_ANCHOR} tabIndex={-1} className="scroll-mt-24 focus:outline-none">
            <RecordingsList first={props.recordings} />
          </div>
          <Divider className="my-10" />
        </>
      )}

      {page.props.jetstream.canUpdatePassword && (
        <UpdatePasswordForm asksNewOwner={(props.ownedCommunities ?? []).some(({ asked }) => asked !== null)} />
      )}
      <Divider className="my-10" />

      {page.props.jetstream.canManageTwoFactorAuthentication && (
        <>
          <TwoFactorAuthenticationForm requiresConfirmation={props.confirmsTwoFactorAuthentication} />
          <Divider className="my-10" />
        </>
      )}

      {props.connectedAccounts !== undefined && (
        <>
          <ConnectedAccountsForm accounts={props.connectedAccounts} hasPassword={props.hasPassword ?? true} proof={props.actionProof} />
          <Divider className="my-10" />
        </>
      )}

      {props.entitlements !== undefined && (
        <>
          <EntitlementsCard entitlements={props.entitlements} />
          <Divider className="my-10" />
        </>
      )}

      <LogoutOtherBrowserSessionsForm sessions={props.sessions} proof={props.actionProof} />
      <Divider className="my-10" />

      {page.props.jetstream.hasAccountDeletionFeatures && (
        <DeleteUserForm
          deletion={props.accountDeletion}
          communities={props.ownedCommunities}
          replays={props.ownReplays}
          openRequests={props.openReplayRequests}
        />
      )}

      {/* For the few people who write scripts: the last part, and not in the menu (#1580) */}
      {page.props.jetstream.hasApiFeatures && isMember && (
        <>
          <Divider className="my-10" />
          <ActionSection title={PAGE_NAMES.apiTokens} description="For scripts and other tools that work with your account.">
            <LinkButton href={route(API_TOKENS_URL)} variant="secondary" wraps className="touch-target">
              See your API tokens
            </LinkButton>
          </ActionSection>
        </>
      )}
    </AppLayout>
  );
}
