import type { FormEventHandler } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { FaLock } from 'react-icons/fa';
import type { EndedOwnershipOffer, OwnershipOffer } from '@knowii/common';
import { COMMUNITY_ROLE_LABELS, formatEventStart, knowiiApiClient, useAppData } from '@knowii/common';
import ActionSection from '@/Components/ActionSection';
import type { ComboboxOption } from '@/Components/ui';
import {
  Button,
  Callout,
  Combobox,
  cn,
  comboboxOptionMatches,
  Dialog,
  focusTargetClasses,
  InputError,
  PasswordInput,
  Spinner,
  TextInput,
  sentence,
  LoadError,
  useAccountTimeZone,
} from '@/Components/ui';
import { endedQuestion, OWNER_SECTION_ID, QUESTION_OVER, roleAfterTheYes } from '@/Components/Communities/ownership-words';
import { wordsBesideFields } from '@/refusal-words';
import { useMembersToChoose } from './use-members-to-choose';

interface Props {
  communityCuid: string;
  communityName: string;
  /**
   * Changes when the members changed: the list of members loads again
   */
  refreshKey?: number;
  /**
   * The question to a member that is still open, or null
   */
  offer: OwnershipOffer | null;
  /**
   * How the last question ended, when it was a no or had no answer
   */
  ended?: EndedOwnershipOffer | null;
  /**
   * The owner asked, took the question back, or heard that it is over: the page reads it again, with the rights of the person
   */
  onChanged: () => void;
  /**
   * The owner has two-factor authentication: the dialog asks for a code of the authenticator app or a recovery code too
   */
  twoFactor?: boolean;
  /**
   * The instance has plans (#1910): the team can be full on the day of the yes, and an owner who asked a plain member then becomes a member
   */
  hasPlans?: boolean;
}

const NO_MEMBER_NOW = 'This person is not a member any more. Choose another new owner.';

const TEAM_FULL_NOW = 'The team has no free place now. Read what you can become, then press "Send the question" again.';

/**
 * The owner gives the community to one of its members, who says yes first (#1339, #1910, ADR 0035). Before the password, the dialog says
 * what both people become after a yes: the owner stays as an admin, or as a member when the team has no place for them. They confirm with
 * their password, and with a code of their authenticator app or a recovery code when two-factor authentication is on: after the yes, they
 * cannot take the community back by themselves. While a question is open, the section shows it in the place of the button.
 */
