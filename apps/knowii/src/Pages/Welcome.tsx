import { useEffect, useRef } from 'react';
import { Head } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { DASHBOARD_URL, EMAIL_VERIFICATION_NOTICE_URL, LOGIN_URL, REGISTER_URL, useTypedPage } from '@knowii/common';
import PageHeader from '@/Components/PageHeader';
import PageContentWrapper from '@/Components/PageContentWrapper';
import Footer from '@/Components/Footer';
import PageWrapper from '@/Components/PageWrapper';
import { Callout, cn, focusTargetClasses, LinkButton } from '@/Components/ui';
import {
  HOME_ACCOUNT_DELETED,
  HOME_HEADING,
  HOME_LINES,
  HOME_MEMBER_LINK,
  HOME_SIGN_IN,
  HOME_SIGN_UP,
  HOME_SIGN_UP_CLOSED,
  HOME_TITLE,
  HOME_UNVERIFIED_LINK,
} from '@/Components/Home/home-texts';
import { opensMemberPages } from '@/member-account';

interface Props {
  canLogin: boolean;
  /**
   * False when the instance does not take new accounts (the Fortify registration feature is off)
   */
  canRegister: boolean;
  /**
   * The person deleted their account a moment ago (#1910)
   */
  accountDeleted?: boolean;
}

/**
 * The home page (#1574): what Knowii is, what a person can do, and the way in. A visitor gets "Sign up" and "Sign in", a
 * signed-in person gets their start page, or the check of their address.
 */
export default function WelcomePage({ canLogin, canRegister, accountDeleted = false }: Props) {
  const page = useTypedPage();
  const route = useRoute();
  const isMember = opensMemberPages(page.props);
  const signedIn = page.props.auth.user !== null;
  // A new page: a screen reader reads the sentence when it gets the focus
  const deleted = useRef<HTMLDivElement>(null);
  useEffect(() => deleted.current?.focus(), []);

  return (
    <>
      <Head title={HOME_TITLE} />

      <PageWrapper>
        <PageHeader compact={false} addLinkOnLogo={false} showLogoutButton={signedIn} accountCuid={page.props.auth.user?.cuid} />

        <PageContentWrapper>
          {accountDeleted && (
            <div ref={deleted} tabIndex={-1} className={cn('readable-width mx-auto mt-4', focusTargetClasses)}>
              <Callout>{HOME_ACCOUNT_DELETED}</Callout>
            </div>
          )}
          <div className="readable-width mx-auto flex flex-col items-center gap-6 py-8 text-center md:py-16">
            <h1 className="text-3xl leading-tight font-extrabold tracking-tight break-words sm:text-4xl lg:text-5xl large-text:text-2xl">
              <span className="text-gradient-brand">{HOME_HEADING}</span>
            </h1>
            <div className="flex flex-col gap-2 text-lg text-muted">
              {HOME_LINES.map((line) => (
                <p key={line}>{line}</p>
              ))}
            </div>

            {signedIn ? (
              <LinkButton href={route(isMember ? DASHBOARD_URL : EMAIL_VERIFICATION_NOTICE_URL)} size="lg" className="mt-2">
                {isMember ? HOME_MEMBER_LINK : HOME_UNVERIFIED_LINK}
              </LinkButton>
            ) : (
              <div className="mt-2 flex flex-col items-center gap-4">
                {!canRegister && <p className="text-base">{HOME_SIGN_UP_CLOSED}</p>}
                <div className="flex flex-col items-center gap-3 sm:flex-row">
                  {canRegister && (
                    <LinkButton href={route(REGISTER_URL)} size="lg" className="min-w-48">
                      {HOME_SIGN_UP}
                    </LinkButton>
                  )}
                  {canLogin && (
                    <LinkButton href={route(LOGIN_URL)} variant="secondary" size="lg" className="min-w-48">
                      {HOME_SIGN_IN}
                    </LinkButton>
                  )}
                </div>
              </div>
            )}
          </div>
        </PageContentWrapper>
        <Footer />
      </PageWrapper>
    </>
  );
}
