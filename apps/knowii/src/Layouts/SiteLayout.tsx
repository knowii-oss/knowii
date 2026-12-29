import type { ReactNode } from 'react';
import { Head, usePage } from '@inertiajs/react';
import type { InertiaSharedProps } from '@knowii/common';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import Footer from '@/Components/Footer';
import PageContentWrapper, { type PageContentWidth } from '@/Components/PageContentWrapper';
import PageHeader from '@/Components/PageHeader';
import PageWrapper from '@/Components/PageWrapper';
import AppLayout from './AppLayout';

interface Props {
  /**
   * The name of the page, in the tab and in the path. The content shows it as its title
   */
  title: string;
  contentWidth?: PageContentWidth;
  children: ReactNode;
}

/**
 * The layout of a page of the site that everybody can open: the contact page, the legal pages, an error (#1580). A member
 * keeps their header, with the way home. A visitor gets the header with the logo, and so does a person who did not verify
 * their address yet: the pages of the header would send them to the check of the address.
 *
 * An error can come without the shared props (maintenance mode, an API address): nobody is signed in then.
 */
export default function SiteLayout({ title, contentWidth, children }: Props) {
  const { auth, jetstream } = usePage<Partial<InertiaSharedProps>>().props;
  const user = auth?.user;
  const isMember = Boolean(user) && !(jetstream?.hasEmailVerification && user?.email_verified_at === null);

  if (isMember) {
    return (
      <AppLayout
        browserPageTitle={title}
        breadcrumbItems={[{ label: title }]}
        breadcrumbHome={breadcrumbHome()}
        titleInContent
        {...(contentWidth && { contentWidth })}
      >
        {children}
      </AppLayout>
    );
  }

  return (
    <>
      <Head title={title} />

      <PageWrapper>
        <PageHeader
          compact={true}
          addLinkOnLogo={true}
          showDashboardButton={false}
          showLogoutButton={false}
          showLoginButton={false}
          showRegisterButton={false}
        />
        <PageContentWrapper width={contentWidth}>{children}</PageContentWrapper>
        <Footer variant="compact" />
      </PageWrapper>
    </>
  );
}
