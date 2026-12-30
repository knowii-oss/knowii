import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { useRoute } from 'ziggy-js';
import {
  EMAIL_VERIFICATION_STATUS_LINK_SENT,
  EMAIL_VERIFICATION_URL,
  LOGOUT_URL,
  removeWhatIsKeptOfAccount,
  USER_PROFILE_URL,
  useTypedPage,
} from '@knowii/common';
import Footer from '@/Components/Footer';
import { Button } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';
import { inWords, visitInWords } from '@/visit-action';

interface Props {
  status: string;
}

export default function VerifyEmailPage(props: Props) {
  const route = useRoute();
  const account = useTypedPage().props.auth.user;

  const verificationLinkSent = props.status === EMAIL_VERIFICATION_STATUS_LINK_SENT;

  const form = useForm({});

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(EMAIL_VERIFICATION_URL), inWords('send the verification email'));
  };

  return (
    <>
      <Head title="Email Verification" />
      <AuthenticationCard title="Email verification">
        <div className="mb-4 text-sm text-muted">
          Verify your email address to continue: open the link in the email that we sent you. If you do not find the email, check your spam
          folder, or send it again.
        </div>

        {verificationLinkSent && (
          <div role="status" className="mb-4 text-sm font-medium text-success">
            We sent you a new email. Open its link to verify your email address.
          </div>
        )}

        <form onSubmit={submit}>
          <div className="mt-4 flex flex-col sm:flex-row items-center sm:justify-between">
            <Button type="submit" className="mb-4 sm:mb-0" loading={form.processing}>
              Send the verification email again
            </Button>
            <div className="flex flex-col sm:flex-row items-center">
              <Link href={route(USER_PROFILE_URL)} className="simple-link touch-target mb-2 sm:mb-0 sm:mr-4">
                {PAGE_NAMES.account}
              </Link>
              <Link
                href={route(LOGOUT_URL)}
                method="post"
                className="simple-link touch-target"
                as="button"
                onStart={visitInWords('sign you out')}
                // The texts that the account did not send leave the browser with it (#1622)
                onClick={() => {
                  if (account) {
                    removeWhatIsKeptOfAccount(account.cuid);
                  }
                }}
              >
                Log out
              </Link>
            </div>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}