export default function TransferOwnershipForm({
  communityCuid,
  communityName,
  refreshKey = 0,
  offer,
  ended = null,
  onChanged,
  twoFactor = false,
  hasPlans = false,
}: Props) {
  const { showToast } = useAppData();
  const zone = useAccountTimeZone();

  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');
  const {
    people,
    hasFailed,
    isRetry,
    retry,
    isSearching,
    searchError,
    isFound,
    forget,
    reset: resetPeople,
  } = useMembersToChoose({ communityCuid, open, refreshKey, query });
  const [memberCuid, setMemberCuid] = useState<string | null>(null);
  // The new owner for whom the server said that the team has no place for the person, and the page did not know it
  const [refusedFor, setRefusedFor] = useState<string | null>(null);
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const passwordRef = useRef<HTMLInputElement | null>(null);

  // The members are there: the focus goes to the first field (the dialog holds it while the list loads)
  const hasPeople = people !== null && people.length > 0;
  useEffect(() => {
    if (open && hasPeople) {
      document.getElementById('transfer-ownership-member')?.focus();
    }
  }, [open, hasPeople]);

  // A person who left meanwhile is not in the list any more
  const newOwner = people?.find((member) => member.cuid === memberCuid) ?? null;
  // An admin or a moderator leaves their place in the team to the owner before
  const canBecomeMember = newOwner !== null && ((hasPlans && newOwner.role === 'member') || refusedFor === newOwner.cuid);

  // Something wrong in a field: the focus goes to it. The fields do not change while the form is sent, and they are not disabled: a
  // disabled field loses the focus, and Enter in a field sends the form
  const newOwnerError = errors['member']?.[0];
  const passwordError = errors['password']?.[0];
  const codeError = errors['code']?.[0];
  // The server asks for the code of an owner with two-factor authentication, also when the page did not know it
  const asksCode = twoFactor || codeError !== undefined;
  const codeRef = useRef<HTMLInputElement | null>(null);
  useEffect(() => {
    if (busy) {
      return;
    }
    if (newOwnerError !== undefined) {
      document.getElementById('transfer-ownership-member')?.focus();
    } else if (passwordError !== undefined) {
      passwordRef.current?.focus();
    } else if (codeError !== undefined) {
      codeRef.current?.focus();
    }
  }, [busy, newOwnerError, passwordError, codeError]);

  const options = useMemo<ComboboxOption<string>[]>(
    () =>
      (people ?? []).map((member) => ({
        value: member.cuid,
        label: member.name,
        description: `@${member.username} · ${COMMUNITY_ROLE_LABELS[member.role]}`,
        keywords: [member.username, `@${member.username}`],
      })),
    [people],
  );

  const filter = useCallback(
    (option: ComboboxOption<string>, words: string) => comboboxOptionMatches(option, words) || isFound(option.value, words),
    [isFound],
  );

  const close = () => {
    if (!busy) {
      setOpen(false);
    }
  };

  const reset = () => {
    setPassword('');
    setCode('');
    setErrors({});
    setMemberCuid(null);
    setRefusedFor(null);
    setQuery('');
    resetPeople();
  };

  const ask: FormEventHandler = async (event) => {
    event.preventDefault();
    if (busy) {
      return;
    }
    if (newOwner === null) {
      setErrors({ member: ['Choose the new owner.'] });
      return;
    }
    setBusy(true);
    setErrors({});
    const result = await knowiiApiClient.communities.askNewOwner(communityCuid, {
      member: newOwner.cuid,
      password,
      ...(asksCode ? { code } : {}),
      // Only what the person read
      ...(canBecomeMember ? { accept_member_role: true } : {}),
    });
    setBusy(false);
    if (!result.ok) {
      if (result.status === 404) {
        forget(newOwner.cuid);
        setErrors({ member: [NO_MEMBER_NOW] });
        return;
      }
      // Every refusal of this kind is about the new owner, except the number of the questions of a day
      if (result.status === 422 && result.errors['questions'] === undefined) {
        setErrors({ member: [result.message] });
        return;
      }
      // Another tab asked already, or the community has another owner: the page shows it
      if (result.status === 409) {
        showToast({ severity: 'error', summary: result.message });
        setOpen(false);
        onChanged();
        return;
      }
      setErrors(result.errors);
      if (result.errors['accept_member_role']?.length) {
        setRefusedFor(newOwner.cuid);
      }
      const beside = wordsBesideFields(result, (field) => ['member', 'password', 'code', 'accept_member_role'].includes(field));
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    showToast({ severity: 'success', summary: sentence`You asked ${newOwner.name}` });
    setOpen(false);
    onChanged();
  };

  const [isEnding, setIsEnding] = useState(false);
  const [endError, setEndError] = useState<string | null>(null);
  const takeBack = async (question: string) => {
    setIsEnding(true);
    setEndError(null);
    const result = await knowiiApiClient.communities.endOwnershipOffer(communityCuid, question);
    setIsEnding(false);
    if (!result.ok && result.status !== 409) {
      setEndError(result.message);
      return;
    }
    showToast(result.ok ? { severity: 'success', summary: 'You took the question back' } : { severity: 'info', summary: QUESTION_OVER });
    onChanged();
  };

  // The button that had the focus is gone, without a dialog: the place that held it gets it
  const content = useRef<HTMLDivElement>(null);
  const hadOffer = useRef(offer !== null);
  useEffect(() => {
    const isAnotherContent = hadOffer.current !== (offer !== null);
    hadOffer.current = offer !== null;
    if (isAnotherContent && document.activeElement === document.body) {
      content.current?.focus();
    }
  }, [offer]);

  const loading = people === null;
  const memberError = newOwnerError ?? searchError;

  return (
    <ActionSection
      title={<span id={OWNER_SECTION_ID}>Transfer the ownership</span>}
      description="Give this community to one of its members."
    >
      {/* The button that opened the dialog leaves with the question: this place then gets the focus */}
      <div ref={content} data-focus-place tabIndex={-1} className={cn('max-w-xl text-sm wrap-anywhere', focusTargetClasses)}>
        {offer === null ? (
          <>
            {ended !== null && <p className="mb-2 font-medium">{endedQuestion(ended)} You can ask again.</p>}
            <p className="text-muted">
              You ask a member, who reads the question on the home of the community and in an email. Nothing changes before this person says
              yes. The new owner can change the details of the community, choose its admins and delete it. You stay in the community. Only
              the new owner can give it back to you.
            </p>
          </>
        ) : (
          <>
            <p>
              {sentence`You asked ${offer.member.name} (@${offer.member.username}) to become the owner.`} The question ends on{' '}
              {formatEventStart(offer.ends_at, zone)}. Nothing changes before a yes.
            </p>
            <p className="mt-2">After a yes, you become {roleAfterTheYes(offer.accept_member_role)}.</p>
          </>
        )}
        <div className="mt-5 flex flex-col items-start gap-2">
          {/* Two buttons, not one that changes its words: a second press never takes the question back */}
          {offer === null ? (
            <Button key="ask" variant="secondary" onClick={() => setOpen(true)}>
              Ask a member
            </Button>
          ) : (
            <Button key="end" variant="secondary" loading={isEnding} onClick={() => void takeBack(offer.cuid)}>
              Take the question back
            </Button>
          )}
          <InputError message={endError ?? undefined} />
        </div>
      </div>

      <Dialog
        open={open}
        onClose={close}
        onAfterClose={reset}
        title={sentence`Ask a member to become the owner of ${communityName}`}
        footer={
          <>
            <Button variant="secondary" onClick={close} disabled={busy}>
              Cancel
            </Button>
            {hasPeople && (
              <Button type="submit" form="transfer-ownership-form" loading={busy}>
                Send the question
              </Button>
            )}
          </>
        }
      >
        {loading && (hasFailed || isRetry) && (
          <LoadError
            message="The members of the community did not load."
            retrying={!hasFailed}
            onRetry={retry}
            // With a member, the first field takes the focus
            focusAfterLoad={() => document.getElementById('transfer-ownership-none')}
          />
        )}

        {loading && !hasFailed && !isRetry && (
          <div className="flex justify-center py-6">
            <Spinner size="lg" label="Loading the members" />
          </div>
        )}

        {!loading && !hasPeople && (
          <p id="transfer-ownership-none" tabIndex={-1} className="text-sm" role="status">
            You are the only person in this community. Invite somebody first: only a member can become the owner.
          </p>
        )}

        {!loading && hasPeople && (
          <form id="transfer-ownership-form" onSubmit={(event) => void ask(event)} noValidate className="flex flex-col gap-4">
            <div>
              <label id="transfer-ownership-member-label" htmlFor="transfer-ownership-member" className="mb-1 block text-sm">
                New owner (a member of the community)
              </label>
              <Combobox<string>
                id="transfer-ownership-member"
                aria-labelledby="transfer-ownership-member-label"
                options={options}
                value={newOwner?.cuid ?? null}
                onChange={(value) => {
                  if (!busy) {
                    setMemberCuid(value);
                    setErrors((current) => ({ ...current, member: [], accept_member_role: [] }));
                  }
                }}
                onSearch={setQuery}
                filter={filter}
                placeholder="Search by name or username"
                noResultsText={isSearching ? 'Searching…' : (searchError ?? 'No member has this name or username')}
                invalid={memberError !== undefined}
                aria-describedby={
                  [memberError && 'transfer-ownership-member-error', newOwner && 'transfer-ownership-result'].filter(Boolean).join(' ') ||
                  undefined
                }
              />
              <InputError id="transfer-ownership-member-error" className="mt-2" message={memberError} />
              {/* Stays in the page: a screen reader reads what the choice does */}
              <div role="status">
                {newOwner !== null && (
                  <Callout id="transfer-ownership-result" tone={canBecomeMember ? 'warning' : 'neutral'} className="mt-3">
                    {/* The username too: two members can have one name, and only the new owner can give the community back */}
                    <p>{sentence`After a yes, ${newOwner.name} (@${newOwner.username}) is the owner of ${communityName}.`}</p>
                    <p className="mt-1">
                      You become {roleAfterTheYes(canBecomeMember)}.{canBecomeMember && ' A member cannot manage this community.'}
                    </p>
                  </Callout>
                )}
              </div>
              <InputError className="mt-2" message={errors['accept_member_role']?.[0] ? TEAM_FULL_NOW : undefined} />
            </div>
            <div>
              <label htmlFor="transfer-ownership-password" className="text-sm">
                Your password, to confirm
              </label>
              <PasswordInput
                id="transfer-ownership-password"
                className="mt-1"
                icon={<FaLock />}
                ref={passwordRef}
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                required
                autoComplete="current-password"
                invalid={!!errors['password']?.length}
                readOnly={busy}
                aria-describedby={errors['password']?.[0] ? 'transfer-ownership-password-error' : undefined}
              />
              <InputError id="transfer-ownership-password-error" className="mt-2" message={errors['password']?.[0]} />
            </div>
            {asksCode && (
              <div>
                <label htmlFor="transfer-ownership-code" className="text-sm">
                  The code of your authenticator app or a recovery code
                </label>
                <TextInput
                  id="transfer-ownership-code"
                  className="mt-1"
                  ref={codeRef}
                  value={code}
                  onChange={(event) => setCode(event.target.value)}
                  required
                  inputMode="text"
                  autoComplete="one-time-code"
                  invalid={!!errors['code']?.length}
                  readOnly={busy}
                  aria-describedby={errors['code']?.[0] ? 'transfer-ownership-code-error' : undefined}
                />
                <InputError id="transfer-ownership-code-error" className="mt-2" message={errors['code']?.[0]} />
              </div>
            )}
          </form>
        )}
      </Dialog>
    </ActionSection>
  );
}
