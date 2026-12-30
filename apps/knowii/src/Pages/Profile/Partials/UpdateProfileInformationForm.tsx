import type { ActionProofState, CurrentUser, ProfileFieldVisibility, ProfileVisibilityField, UserProfile } from '@knowii/common';
import {
  resolveProfileFieldVisibility,
  knowiiApiClient,
  MIN_ACTION_TIME,
  sleep,
  SOCIAL_MEDIA_LINK_ICONS,
  SOCIAL_MEDIA_LINK_NAMES,
  SOCIAL_MEDIA_LINK_PROPERTIES,
  useAppData,
  useDebounce,
  USER_PROFILE_INFORMATION_UPDATE_URL,
  usernameSchema,
  useTypedPage,
  MAX_LENGTH_USER_HEADLINE,
  MAX_LENGTH_USER_LOCATION,
  MAX_LENGTH_USER_BIO,
  MAX_LENGTH_USER_PHONE,
  USER_PHONE_REGEX,
  USER_PROFILE_BIO_TEXTAREA_ROWS,
  EMAIL_VERIFICATION_URL,
  EMAIL_CHANGE_RESEND_URL,
  EMAIL_CHANGE_CANCEL_URL,
} from '@knowii/common';
import { Link, router, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import type { FormEventHandler } from 'react';
import { useEffect, useRef, useState } from 'react';
import FormSection from '@/Components/FormSection';
import ConfirmsPassword from '@/Components/ConfirmsPassword';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import { useNow } from '@/Components/Events/event-state';
import { FaAt, FaBookReader, FaIdBadge, FaLock, FaMapMarkerAlt, FaPassport, FaPhone, FaUser } from 'react-icons/fa';
import { Button, Checkbox, Collapsible, FormField, PasswordInput, TextInput, Textarea, useFocusOnRefusal } from '@/Components/ui';
import { COMES_BACK_TO_THE_ACCOUNT } from '@/Pages/Profile/page-requests';
import { inWords, visitInWords } from '@/visit-action';

interface Props {
  user: CurrentUser;
  // Whether the account has a password (#1706): the form asks for it with a change of the email address. Absent: yes
  hasPassword?: boolean | undefined;
  // The proof of the sensitive actions of the account (ADR 0078): without a password, a change of the address needs a new
  // sign-in
  proof?: ActionProofState | undefined;
}

type UpdateProfileInformationFormData = Omit<
  CurrentUser,
  | 'created_at'
  | 'email_verified_at'
  | 'cuid'
  | 'two_factor_enabled'
  | 'two_factor_confirmed_at'
  | 'pending_email'
  | 'pending_email_requested_at'
> &
  Omit<UserProfile, 'username' | 'field_visibility'> & { field_visibility: ProfileFieldVisibility; current_password: string };

/**
 * Whether the form holds something that is not saved. A field that was never filled is the same as an empty one, and an address in
 * another case is the same address. The password is not a word to keep: it confirms the new address, which counts
 */
function hasUnsavedWords(data: UpdateProfileInformationFormData, saved: UpdateProfileInformationFormData): boolean {
  const comparable = ({ current_password, email, field_visibility, ...fields }: UpdateProfileInformationFormData) =>
    JSON.stringify([
      email.toLowerCase(),
      Object.entries(field_visibility).sort(([one], [other]) => one.localeCompare(other)),
      Object.entries(fields)
        .filter(([, value]) => (value ?? '') !== '')
        .sort(([one], [other]) => one.localeCompare(other)),
    ]);
  return comparable(data) !== comparable(saved);
}

/**
 * "Visible to members" under a profile field (#1076, ADR 0020): the member chooses what the other members see
 */
function VisibleToMembers(props: {
  field: ProfileVisibilityField;
  // Name of the field, for screen readers: every switch has the same visible text
  fieldLabel: string;
  checked: boolean;
  disabled: boolean;
  onChange: (checked: boolean) => void;
}) {
  return (
    <label className="mt-2 flex cursor-pointer items-center gap-2 text-sm text-muted">
      <Checkbox
        name={`field_visibility.${props.field}`}
        checked={props.checked}
        disabled={props.disabled}
        onChange={(event) => props.onChange(event.target.checked)}
      />
      <span>
        Visible to the members of my communities<span className="sr-only">, {props.fieldLabel}</span>
      </span>
    </label>
  );
}

export default function UpdateProfileInformationForm(props: Props) {
  const route = useRoute();
  const page = useTypedPage();

  const userEmailNotVerified = page.props.jetstream.hasEmailVerification && props.user.email_verified_at === null;

  const { showToast } = useAppData();

  const [verificationLinkSent, setVerificationLinkSent] = useState(false);

  // Some fields of the user profile are 1:1 copies of the user account, so they need to be ignored here
  const {
    name: nameToIgnore,
    username: usernameToIgnore,
    field_visibility: storedFieldVisibility,
    ...userProfileFieldsToInclude
  } = page.props.userProfile;

  const form = useForm<UpdateProfileInformationFormData>({
    ...props.user,
    ...userProfileFieldsToInclude,
    field_visibility: resolveProfileFieldVisibility(storedFieldVisibility),
    current_password: '',
  });

  // What the server has: the values of the page, then the ones of the last save
  const [saved, setSaved] = useState(form.data);

  // The form is long: a refused save brings the person to the first field with an error
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  // A change of the email address applies after the new address is confirmed (#1706, ADR 0058). The same address in
  // another case is no change. The current password confirms a change when the account has one
  const storedEmail = props.user.email;
  const pendingEmail = props.user.pending_email ?? null;
  const emailChanged = form.data.email.trim().toLowerCase() !== storedEmail.toLowerCase();
  const asksForPassword = emailChanged && props.hasPassword !== false;
  // Without a password, a new sign-in of this session that still holds (ADR 0078)
  const now = useNow(15_000).getTime();
  const provedUntil = props.proof?.proved_until ? new Date(props.proof.proved_until).getTime() : Number.NaN;
  const asksForProof = emailChanged && props.hasPassword === false && props.proof?.kind !== 'password' && !(provedUntil > now);
  const emailRef = useRef<HTMLInputElement>(null);
  const [emailChangeAction, setEmailChangeAction] = useState<'resend' | 'cancel' | null>(null);

  const showStoredAddress = (address: string) => {
    form.setData('email', address);
    form.setData('current_password', '');
  };
  // The account has another address: its link was opened
  useEffect(() => {
    showStoredAddress(storedEmail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storedEmail]);

  const resendEmailChange = () => {
    setEmailChangeAction('resend');
    router.post(
      route(EMAIL_CHANGE_RESEND_URL),
      {},
      { ...inWords('send the link again'), preserveScroll: true, onFinish: () => setEmailChangeAction(null) },
    );
  };

  const cancelEmailChange = () => {
    setEmailChangeAction('cancel');
    router.delete(route(EMAIL_CHANGE_CANCEL_URL), {
      ...inWords('cancel the change of your email address'),
      preserveScroll: true,
      onFinish: () => setEmailChangeAction(null),
      // The line and its buttons go: the focus goes to the email field
      onSuccess: () => emailRef.current?.focus(),
    });
  };

  const visibilityToggle = (field: ProfileVisibilityField, fieldLabel: string) => (
    <VisibleToMembers
      field={field}
      fieldLabel={fieldLabel}
      checked={form.data.field_visibility[field]}
      disabled={form.processing || userEmailNotVerified}
      onChange={(checked) => {
        form.setData('field_visibility', { ...form.data.field_visibility, [field]: checked });
        form.clearErrors(`field_visibility.${field}`);
      }}
    />
  );

  const [checkingUsernameAvailability, setCheckingUsernameAvailability] = useState(false);
  const usernameToCheck = useDebounce(form.data.username, 200);

  /**
   * Synchronous username checks, run when the username changes (event handler).
   * Returns true if the username must be checked against the server.
   */
  const validateUsernameLocally = (username: string): boolean => {
    if (props.user && username === props.user.username) {
      // No need to check if the username is the same as the current one
      form.clearErrors('username');
      setCheckingUsernameAvailability(false);
      return false;
    }

    const usernameValidationResults = usernameSchema.safeParse(username);
    if (!usernameValidationResults.success) {
      form.setError('username', usernameValidationResults.error.issues[0]?.message ?? 'Enter a username.');
      setCheckingUsernameAvailability(false);
      return false;
    }

    setCheckingUsernameAvailability(true);
    return true;
  };

  // Null: nobody knows, because the check did not work. The server checks again when the form is saved
  const checkIfUsernameIsAvailable = async (username: string, signal?: AbortSignal): Promise<boolean | null> => {
    const result = await knowiiApiClient.users.isUsernameAvailable(
      {
        usernameToCheck: username,
      },
      signal,
    );

    // Checking username availability takes time ;-)
    await sleep(MIN_ACTION_TIME);

    return result.ok ? result.data.isUsernameAvailable : null;
  };

  // Check the (debounced) username against the server. State is only updated once the request completes.
  useEffect(() => {
    if (props.user && usernameToCheck === props.user.username) {
      return;
    }
    if (!usernameSchema.safeParse(usernameToCheck).success) {
      return;
    }

    const abortController = new AbortController();

    void checkIfUsernameIsAvailable(usernameToCheck, abortController.signal)
      .then((isAvailable) => {
        if (abortController.signal.aborted) {
          // A newer username is being checked
          return;
        }
        if (isAvailable === false) {
          form.setError('username', 'The username is already taken.');
        } else {
          form.clearErrors('username');
        }
        setCheckingUsernameAvailability(false);
      })
      .catch(() => {
        if (!abortController.signal.aborted) {
          setCheckingUsernameAvailability(false);
        }
      });

    // Cancel the request if the username changes before it completes
    return () => abortController.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [usernameToCheck]);

  const updateProfileInformation: FormEventHandler = (e) => {
    e.preventDefault();
    const changesEmail = emailChanged;
    // The new address waits for its link: the account keeps the one of before
    const sent = { ...form.data, email: storedEmail, current_password: '' };

    form.put(route(USER_PROFILE_INFORMATION_UPDATE_URL), {
      ...inWords('save your profile'),
      // WARNING: aligned with the error bag of UpdateUserProfileInformation.php. Without it, the errors of the server
      // come under the name of the bag, and no field shows its error
      errorBag: 'updateProfileInformation',
      preserveScroll: true,
      onError: () => refused(),
      onSuccess: () => {
        setSaved(sent);
        // A new address waits in the line under the field. "Send the link again" and "Cancel the change" keep an address that is typed
        showStoredAddress(sent.email);
        // "Reset" goes back to these values
        form.setDefaults(sent);
        // A new address waits for its link (ADR 0058): the same words for every new address
        showToast({
          severity: 'success',
          summary: 'Profile saved',
          ...(changesEmail ? { detail: 'We sent a link to the new address.' } : {}),
        });
      },
    });
  };

  return (
    <FormSection
      formRef={fields}
      onSubmit={updateProfileInformation}
      title={'Profile Information'}
      description={
        <>
          <span>
            Your name, username and picture show next to what you write. In a public space, visitors see them too. Your email address is
            never shown to other members. Headline, bio, location and phone: you choose below.
          </span>
          {userEmailNotVerified && (
            <div role="alert" className="mt-2 font-bold text-danger-text">
              WARNING: You will not be able to edit your profile until your email address has been verified.
            </div>
          )}
        </>
      }
      renderActions={() => (
        <div className="flex flex-col sm:flex-row gap-2 w-full items-center sm:w-auto sm:justify-end">
          <Button
            variant="secondary"
            onClick={() => {
              // The stored values come back, so no error of the changed values is true any more
              form.resetAndClearErrors();
              // The account can have a new address since the last save: its link was opened in another tab
              form.setData('email', storedEmail);
            }}
            disabled={form.processing}
          >
            Reset
          </Button>
          <Button type="submit" loading={form.processing} disabled={checkingUsernameAvailability}>
            Save
          </Button>
        </div>
      )}
    >
      {/* A link of the page asks before it loses the words (#1580). The other forms of the page keep them */}
      <LeaveGuard
        // Also while the save is on its way: the server can refuse it
        when={hasUnsavedWords(form.data, { ...saved, email: storedEmail })}
        comesBack={COMES_BACK_TO_THE_ACCOUNT.map((name) => route(name))}
      />

      {/* Name */}
      <FormField id="name" className="col-span-6 sm:col-span-4" label="Name" error={form.errors.name}>
        {(field) => (
          <TextInput
            {...field}
            icon={<FaUser />}
            type="text"
            value={form.data.name}
            onChange={(e) => {
              // A change of a field removes the error of that field, here and below: the member corrects the text and saves
              // again
              form.setData('name', e.target.value);
              form.clearErrors('name');
            }}
            autoComplete="name"
            required
            disabled={form.processing || userEmailNotVerified}
          />
        )}
      </FormField>

      {/* Email */}
      <div className="col-span-6 sm:col-span-4">
        <FormField id="email" label="Email" error={form.errors.email}>
          {(field) => (
            <TextInput
              {...field}
              icon={<FaAt />}
              ref={emailRef}
              type="email"
              value={form.data.email}
              onChange={(e) => {
                form.setData('email', e.target.value);
                form.clearErrors('email');
              }}
              autoComplete="email"
              required
              // An address that was never verified can be corrected (#1706): the link goes to the new address, as a change
              disabled={form.processing}
            />
          )}
        </FormField>

        {pendingEmail !== null && (
          <div className="mt-2 text-sm">
            <p>
              Confirm your new email address. We sent a link to <strong className="break-words">{pendingEmail}</strong>.
            </p>
            <div className="mt-2 flex flex-wrap gap-2">
              <Button variant="secondary" size="sm" loading={emailChangeAction === 'resend'} onClick={resendEmailChange}>
                Send the link again
              </Button>
              <Button variant="secondary" size="sm" loading={emailChangeAction === 'cancel'} onClick={cancelEmailChange}>
                Cancel the change
              </Button>
            </div>
          </div>
        )}

        {userEmailNotVerified ? (
          <div>
            <p className="text-sm mt-2">
              <span className="text-danger-text">Your email address is unverified.&nbsp;</span>
              {emailChanged ? (
                // The email would go to the address of before
                'Press "Save" first: the link then goes to the new address.'
              ) : (
                <Link
                  href={route(EMAIL_VERIFICATION_URL)}
                  method="post"
                  as="button"
                  className="simple-link cursor-pointer"
                  preserveScroll
                  onStart={(visit) => {
                    visitInWords('send the verification email')(visit);
                    setVerificationLinkSent(false);
                  }}
                  onSuccess={() => setVerificationLinkSent(true)}
                >
                  Send the verification email again
                </Link>
              )}
            </p>
            {verificationLinkSent && !emailChanged && (
              <div role="status" className="mt-2 text-sm font-medium text-success">
                We sent you a new email. Open its link to verify your email address.
              </div>
            )}
          </div>
        ) : null}
      </div>

      {/* The current password confirms a change of the email address (#1706) */}
      {asksForPassword && (
        <FormField
          id="email_current_password"
          className="col-span-6 sm:col-span-4"
          label="Current password"
          error={form.errors.current_password}
        >
          {(field) => (
            <PasswordInput
              {...field}
              icon={<FaLock />}
              name="current_password"
              value={form.data.current_password}
              onChange={(e) => {
                form.setData('current_password', e.target.value);
                form.clearErrors('current_password');
              }}
              required
              autoComplete="current-password"
              disabled={form.processing}
            />
          )}
        </FormField>
      )}

      {/* An account without a password confirms a change of the email address with a new sign-in (ADR 0078). The sign-in
          leaves the page: the member types the new address again when they come back */}
      {asksForProof && props.proof && (
        <div className="col-span-6 sm:col-span-4">
          <p id="email_proof_hint" className="text-sm text-muted">
            To change your email address, confirm it is you first. Then type the new address again and save.
          </p>
          <ConfirmsPassword proof={props.proof} returnTo="profile" onConfirm={() => emailRef.current?.focus()}>
            {(start) => (
              <Button variant="secondary" size="sm" className="mt-2" aria-describedby="email_proof_hint" onClick={start}>
                Confirm it is you
              </Button>
            )}
          </ConfirmsPassword>
        </div>
      )}

      {/* Username */}
      <FormField id="username" className="col-span-6 sm:col-span-4" label="Username" error={form.errors.username}>
        {(field) => (
          <TextInput
            {...field}
            icon={<FaPassport />}
            type="text"
            value={form.data.username}
            onChange={(e) => {
              form.setData('username', e.target.value);
              // The error of the last save goes first: the checks below give the error of the new username, if it has one
              form.clearErrors('username');
              validateUsernameLocally(e.target.value);
            }}
            // A member signs in with the email address: the username is the public name
            autoComplete="nickname"
            disabled={form.processing || userEmailNotVerified}
            required
          />
        )}
      </FormField>

      {/* Headline (#1688): one line of plain text, shown under the name */}
      <div className="col-span-6 sm:col-span-4">
        <FormField id="headline" label="Headline" hint="One line about you. It shows under your name." error={form.errors.headline}>
          {(field) => (
            <TextInput
              {...field}
              icon={<FaIdBadge />}
              type="text"
              value={form.data.headline || ''}
              onChange={(e) => {
                form.setData('headline', e.target.value);
                form.clearErrors('headline');
              }}
              disabled={form.processing || userEmailNotVerified}
              maxLength={MAX_LENGTH_USER_HEADLINE}
            />
          )}
        </FormField>
        {visibilityToggle('headline', 'Headline')}
      </div>

      {/* Bio */}
      <div className="col-span-6 sm:col-span-4">
        <FormField id="bio" label="Bio" error={form.errors.bio}>
          {(field) => (
            <Textarea
              {...field}
              icon={<FaBookReader />}
              rows={USER_PROFILE_BIO_TEXTAREA_ROWS}
              value={form.data.bio || ''}
              onChange={(e) => {
                form.setData('bio', e.target.value);
                form.clearErrors('bio');
              }}
              disabled={form.processing || userEmailNotVerified}
              maxLength={MAX_LENGTH_USER_BIO}
            />
          )}
        </FormField>
        {visibilityToggle('bio', 'Bio')}
      </div>

      {/* Location */}
      <div className="col-span-6 sm:col-span-4">
        <FormField id="location" label="Location" error={form.errors.location}>
          {(field) => (
            <TextInput
              {...field}
              icon={<FaMapMarkerAlt />}
              type="text"
              value={form.data.location || ''}
              onChange={(e) => {
                form.setData('location', e.target.value);
                form.clearErrors('location');
              }}
              disabled={form.processing || userEmailNotVerified}
              maxLength={MAX_LENGTH_USER_LOCATION}
            />
          )}
        </FormField>
        {visibilityToggle('location', 'Location')}
      </div>

      {/* Phone */}
      <div className="col-span-6 sm:col-span-4">
        <FormField id="phone" label="Phone" error={form.errors.phone}>
          {(field) => (
            <TextInput
              {...field}
              icon={<FaPhone />}
              type="tel"
              autoComplete="tel"
              value={form.data.phone || ''}
              onChange={(e) => {
                form.setData('phone', e.target.value);
                form.clearErrors('phone');
              }}
              disabled={form.processing || userEmailNotVerified}
              maxLength={MAX_LENGTH_USER_PHONE}
              allowedCharacters={USER_PHONE_REGEX}
            />
          )}
        </FormField>
        {visibilityToggle('phone', 'Phone')}
      </div>

      {/* Social Links */}
      <Collapsible title="Social Links" className="col-span-6 sm:col-span-4">
        {SOCIAL_MEDIA_LINK_PROPERTIES.map((link) => {
          const IconComponent = SOCIAL_MEDIA_LINK_ICONS[link as keyof typeof SOCIAL_MEDIA_LINK_ICONS];
          return (
            <div key={link as string} className="col-span-6 sm:col-span-4 mt-4">
              <FormField
                id={link as string}
                label={SOCIAL_MEDIA_LINK_NAMES[link as keyof typeof SOCIAL_MEDIA_LINK_NAMES]}
                error={form.errors[link as keyof typeof form.errors]}
              >
                {(field) => (
                  <TextInput
                    {...field}
                    icon={<IconComponent />}
                    type="url"
                    // The page of the person. The other links are not that address: a browser must not write it in them
                    autoComplete={link === 'social_link_website' ? 'url' : undefined}
                    placeholder="https://..."
                    value={(form.data[link as keyof typeof form.data] as string) || ''}
                    onChange={(e) => {
                      form.setData(link as keyof typeof form.data, e.target.value);
                      form.clearErrors(link as keyof typeof form.errors);
                    }}
                    disabled={form.processing || userEmailNotVerified}
                  />
                )}
              </FormField>
              {visibilityToggle(link, SOCIAL_MEDIA_LINK_NAMES[link as keyof typeof SOCIAL_MEDIA_LINK_NAMES])}
            </div>
          );
        })}
      </Collapsible>
    </FormSection>
  );
}
