import type { PropsWithChildren } from 'react';
import AuthenticationCardLogo from '@/Components/AuthenticationCardLogo';
import { MAIN_CONTENT_ID, SkipLink } from '@/Components/SkipLink';
import { Card, PageHeading, ThemeToggle } from '@/Components/ui';

interface Props {
  /**
   * What the person does here: the title of the page, at the top of the card
   */
  title: string;
}

/**
 * The frame of the pages of the sign-in, without the bars of the application: the logo, then a card with the title of the page
 */
export default function AuthenticationCard({ title, children }: PropsWithChildren<Props>) {
  return (
    <>
      <SkipLink />
      <main className="relative flex flex-col items-center px-0 pt-6 large-text:pt-18 sm:justify-center sm:px-4 sm:pt-16">
        <ThemeToggle className="absolute top-4 right-4 max-md:size-11" />
        <div className="flex w-48 max-w-full justify-center sm:w-60">
          <AuthenticationCardLogo />
        </div>

        <Card
          as="div"
          id={MAIN_CONTENT_ID}
          className="mt-6 w-full overflow-hidden rounded-none border-x-0 px-6 py-6 outline-none large-text:px-[16px] sm:max-w-md sm:rounded-xl sm:border-x"
        >
          <PageHeading className="mb-4">{title}</PageHeading>
          {children}
        </Card>
      </main>
    </>
  );
}
