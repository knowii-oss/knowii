import { useRoute } from 'ziggy-js';
import type { FormEventHandler, ReactNode } from 'react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import type { AccountDeletionState, OwnedCommunity, ReplaysOfAccount, UserRecording } from '@knowii/common';
import { DELETE_USER_URL, OIDC_CONFIRM_DELETION_URL, formatFullDateTime, removeWhatIsKeptOfAccount, useTypedPage } from '@knowii/common';
import { FaLock } from 'react-icons/fa';
import ActionSection from '@/Components/ActionSection';
import {
  Button,
  CANNOT_BE_UNDONE,
  Checkbox,
  Dialog,
  InputError,
  letThePageGo,
  PasswordInput,
  TextInput,
  useAccountTimeZone,
  useFocusOnRefusal,
} from '@/Components/ui';
import { inWords } from '@/visit-action';
import { hasOtherMembers, OwnedCommunitiesNotice, peopleOf } from './OwnedCommunitiesNotice';
import { openRequestsInWords, OwnReplaysNotice, ReplaysQuestion } from './ReplaysQuestion';

interface DeleteUserFormData {
  password: string;
  // Also delete the posts, comments and messages of the member (#1344, ADR 0043)
  delete_content: boolean;
  // What happens with the replays that show the member (#1941, ADR 0104). Empty: no answer yet
  replays: ReplaysOfAccount | '';
  // The code of two-factor authentication, for an account without a password (#1521)
  code: string;
}

interface Props {
  /**
   * Which proof the deletion needs (#1521, ADR 0052). Without it, the password.
   */
  deletion?: AccountDeletionState | undefined;
  /**
   * The shared communities that go with the account (#1910)
   */
  communities?: OwnedCommunity[] | undefined;
  /**
   * The replays that show the person (#1941)
   */
  replays?: UserRecording[] | undefined;
  /**
   * How many times they told a host that they did not agree, and have no answer yet (#1941)
   */
  openRequests?: number | undefined;
}

/**
 * The deletion of the account (#1261, #1344). The proof of the intent (#1521, ADR 0052):
 *
 * - an account with a password enters it;
 * - an account without a password confirms with a new sign-in at the provider of the site: "Confirm with <label>" goes
 *   to the provider and comes back here, the dialog opens again with the result, and the final button deletes the
 *   account until the time that it shows (with the code when two-factor authentication is on);
 * - an account without a password and without a way to make the proof gets the text that names the contact address.
 *
 * The contact address is the one of the instance (#1653, the shared prop `instance`). Without one, the texts say "the
 * operator of this site", the words of AccountDeletion::UNAVAILABLE_MESSAGE (back-end).
 *
 * The shared communities of the person go with the account (#1910): the section and the dialog name each one with its number of members, and
 * the form sends the ones that it names. When another one came since, nothing is deleted: the answer brings the list of now.
 *
 * A person who is in a replay says what happens with it (#1941): the same way, the form sends the replays that it names.
 *
 * The choice of the box and this answer go with the round trip to the provider and come back.
 */
