import type { FormEventHandler } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { FaLock } from 'react-icons/fa';
import type { CommunityMember } from '@knowii/common';
import { knowiiApiClient, useAppData } from '@knowii/common';
import ActionSection from '@/Components/ActionSection';
import type { SelectOption } from '@/Components/ui';
import { Button, Dialog, InputError, PasswordInput, Select, Spinner, TextInput, sentence, LoadError } from '@/Components/ui';
import { wordsBesideFields } from '@/refusal-words';

interface Props {
  communityCuid: string;
  communityName: string;
  /**
   * Changes when the members changed: the list of admins loads again
   */
  refreshKey?: number;
  /**
   * Called once the community has a new owner: the page loads its permissions again
   */
  onTransferred: () => void;
  /**
   * The owner has two-factor authentication: the dialog asks for a code of the authenticator app or a recovery code too
   */
  twoFactor?: boolean;
}

// The owner comes first, then the admins: one page holds every admin of a normal community
const ADMINS_PAGE_SIZE = 100;

/**
 * The owner gives the community to one of its admins and becomes an admin (#1339, ADR 0035). They confirm with their
 * password, and with a code of their authenticator app or a recovery code when two-factor authentication is on: they
 * cannot take the community back by themselves.
 */
export default function TransferOwnershipForm({ communityCuid, communityName, refreshKey = 0, onTransferred, twoFactor = false }: Props) {
  const { showToast } = useAppData();

  const [open, setOpen] = useState(false);
  const [admins, setAdmins] = useState<CommunityMember[] | null>(null);
  // The list did not come: never "no admin", which a failed load does not know (#1595)
  const [adminsFailed, setAdminsFailed] = useState(false);
  const [tries, setTries] = useState(0);
  const [memberCuid, setMemberCuid] = useState<string | null>(null);
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [busy, setBusy] = useState(false);
  const passwordRef = useRef<HTMLInputElement | null>(null);

  useEffect(() => {
    if (!open) {
      return;
    }
    let cancelled = false;
    void knowiiApiClient.communities.members.list(communityCuid, ADMINS_PAGE_SIZE, 0).then((result) => {
      if (cancelled) {
        return;
      }
      setAdminsFailed(!result.ok);
      if (!result.ok) {
        return;
      }
      const found = result.data.items.filter((member) => member.role === 'admin');
      setAdmins(found);
      setMemberCuid((current) => (found.some((member) => member.cuid === current) ? current : null));
    });
    return () => {
      cancelled = true;
    };
  }, [open, communityCuid, refreshKey, tries]);

  // The admins are there: the focus goes to the first field (the dialog holds it while the list loads)
  const hasLoadedAdmins = admins !== null && admins.some((member) => member.role === 'admin');
  useEffect(() => {
    if (open && hasLoadedAdmins) {
      document.getElementById('transfer-ownership-member')?.focus();
    }
  }, [open, hasLoadedAdmins]);

  // A wrong password or code: the focus goes to its field. The two fields are read-only while the form is sent, and not
  // disabled: a disabled field loses the focus, and Enter in a field sends the form
  const passwordError = errors['password']?.[0];
  const codeError = errors['code']?.[0];
  // The server asks for the code of an owner with two-factor authentication, also when the page did not know it
  const asksCode = twoFactor || codeError !== undefined;
  const codeRef = useRef<HTMLInputElement | null>(null);
  useEffect(() => {
    if (busy) {
      return;
    }
    if (passwordError !== undefined) {
      passwordRef.current?.focus();
    } else if (codeError !== undefined) {
      codeRef.current?.focus();
    }
  }, [busy, passwordError, codeError]);

  const options = useMemo<SelectOption<string>[]>(
    () => (admins ?? []).map((member) => ({ value: member.cuid, label: `${member.name} (@${member.username})` })),
    [admins],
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
    setAdmins(null);
    setAdminsFailed(false);
    setTries(0);
  };

  const transfer: FormEventHandler = async (event) => {
    event.preventDefault();
    if (busy) {
      return;
    }
    if (memberCuid === null) {
      setErrors({ member: ['Choose the new owner.'] });
      return;
    }
    setBusy(true);
    setErrors({});
    const result = asksCode
      ? await knowiiApiClient.communities.transferOwnership(communityCuid, memberCuid, password, code)
      : await knowiiApiClient.communities.transferOwnership(communityCuid, memberCuid, password);
    setBusy(false);
    if (!result.ok) {
      setErrors(result.errors);
      const beside = wordsBesideFields(result, (field) => ['member', 'password', 'code'].includes(field));
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    const newOwner = admins?.find((member) => member.cuid === memberCuid);
    showToast({ severity: 'success', summary: sentence`${newOwner?.name ?? 'The new owner'} now owns ${communityName}` });
    setOpen(false);
    onTransferred();
  };

  const loading = admins === null;
  const hasAdmins = options.length > 0;

  return (
    <ActionSection title="Transfer the ownership" description="Give this community to one of its admins.">
      <div className="max-w-xl text-sm text-muted">
        The new owner can change the details of the community, choose its admins and delete it. You become an admin. Only the new owner can
        give the community back to you.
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
            {hasAdmins && (
              <Button type="submit" form="transfer-ownership-form" variant="danger" loading={busy}>
                Transfer
              </Button>
            )}
          </>
        }
      >
        {loading && (adminsFailed || tries > 0) && (
          <LoadError
            message="The admins of the community did not load."
            retrying={!adminsFailed}
            onRetry={() => {
              setAdminsFailed(false);
              setTries((all) => all + 1);
            }}
            // With an admin, the first field takes the focus
            focusAfterLoad={() => document.getElementById('transfer-ownership-none')}
          />
        )}

        {loading && !adminsFailed && tries === 0 && (
          <div className="flex justify-center py-6">
            <Spinner size="lg" label="Loading the admins" />
          </div>
        )}

        {!loading && !hasAdmins && (
          <p id="transfer-ownership-none" tabIndex={-1} className="text-sm" role="status">
            This community has no admin. Make a member an admin first, in the members list: only an admin can become the owner.
          </p>
        )}

        {!loading && hasAdmins && (
          <form id="transfer-ownership-form" onSubmit={(event) => void transfer(event)} noValidate className="flex flex-col gap-4">
            <div>
              <label htmlFor="transfer-ownership-member" className="text-sm">
                New owner (an admin of the community)
              </label>
              <Select<string>
                id="transfer-ownership-member"
                className="mt-1"
                options={options}
                value={memberCuid}
                onChange={(value) => {
                  setMemberCuid(value);
                  setErrors((current) => ({ ...current, member: [] }));
                }}
                placeholder="Choose an admin"
                invalid={!!errors['member']?.length}
                disabled={busy}
                aria-describedby={errors['member']?.[0] ? 'transfer-ownership-member-error' : undefined}
              />
              <InputError id="transfer-ownership-member-error" className="mt-2" message={errors['member']?.[0]} />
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
