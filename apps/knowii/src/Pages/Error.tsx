import type { ReactNode } from 'react';
import { Head, usePage } from '@inertiajs/react';
import type { Auth } from '@knowii/common';
import { COMMUNITY_URL, DASHBOARD_URL, HOME_URL } from '@knowii/common';
import { FaCompass, FaHourglassHalf, FaLock, FaScrewdriverWrench, FaTriangleExclamation } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import Footer from '@/Components/Footer';
import PageContentWrapper from '@/Components/PageContentWrapper';
import PageHeader from '@/Components/PageHeader';
import PageWrapper from '@/Components/PageWrapper';
import { ERROR_MEMBER_LINK, ERROR_TRY_AGAIN, ERROR_VISITOR_LINK, errorTexts } from '@/Components/Errors/error-texts';
import { buttonClasses, cn, LinkButton, NoAccessPanel, sentence } from '@/Components/ui';

interface Props {
  /**
   * The HTTP status of the answer (App\Support\ErrorPages renders this page)
   */
  status: number;
  /**
   * The name of the instance (APP_NAME)
   */
  instanceName: string;
  /**
   * Where "Try again" goes: an empty text is the address of this page. Null for an error that stays
   */
  tryAgain: string | null;
  /**
   * The community of the address, only for a member of it
   */
  communityOfReader: { name: string; slug: string } | null;
  /**
   * Whether it answers a form, and not the page that a form led to. For LostConnection
   */
  isOfForm?: boolean;
}

// 44 px high on a phone (WCAG 2.5.8), like the other links outside running text. A long name takes more lines
const wayOnClasses = 'h-auto min-h-11 max-w-full py-2 whitespace-normal wrap-anywhere md:min-h-10';

const ICONS: Record<number, ReactNode> = {
  403: <FaLock />,
  404: <FaCompass />,
  419: <FaHourglassHalf />,
  429: <FaHourglassHalf />,
  503: <FaScrewdriverWrench />,
};

/**
 * The error page (#1574): the case in words, one line, and the ways on. A signed-in person gets the normal layout with
 * the header of a member, and a link to their communities. A visitor gets the layout of the public pages and a link to
 * the home page. The shared props are missing when the request never reached the web middleware (maintenance mode, an
 * API address): the page then shows the visitor version. An error that can go away has "Try again" first. A member of the
 * community of the address goes back to it. Reference: https://inertiajs.com/error-handling
 */
export default function ErrorPage({ status, instanceName, tryAgain, communityOfReader }: Props) {
  const auth = usePage<{ auth?: Auth }>().props.auth;
  const signedIn = Boolean(auth?.user);
  const texts = errorTexts(status, instanceName);
  const hasFirst = tryAgain !== null || communityOfReader !== null;

  const panel = (
    <NoAccessPanel
      icon={ICONS[status] ?? <FaTriangleExclamation />}
      title={texts.title}
      reason={texts.reason}
      className="mx-auto mt-6 max-w-3xl"
    >
      <div className="flex max-w-full flex-wrap gap-3">
        {tryAgain !== null && (
          // Not a visit of the application: after a maintenance, the browser needs the files of the new version
          <a href={tryAgain} className={cn(buttonClasses({}), wayOnClasses)}>
            {ERROR_TRY_AGAIN}
          </a>
        )}
        {communityOfReader && (
          <LinkButton href={route(COMMUNITY_URL, { communitySlug: communityOfReader.slug })} className={wayOnClasses}>
            {/* One element: a button puts a space between its parts */}
            <span>{sentence`Go to ${communityOfReader.name}`}</span>
          </LinkButton>
        )}
        <LinkButton href={signedIn ? route(DASHBOARD_URL) : HOME_URL} variant={hasFirst ? 'secondary' : 'primary'} className={wayOnClasses}>
          {signedIn ? ERROR_MEMBER_LINK : ERROR_VISITOR_LINK}
        </LinkButton>
      </div>
    </NoAccessPanel>
  );

  if (signedIn) {
    return (
      <AppLayout
        browserPageTitle={texts.title}
        breadcrumbItems={[{ label: texts.title }]}
        breadcrumbHome={breadcrumbHome()}
        titleInContent
        contentWidth="form"
      >
        {panel}
      </AppLayout>
    );
  }

  return (
    <>
      <Head title={texts.title} />

      <PageWrapper>
        <PageHeader
          compact={true}
          addLinkOnLogo={true}
          showDashboardButton={false}
          showLogoutButton={false}
          showLoginButton={false}
          showRegisterButton={false}
        />

        <PageContentWrapper width="form">
          {panel}
          <Footer variant="compact" />
        </PageContentWrapper>
      </PageWrapper>
    </>
  );
}