export default function DeleteUserForm({ deletion, communities = [], replays = [], openRequests = 0 }: Props) {
  const route = useRoute();
  const page = useTypedPage();
  const account = page.props.auth.user;
  // Whom to write to: the contact address of the instance, or the operator when the instance gives no address
  const contact = page.props.instance?.contactEmail || 'the operator of this site';
  const zone = useAccountTimeZone();

  const requestsInWords = openRequestsInWords(openRequests);

  const proof = deletion?.proof ?? 'password';
  const label = deletion?.label ?? 'your sign-in account';
  const confirmedUntil = deletion?.confirmed_until ?? null;
  // The member just came back from the provider: the dialog opens again with the result
  const returned = proof === 'sign_in' && (deletion?.status != null || deletion?.error != null);

  // Open from the start after the return from the provider: the result is in the dialog, and the focus goes into it
  const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(returned);
  const [startingProof, setStartingProof] = useState(false);

  const form = useForm<DeleteUserFormData>({
    password: '',
    delete_content: deletion?.delete_content ?? false,
    replays: deletion?.replays ?? '',
    code: '',
  });

  // Which replays the answer is about: another one since then is a new question. After the return from the provider the server asked that
  const [answeredFor, setAnsweredFor] = useState(() => replays.map(({ event }) => event));
  const answer = replays.every(({ event }) => answeredFor.includes(event)) ? form.data.replays : '';

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });
  const openButtonRef = useRef<HTMLButtonElement | null>(null);

  const confirmUserDeletion = () => {
    setConfirmingUserDeletion(true);
    // The page can be older than a new community, a new member, a yes, a replay or a request. By name: no question about the words of the profile form
    router.reload({
      only: ['ownedCommunities', 'ownReplays', 'openReplayRequests'],
      onHttpException: () => false,
      onNetworkError: () => false,
    });
  };

  // The answer of a deletion that worked is a full load of the home page of the site, and `onSuccess` does not run then
  const isDeleting = useRef(false);
  const accountCuid = account?.cuid;
  useEffect(
    () =>
      router.on('location', () => {
        if (!isDeleting.current) {
          return;
        }
        // The words of the profile form go with the account: no question of the browser holds the page (#1580)
        letThePageGo();
        // The texts that the account did not send leave the browser too (#1622)
        if (accountCuid) {
          removeWhatIsKeptOfAccount(accountCuid);
        }
      }),
    [accountCuid],
  );

  const deleteUser: FormEventHandler = (e) => {
    e.preventDefault();
    isDeleting.current = true;

    form.transform((data) => ({
      password: data.password,
      delete_content: data.delete_content,
      code: data.code,
      communities: communities.map(({ cuid }) => cuid),
      ...(replays.length === 0 ? {} : { replays: answer, replay_events: replays.map(({ event }) => event) }),
    }));
    form.delete(route(DELETE_USER_URL), {
      ...inWords('delete your account', { leavesThePage: true }),
      preserveScroll: true,
      onError: (refusal) => {
        // The list is another one now: the person reads it and answers again
        if (refusal['replays'] !== undefined) {
          form.setData('replays', '');
        }
        refused();
      },
      onFinish: () => {
        isDeleting.current = false;
        form.reset('password', 'code');
      },
    });
  };

  // The server answers with the address of the provider, as a full page visit (#1521)
  const startProof = () => {
    router.post(
      route(OIDC_CONFIRM_DELETION_URL),
      {
        delete_content: form.data.delete_content,
        ...(answer === '' ? {} : { replays: answer, replay_events: replays.map(({ event }) => event) }),
      },
      {
        ...inWords('start the new sign-in'),
        // Busy once the request goes: the question about the words of the profile form can stop it before that (#1580)
        onStart: () => setStartingProof(true),
        onFinish: () => setStartingProof(false),
      },
    );
  };

  const closeModal = () => {
    setConfirmingUserDeletion(false);
    form.reset('password', 'code');
    // A dialog that opened by itself (after the return from the provider) has no trigger: the focus goes to the button
    // that opens it, once the dialog is gone
    window.setTimeout(() => {
      const active = document.activeElement;
      if (active === null || active === document.body) {
        openButtonRef.current?.focus();
      }
    }, 300);
  };

  const contentBox = (
    <div className="mt-4">
      <label className="flex cursor-pointer items-start gap-3 text-sm">
        <Checkbox
          name="delete_content"
          checked={form.data.delete_content}
          onChange={(e) => form.setData('delete_content', e.target.checked)}
          aria-invalid={!!form.errors.delete_content || undefined}
          aria-describedby={form.errors.delete_content ? 'delete-user-content-help delete-user-content-error' : 'delete-user-content-help'}
        />
        <span className="pt-0.5">Also delete my posts, comments and messages</span>
      </label>
      {/* What the box keeps (#1603): words approved by the owner */}
      <p id="delete-user-content-help" className="mt-1 pl-9 text-sm text-muted">
        {
          'Your resources, pages and lessons stay, under the name "Deleted member". A post or a comment that has replies stays as an empty marker.'
        }
      </p>
      <InputError id="delete-user-content-error" className="mt-2" message={form.errors.delete_content} />
    </div>
  );

  // The communities that go, what stays, then what nobody can undo: the description of the dialog
  const whatStays = `Your posts, comments, resources and messages in the communities of other people stay there under the name "Deleted member". Delete what you want removed before you delete your account, or tick the box below. Afterwards, write to ${contact} to have content removed. ${CANNOT_BE_UNDONE}`;

  // The reason of a refusal: from the provider round trip, or from the deletion itself
  const errors: Partial<Record<string, string>> = form.errors;
  const signInError = deletion?.error ?? errors['sign_in'] ?? null;
  // Another community goes with the account by now: the description names it
  const communitiesError = <InputError className="mb-4" message={errors['communities']} />;

  // The code of two-factor authentication, when it is on: for every account, as on the API
  const codeField = deletion?.two_factor ? (
    <div className="mt-4">
      <label htmlFor="delete-user-code" className="text-sm">
        Enter the code of your authenticator app or a recovery code.
      </label>
      <TextInput
        id="delete-user-code"
        className="mt-2"
        value={form.data.code}
        onChange={(e) => form.setData('code', e.target.value)}
        required
        inputMode="text"
        autoComplete="one-time-code"
        invalid={!!form.errors.code}
        aria-describedby={form.errors.code ? 'delete-user-code-error' : undefined}
      />
      <InputError id="delete-user-code-error" className="mt-2" message={form.errors.code} />
    </div>
  ) : null;

  // The names of the communities can be above the screen when the person is at the button: it says it too
  const finalWords =
    communities.length === 0
      ? 'Delete my account'
      : `Delete my account and ${communities.length === 1 ? 'this community' : `${communities.length} communities`}`;

  let body: ReactNode;
  let finalButton: ReactNode;
  if (proof === 'password') {
    body = (
      <>
        {communitiesError}
        <label htmlFor="delete-user-password" className="text-sm">
          Enter your password to confirm.
        </label>
        <div className="mt-4">
          <PasswordInput
            id="delete-user-password"
            icon={<FaLock />}
            value={form.data.password}
            onChange={(e) => form.setData('password', e.target.value)}
            required
            autoComplete="current-password"
            invalid={!!form.errors.password}
            aria-describedby={form.errors.password ? 'delete-user-password-error' : undefined}
          />
          <InputError id="delete-user-password-error" className="mt-2" message={form.errors.password} />
        </div>
        {codeField}
      </>
    );
    finalButton = (
      <Button type="submit" form="delete-user-form" variant="danger" wraps loading={form.processing}>
        {finalWords}
      </Button>
    );
  } else if (confirmedUntil === null) {
    body = (
      <>
        {signInError && (
          <p role="alert" className="mb-4 text-sm font-medium text-danger-text">
            {signInError}
          </p>
        )}
        <p className="text-sm">
          {`Your account has no password. To confirm that it is you, sign in again with ${label}. You then come back here, and you can delete your account for a few minutes.`}
        </p>
      </>
    );
    finalButton = (
      <Button variant="danger" loading={startingProof} onClick={startProof} autoFocus>
        {`Confirm with ${label}`}
      </Button>
    );
  } else {
    body = (
      <>
        {communitiesError}
        <p role="status" className="text-sm font-medium text-success">
          {`You confirmed with ${label}. You can delete your account until ${formatFullDateTime(new Date(confirmedUntil), zone)}.`}
        </p>
        {codeField}
      </>
    );
    finalButton = (
      <Button type="submit" form="delete-user-form" variant="danger" wraps loading={form.processing} autoFocus={!deletion?.two_factor}>
        {finalWords}
      </Button>
    );
  }

  return (
    <div id="delete-account">
      <ActionSection title={'Delete Account'} description={'Permanently delete your account.'}>
        <div className="max-w-xl text-sm text-muted">
          When you delete your account, we delete your profile, your avatar, your own communities, your memberships, your reactions and your
          API tokens. The posts, comments and resources that you added to the communities of other members stay, with &quot;Deleted
          member&quot; as the author. This cannot be undone.
        </div>
        <OwnedCommunitiesNotice communities={communities} />
        <OwnReplaysNotice replays={replays} />
        {requestsInWords !== null && <p className="mt-4 max-w-xl text-sm">{requestsInWords}</p>}

        {proof === 'unavailable' ? (
          // No password and no way to make the proof (#1521): no button, the operator deletes the account
          <p className="mt-5 max-w-xl text-sm font-medium">
            {`This account has no password and no connected sign-in account, so it cannot confirm its deletion here. Write to ${contact} to have it deleted.`}
          </p>
        ) : (
          <div className="mt-5 flex items-center">
            <Button ref={openButtonRef} variant="danger" wraps onClick={confirmUserDeletion}>
              Delete my account
            </Button>
          </div>
        )}

        <Dialog
          open={confirmingUserDeletion}
          onClose={closeModal}
          // The person reads what goes before the first field: a focus on it would take the start of a long text out of view
          autoFocusClose={proof === 'password' || (confirmedUntil !== null && deletion?.two_factor === true)}
          title="Delete your account?"
          description={
            <>
              {requestsInWords !== null && <span className="mb-3 block">{requestsInWords}</span>}
              {communities.length > 0 && (
                <>
                  {`We delete ${communities.length === 1 ? 'this community' : 'these communities'} with your account${hasOtherMembers(communities) ? ', for every member' : ''}: `}
                  {communities.map((community, index) => (
                    <Fragment key={community.cuid}>
                      {index > 0 && ', '}
                      <span dir="auto" className="font-bold">
                        {community.name}
                      </span>
                      {` (${peopleOf(community)})`}
                    </Fragment>
                  ))}
                  {'. '}
                </>
              )}
              {whatStays}
            </>
          }
          footer={
            <>
              <Button variant="secondary" onClick={closeModal}>
                Cancel
              </Button>
              {finalButton}
            </>
          }
        >
          <form ref={fields} id="delete-user-form" onSubmit={deleteUser}>
            <ReplaysQuestion
              replays={replays}
              value={answer}
              onChoose={(chosen) => {
                setAnsweredFor(replays.map(({ event }) => event));
                form.setData('replays', chosen);
              }}
              error={errors['replays']}
            />
            {body}
            {contentBox}
          </form>
        </Dialog>
      </ActionSection>
    </div>
  );
}
