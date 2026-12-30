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
 * The layout of a page of the site that everybody can open: the contact page, the legal pages, an error (#1580). A signed-in person
 * keeps their header, with what they can open. A visitor gets the header with the logo.
 *
 * An error can come without the shared props (maintenance mode, an API address): nobody is signed in then.
 */
export default function SiteLayout({ title, contentWidth, children }: Props) {
  const { auth } = usePage<Partial<InertiaSharedProps>>().props;

  if (auth?.user) {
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
        <PageHeader compact={true} addLinkOnLogo={true} />
        <PageContentWrapper width={contentWidth}>{children}</PageContentWrapper>
        <Footer variant="compact" />
      </PageWrapper>
    </>
  );
}
