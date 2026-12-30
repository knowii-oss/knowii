import { useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { couldNot } from '@knowii/common';
import type { ActionProofState, ApiToken, ApiTokenExpiry, Permission } from '@knowii/common';
import {
  API_TOKEN_DEFAULT_EXPIRY,
  API_TOKEN_EXPIRY_CHOICES,
  API_TOKEN_EXPIRY_LABELS,
  API_TOKEN_PERMISSION_DESCRIPTIONS,
  API_TOKEN_PERMISSION_LABELS,
  API_TOKENS_DESTROY_URL,
  API_TOKENS_STORE_URL,
  API_TOKENS_UPDATE_URL,
  useAppData,
  USER_PROFILE_URL,
} from '@knowii/common';
import { FaGear, FaKey } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import ActionSection from '@/Components/ActionSection';
import FormSection from '@/Components/FormSection';
import ActionProofNotice from '@/Components/ActionProofNotice';
import { useConfirmsPassword } from '@/Components/ConfirmsPassword';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import type { BreadcrumbItem } from '@/Components/ui';
import {
  Button,
  Checkbox,
  cn,
  ConfirmDialog,
  Dialog,
  Divider,
  focusTargetClasses,
  FormField,
  InputError,
  InputLabel,
  neighbourOf,
  PageHeading,
  SegmentedControl,
  sentence,
  TextInput,
  useFocusAfterRemoval,
} from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';
import { inWords } from '@/visit-action';

interface Props {
  tokens: ApiToken[];
  availablePermissions: Permission[];
  defaultPermissions: Permission[];
  // The permissions of a feature that this instance does not have (#1908): a token that has one shows it
  offPermissions?: Permission[];
  // The proof that the creation and the change of a token ask for (ADR 0078)
  actionProof?: ActionProofState;
}

interface PermissionChoicesProps {
  idPrefix: string;
  available: Permission[];
  // The ones that the token has and that are off here: the owner can take them away
  off?: Permission[];
  value: string[];
  onChange: (value: string[]) => void;
}

/**
 * Why a permission of a token is not offered: its feature is off, or it is for the administrators of the instance (#1910)
 */
const offText = (permission: Permission): string =>
  permission.startsWith('instance:') ? 'Your account cannot use this now' : 'Off on this instance';

function PermissionChoices({ off = [], ...props }: PermissionChoicesProps) {
  return (
    <fieldset className="grid gap-2 sm:grid-cols-2">
      <legend className="sr-only">Permissions</legend>
      {[...props.available, ...off].map((permission) => (
        <label key={permission} className="flex cursor-pointer items-start gap-2 text-sm">
          <Checkbox
            name={`${props.idPrefix}-${permission}`}
            checked={props.value.includes(permission)}
            onChange={(event) =>
              props.onChange(event.target.checked ? [...props.value, permission] : props.value.filter((item) => item !== permission))
            }
            className="mt-0.5"
          />
          <span>
            <span className="font-bold">{API_TOKEN_PERMISSION_LABELS[permission] ?? permission}</span>
            {API_TOKEN_PERMISSION_DESCRIPTIONS[permission] && (
              <span className="block text-xs text-muted">{API_TOKEN_PERMISSION_DESCRIPTIONS[permission]}</span>
            )}
            <code className="block text-xs text-muted">{permission}</code>
            {off.includes(permission) && <span className="block text-xs font-bold text-muted">{offText(permission)}</span>}
          </span>
        </label>
      ))}
    </fieldset>
  );
}

/**
 * The refusal of the server for want of the proof of the account (ADR 0078): the error `proof`
 */
function proofErrorOf(errors: Partial<Record<string, string>>): string | undefined {
  return errors['proof'];
}

const DELETE_FAILED = couldNot('delete the token');

const expiryOptions = API_TOKEN_EXPIRY_CHOICES.map((value) => ({ value, label: API_TOKEN_EXPIRY_LABELS[value] }));

/**
 * When a token stops working (#1267): never, expired, or a date
 */
function expiryText(expiresAt: string | null): string {
  if (!expiresAt) {
    return 'never expires';
  }
  const date = new Date(expiresAt);
  const formatted = date.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' });
  return date.getTime() <= Date.now() ? `expired on ${formatted}` : `expires on ${formatted}`;
}

/**
 * Personal API tokens (#689, ADR 0022): create a token with the abilities it needs, see it once, change its abilities,
 * delete it. Scripts and other tools use them.
 */
export default function ApiTokensPage({ tokens, availablePermissions, defaultPermissions, offPermissions = [], actionProof }: Props) {
  const route = useRoute();
  const { showToast } = useAppData();
  const createForm = useForm({
    name: '',
    permissions: [...defaultPermissions] as string[],
    expires_in: API_TOKEN_DEFAULT_EXPIRY as ApiTokenExpiry,
  });
  const updateForm = useForm({ permissions: [] as string[] });
  const [managing, setManaging] = useState<ApiToken | null>(null);
  const [deleting, setDeleting] = useState<ApiToken | null>(null);
  const [newToken, setNewToken] = useState<string | null>(null);
  const nameField = useRef<HTMLInputElement>(null);
  // Without a token left, the list and its title are gone: the form above it gets the focus
  const focus = useFocusAfterRemoval(() => nameField.current);
  // A new token and a change of its permissions ask for the password first, or a new sign-in without one (ADR 0078)
  const proof = useConfirmsPassword({ proof: actionProof, returnTo: 'api-tokens' });
  const reopenProof = (errors: Partial<Record<string, string>>, action: () => void) => {
    if (proofErrorOf(errors)) {
      proof.start(action);
    }
  };

  const breadcrumbItems: BreadcrumbItem[] = [
    { label: PAGE_NAMES.account, href: route(USER_PROFILE_URL), icon: <FaGear /> },
    { label: PAGE_NAMES.apiTokens, icon: <FaKey /> },
  ];

  const create = () => {
    createForm.post(route(API_TOKENS_STORE_URL), {
      ...inWords('create the token'),
      preserveScroll: true,
      onError: (errors) => reopenProof(errors, create),
      onSuccess: (response) => {
        const flash = (response.props as unknown as { jetstream: { flash: { token?: string } } }).jetstream.flash;
        // The form stays on the page, under the dialog of the token: the focus goes back in the name field. The dialog
        // gives the focus back to it when it closes. The Create button cannot take it: it is disabled then (#1618).
        nameField.current?.focus();
        setNewToken(flash.token ?? null);
        createForm.reset();
      },
    });
  };

  const openManage = (token: ApiToken) => {
    updateForm.setData('permissions', token.abilities);
    setManaging(token);
  };

  const update = () => {
    if (!managing) {
      return;
    }
    updateForm.put(route(API_TOKENS_UPDATE_URL, { token: managing.id }), {
      ...inWords('save the permissions'),
      preserveScroll: true,
      preserveState: true,
      onError: (errors) => reopenProof(errors, update),
      onSuccess: () => {
        setManaging(null);
        showToast({ severity: 'success', summary: 'Permissions saved' });
      },
    });
  };

  // The promise ends with the visit: the question is busy until then
  const destroy = () =>
    new Promise<string | undefined>((resolve) => {
      if (!deleting) {
        resolve(undefined);
        return;
      }
      router.delete(route(API_TOKENS_DESTROY_URL, { token: deleting.id }), {
        ...inWords('delete the token'),
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
          // An expired page (419) comes back as a page too, with the token still in its list
          const left = (page.props as unknown as Pick<Props, 'tokens'>).tokens;
          if (left.some((token) => token.id === deleting.id)) {
            resolve(DELETE_FAILED);
            return;
          }
          focus.removed(
            neighbourOf(
              tokens.map((token) => String(token.id)),
              String(deleting.id),
            ),
          );
          setDeleting(null);
          showToast({ severity: 'success', summary: 'Token deleted' });
        },
        // The message of the application says that the page was open for too long (LostConnection)
        onError: (errors) => resolve(EXPIRED_FORM_ERROR in errors ? undefined : (Object.values(errors)[0] ?? DELETE_FAILED)),
        // No answer, or an answer that is no page: the error shows in the question. False: the router shows nothing itself
        onNetworkError: () => {
          resolve(DELETE_FAILED);
          return false;
        },
        onHttpException: () => {
          resolve(DELETE_FAILED);
          return false;
        },
        onFinish: () => resolve(undefined),
      });
    });

  const copy = async () => {
    if (newToken) {
      await navigator.clipboard.writeText(newToken);
      showToast({ severity: 'success', summary: 'Token copied' });
    }
  };

  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={PAGE_NAMES.apiTokens}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <PageHeading className="mb-6">{PAGE_NAMES.apiTokens}</PageHeading>
      <ActionProofNotice proof={actionProof} />
      <FormSection
        onSubmit={(event) => {
          event.preventDefault();
          proof.start(create);
        }}
        title="Create an API token"
        description="Scripts and other tools use a token instead of your password. Give each one only the permissions it needs."
        renderActions={() => (
          <Button type="submit" loading={createForm.processing} disabled={createForm.data.name.trim() === ''}>
            Create
          </Button>
        )}
      >
        <FormField id="token-name" className="col-span-6 sm:col-span-4" label="Name" error={createForm.errors.name}>
          {(field) => (
            <TextInput
              {...field}
              ref={nameField}
              value={createForm.data.name}
              onChange={(event) => createForm.setData('name', event.target.value)}
              placeholder="For example: my backup script"
            />
          )}
        </FormField>
        <div className="col-span-6">
          <InputLabel id="token-expiry-label">Expires after</InputLabel>
          <SegmentedControl<ApiTokenExpiry>
            aria-labelledby="token-expiry-label"
            className="mt-1"
            name="expires_in"
            options={expiryOptions}
            value={createForm.data.expires_in}
            onChange={(value) => createForm.setData('expires_in', value)}
          />
          <p className="mt-1 text-xs text-muted">A token that never expires works until you delete it.</p>
          <InputError className="mt-2" message={createForm.errors.expires_in} />
          {/* The server refused for want of the proof (ADR 0078): the words show, and the dialog of the proof opened again */}
          <InputError className="mt-2" message={proofErrorOf(createForm.errors)} />
        </div>
        <div className="col-span-6">
          <InputLabel>Permissions</InputLabel>
          <div className="mt-2">
            <PermissionChoices
              idPrefix="create"
              available={availablePermissions}
              value={createForm.data.permissions}
              onChange={(value) => createForm.setData('permissions', value)}
            />
          </div>
        </div>
      </FormSection>

      {tokens.length > 0 && (
        <>
          <Divider className="my-10" />
          <ActionSection
            title="Your API tokens"
            description="Delete a token that you no longer use. A deleted token stops working at once."
          >
            <ul className="flex flex-col divide-y divide-border" aria-label="Your API tokens">
              {tokens.map((token) => (
                <li
                  key={token.id}
                  {...focus.rowProps(String(token.id))}
                  className={cn('flex flex-wrap items-center gap-3 py-3', focusTargetClasses)}
                >
                  <div className="flex min-w-0 flex-1 flex-col">
                    <span className="truncate font-bold">{token.name}</span>
                    <span className="text-sm text-muted">
                      {token.last_used_ago ? `Last used ${token.last_used_ago}` : 'Never used'}, {expiryText(token.expires_at)}
                    </span>
                  </div>
                  <Button variant="ghost" size="sm" onClick={() => openManage(token)} aria-label={`Permissions of ${token.name}`}>
                    Permissions
                  </Button>
                  <Button variant="ghost" size="sm" onClick={() => setDeleting(token)} aria-label={`Delete ${token.name}`}>
                    Delete
                  </Button>
                </li>
              ))}
            </ul>
          </ActionSection>
        </>
      )}

      <Dialog
        open={newToken !== null}
        onClose={() => setNewToken(null)}
        title="Your new API token"
        description="Copy it now: you will not see it again. Keep it in a password manager."
        footer={
          <>
            <Button variant="secondary" onClick={() => void copy()}>
              Copy
            </Button>
            <Button onClick={() => setNewToken(null)}>Close</Button>
          </>
        }
      >
        <code className="block rounded-lg bg-well p-3 font-mono text-sm break-all select-all">{newToken}</code>
      </Dialog>

      <Dialog
        open={managing !== null}
        onClose={() => setManaging(null)}
        title={sentence`Permissions of ${managing?.name ?? ''}`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setManaging(null)}>
              Cancel
            </Button>
            <Button onClick={() => proof.start(update)} loading={updateForm.processing}>
              Save
            </Button>
          </>
        }
      >
        <PermissionChoices
          idPrefix="update"
          available={availablePermissions}
          off={offPermissions.filter((permission) => managing?.abilities.includes(permission))}
          value={updateForm.data.permissions}
          onChange={(value) => updateForm.setData('permissions', value)}
        />
        <InputError className="mt-2" message={proofErrorOf(updateForm.errors)} />
        {/* The proof of the change opens inside this dialog: a dialog on top of a dialog keeps the focus in the right one */}
        {managing !== null && proof.dialog}
      </Dialog>

      <ConfirmDialog
        open={deleting !== null}
        onClose={() => setDeleting(null)}
        onAfterClose={focus.onAfterClose}
        title={sentence`Delete ${deleting?.name ?? ''}?`}
        description="The token stops working at once. Scripts that use it fail."
        cannotBeUndone
        confirmLabel="Delete"
        onConfirm={destroy}
      />
      {managing === null && proof.dialog}
    </AppLayout>
  );
}
