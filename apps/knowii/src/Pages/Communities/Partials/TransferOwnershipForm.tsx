import type { FormEventHandler } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { FaLock } from 'react-icons/fa';
import { COMMUNITY_ROLE_LABELS, knowiiApiClient, useAppData } from '@knowii/common';
import ActionSection from '@/Components/ActionSection';
import type { ComboboxOption } from '@/Components/ui';
import {
  Button,
  Callout,
  Combobox,
  comboboxOptionMatches,
  Dialog,
  InputError,
  PasswordInput,
  Spinner,
  TextInput,
  sentence,
  LoadError,
} from '@/Components/ui';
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
   * Called once the community has a new owner: the page loads its permissions again. A person who agreed to become a member cannot open
   * the settings any more
   */
  onTransferred: (isMember: boolean) => void;
  /**
   * The owner has two-factor authentication: the dialog asks for a code of the authenticator app or a recovery code too
   */
  twoFactor?: boolean;
  /**
   * The team has no free place on the plan of the community (#1910): an owner who gives it to a plain member becomes a member
   */
  isTeamFull?: boolean;
  /**
   * The server knows that the team is full and the page did not: the page reads the places again
   */
  onTeamFull?: () => void;
}

const NO_MEMBER_NOW = 'This person is not a member any more. Choose another new owner.';

const TEAM_FULL_NOW = 'The team has no free place any more. Read what you become now, then press "Transfer" again.';

/**
 * The owner gives the community to one of its members (#1339, #1910, ADR 0035). Before the password, the dialog says what both people
 * become: the owner stays as an admin, or as a member when the team has no place for them. They confirm with their password, and with a
 * code of their authenticator app or a recovery code when two-factor authentication is on: they cannot take the community back by
 * themselves.
 */
export default function TransferOwnershipForm({
  communityCuid,
  communityName,
  refreshKey = 0,
  onTransferred,
  twoFactor = false,
  isTeamFull = false,
  onTeamFull,
}: Props) {
  const { showToast } = useAppData();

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
  // The new owner for whom the server said that the team has no place for the person
  const [refusedFor, setRefusedFor] = useState<string | null>(null);
  // The page read the places again, and there is one: what the server said before is over
  const [wasTeamFull, setWasTeamFull] = useState(isTeamFull);
  if (wasTeamFull !== isTeamFull) {
    setWasTeamFull(isTeamFull);
    if (!isTeamFull) {
      setRefusedFor(null);
    }
  }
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
  const becomesMember = newOwner !== null && ((isTeamFull && newOwner.role === 'member') || refusedFor === newOwner.cuid);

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

  const transfer: FormEventHandler = async (event) => {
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
    const result = await knowiiApiClient.communities.transferOwnership(communityCuid, {
      member: newOwner.cuid,
      password,
      ...(asksCode ? { code } : {}),
      // Only what the person read
      ...(becomesMember ? { accept_member_role: true } : {}),
    });
    setBusy(false);
    if (!result.ok) {
      if (result.status === 404) {
        forget(newOwner.cuid);
        setErrors({ member: [NO_MEMBER_NOW] });
        return;
      }
      // Every refusal of this kind is about the new owner
      if (result.status === 422) {
        setErrors({ member: [result.message] });
        return;
      }
      setErrors(result.errors);
      if (result.errors['accept_member_role']?.length) {
        setRefusedFor(newOwner.cuid);
        onTeamFull?.();
      }
      const beside = wordsBesideFields(result, (field) => ['member', 'password', 'code', 'accept_member_role'].includes(field));
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    showToast({ severity: 'success', summary: sentence`${newOwner.name} now owns ${communityName}` });
    setOpen(false);
    onTransferred(becomesMember);
  };

  const loading = people === null;
  const memberError = newOwnerError ?? searchError;

  return (
    <ActionSection title="Transfer the ownership" description="Give this community to one of its members.">
      <div className="max-w-xl text-sm text-muted">
        The new owner can change the details of the community, choose its admins and delete it.{' '}
        {isTeamFull
          ? 'You become an admin when the new owner is an admin or a moderator now. Else you become a member, because the team has no free place.'
          : 'You become an admin.'}{' '}
        Only the new owner can give the community back to you.
      </div>

      <div className="mt-5 flex items-center">
        <Button variant="danger" onClick={() => setOpen(true)}>
          Transfer the ownership
        </Button>
      </div>

      <Dialog
        open={open}
        onClose={close}
        onAfterClose={reset}
        title={sentence`Transfer the ownership of ${communityName}?`}
        footer={
          <>
            <Button variant="secondary" onClick={close} disabled={busy}>
              Cancel
            </Button>
            {hasPeople && (
              <Button type="submit" form="transfer-ownership-form" variant="danger" loading={busy}>
                Transfer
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
          <form id="transfer-ownership-form" onSubmit={(event) => void transfer(event)} noValidate className="flex flex-col gap-4">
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
                  <Callout id="transfer-ownership-result" tone={becomesMember ? 'warning' : 'neutral'} className="mt-3">
                    {/* The username too: two members can have one name, and only the new owner can give the community back */}
                    <p>{sentence`${newOwner.name} (@${newOwner.username}) becomes the owner of ${communityName}.`}</p>
                    <p className="mt-1">
                      {becomesMember
                        ? 'You become a member, because the team has no free place on this plan. You cannot manage this community any more.'
                        : 'You become an admin.'}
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
