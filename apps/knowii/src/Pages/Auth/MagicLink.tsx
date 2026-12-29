import { Head, Link, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { LOGIN_LINK_CONSUME_URL, LOGIN_URL } from '@knowii/common';
import AuthenticationCard from '@/Components/AuthenticationCard';
import Footer from '@/Components/Footer';
import { Button } from '@/Components/ui';
import { inWords } from '@/visit-action';

interface Props {
  token: string;
  valid: boolean;
  email: string | null;
  // `proof`: the link confirms a change in a session of the account (ADR 0078), and never signs a person in
  purpose?: 'sign_in' | 'proof';
  signedIn?: boolean;
}

/**
 * The page of a sign-in link (#703, ADR 0023): the member confirms with a button. Mail scanners open links, so the
 * link itself never signs in. A link that confirms a change in a session (ADR 0078) has its own words, and works only in a
 * browser where the account is signed in.
 */
export default function MagicLinkPage({ token, valid, email, purpose = 'sign_in', signedIn = false }: Props) {
  const route = useRoute();
  const form = useForm({});
  const proof = purpose === 'proof';
  const title = proof ? 'Confirm it is you' : 'Sign in with a link';

  if (valid && proof && !signedIn) {
    return (
      <>
        <Head title="Confirm it is you" />
        <AuthenticationCard title="Confirm it is you">
          <p>This link confirms a change in the browser where you are signed in to Knowii. Open it there.</p>
        </AuthenticationCard>
        <Footer variant="compact" />
      </>
    );
  }

  return (
    <>
      <Head title={title} />
      <AuthenticationCard title={title}>
        {valid ? (
          <form
            onSubmit={(event) => {
              event.preventDefault();
              form.post(route(LOGIN_LINK_CONSUME_URL, { token }), inWords(proof ? 'confirm that it is you' : 'sign you in'));
            }}
            className="flex flex-col gap-4"
          >
            {proof ? (
              <p>
                Confirm a change in your account on Knowii as <strong className="break-all">{email}</strong>?
              </p>
            ) : (
              <p>
                Sign in to Knowii as <strong className="break-all">{email}</strong>?
              </p>
            )}
            <Button type="submit" loading={form.processing} autoFocus>
              {proof ? 'Confirm it is you' : 'Sign in'}
            </Button>
          </form>
        ) : (
          <div className="flex flex-col gap-4">
            <p>This sign-in link expired or was already used.</p>
            <Link href={route(LOGIN_URL)} className="simple-link touch-target">
              Ask for a new link
            </Link>
          </div>
        )}
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}
