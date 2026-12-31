import { useTypedPage } from '@knowii/common';

import { PageHeading } from '@/Components/ui';
import SiteLayout from '@/Layouts/SiteLayout';
import { PAGE_NAMES } from '@/page-names';

/**
 * The contact page shows the contact address of the instance (#1653), from the shared prop `instance`. The route answers
 * 404 when the instance gives no address.
 */
export default function ContactPage() {
  const contactEmail = useTypedPage().props.instance?.contactEmail ?? '';

  return (
    <SiteLayout title={PAGE_NAMES.contact}>
      <div className="flex flex-col items-center">
        <div className="prose dark:prose-invert mt-6 w-full max-w-none overflow-hidden rounded-xl border border-border bg-surface p-6 large-text:px-[12px] prose-a:text-primary prose-a:underline-offset-4 md:w-3/4 md:p-8 xl:w-1/2">
          <PageHeading className="not-prose mb-4">{PAGE_NAMES.contact}</PageHeading>
          {contactEmail !== '' && (
            <>
              You can contact us at the following address: <a href={`mailto:${contactEmail}`}>{contactEmail}</a>
            </>
          )}
        </div>
      </div>
    </SiteLayout>
  );
}
