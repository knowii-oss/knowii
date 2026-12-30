import type { PropsWithChildren } from 'react';
import { Link } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { DASHBOARD_URL, HOME_URL, LOGOUT_URL, removeWhatIsKeptOfAccount } from '@knowii/common';
import { FaSignOutAlt } from 'react-icons/fa';
import ApplicationMark from '@/Components/ApplicationMark';
import ApplicationName from '@/Components/ApplicationName';
import { cn, LinkButton, ThemeToggle } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';
import { visitInWords } from '@/visit-action';

interface Props {
  compact: boolean;
  /**
   * The logo is the link to the home page of the site
   */
  addLinkOnLogo: boolean;
  /**
   * The way home of a member (#1580): the logo is the link to their start page, in the place of the one to the home page of the
   * site, and the theme is in their user menu. `isOpen`: the start page is the open page
   */
  memberHome?: { isOpen: boolean } | undefined;
  showLogoutButton?: boolean;
  /**
   * The signed-in account: "Log out" removes the texts that it did not send from the browser (#1622)
   */
  accountCuid?: string | null | undefined;
}

// The mark stays in line with the content: the room of the target around it goes over the edge
const markTarget = 'max-md:-mx-2 max-md:flex max-md:min-h-11 max-md:min-w-11 max-md:items-center max-md:px-2';

export default function PageHeader(props: PropsWithChildren<Props>) {
  const route = useRoute();
  const { memberHome } = props;
  // The way home is a part of the navigation: in the bar of a page, the logo and the controls are one landmark
  const Bar = props.compact ? 'nav' : 'div';
  const Controls = props.compact ? 'div' : 'nav';

  const compactLogoAndMark = (
    <div
      className={cn(
        'flex h-full min-w-0 flex-row items-center gap-2',
        // With large text, a word that has no room beside the mark goes to a second line, which does not show: whole, or not at all
        memberHome && 'max-md:h-7 max-md:flex-wrap max-md:overflow-hidden',
      )}
    >
      {/* The mark matches the height of the letters of the name */}
      <ApplicationMark className="w-7 shrink-0 md:w-8" />
      {/* A member reads where the mark goes (#1580). The start page itself keeps the name of the site */}
      {memberHome && !memberHome.isOpen && <span className="text-base font-bold md:hidden">{PAGE_NAMES.home}</span>}
      {/* Hide the name when the screen is too small in compact mode.
          The viewBox is cropped to the letters (y 143 to 405 of 512): centering the boxes then centers the letters on the mark */}
      <ApplicationName
        viewBox="0 140 1132 268"
        className={cn(
          'md:block md:w-36',
          !memberHome && 'hidden sm:block sm:w-32',
          memberHome && (memberHome.isOpen ? 'w-24 sm:w-32' : 'hidden'),
        )}
      />
    </div>
  );

  // The same proportions as the compact header, larger: the mark matches the height of the letters of the name, on the
  // same line, and the viewBox of the name is cropped to its letters so that the centers match
  const normalLogoAndMark = (
    <div className="flex h-full max-w-full flex-row items-center gap-3">
      <ApplicationMark className="w-9 shrink-0 md:w-10 lg:w-13" />
      <ApplicationName viewBox="0 140 1132 268" className="w-40 max-w-full min-w-0 md:w-44 lg:w-56" />
    </div>
  );

  const logoAndMark = props.compact ? compactLogoAndMark : normalLogoAndMark;

  return (
    <header className="border-b border-border bg-well">
      {/* The same frame as the content (page-container, #1264): the logo lines up with the page on wide screens */}
      <Bar
        aria-label={props.compact ? 'Main' : undefined}
        className={cn(
          'page-container flex flex-col flex-wrap items-center sm:justify-center md:flex-row md:justify-between',
          // On a phone, a bar of 52 px around targets of 44 px (#1873)
          props.compact ? 'flex-row justify-between gap-3 py-3 max-md:py-1 sm:justify-between' : 'py-4 md:py-6',
          // The room of the target around the last control goes over the edge, as the one of the mark
          memberHome ? 'max-md:justify-end max-md:gap-2 max-sm:pr-3' : props.compact && 'max-md:flex-nowrap',
        )}
      >
        {memberHome ? (
          // With large text, "Home" makes room for the controls first: the mark alone counts for the row. A control that has no
          // room then goes to a second row, and the page does not get wider than the window (#1580)
          <div className="max-md:min-w-0 max-md:grow max-md:basis-7">
            <Link
              href={route(DASHBOARD_URL)}
              // On the start page itself, the link keeps the focus
              preserveState={memberHome.isOpen}
              // Both words that can show, "Home" and the name of the logo, are in the name
              aria-label="Knowii home"
              aria-current={memberHome.isOpen ? 'page' : undefined}
              // As wide as what shows: the word that has no room would else hold the width
              className={cn('rounded-lg max-md:w-fit max-md:max-w-[calc(100%+1rem)]', markTarget)}
            >
              {logoAndMark}
            </Link>
          </div>
        ) : props.addLinkOnLogo ? (
          <a href={HOME_URL} aria-label="Knowii home page" className={cn('rounded-lg', props.compact && markTarget)}>
            {logoAndMark}
          </a>
        ) : (
          logoAndMark
        )}

        <Controls
          aria-label={props.compact ? undefined : 'Main'}
          className={cn(
            'flex flex-row flex-wrap items-center justify-center gap-3',
            props.compact ? 'max-md:gap-2' : 'mt-6 md:mt-0',
            // Each control is in the row of the bar
            memberHome && 'max-md:contents',
          )}
        >
          {!memberHome && <ThemeToggle className={cn(props.compact && 'max-md:size-11')} />}
          {props.showLogoutButton && (
            <LinkButton
              href={route(LOGOUT_URL)}
              method="post"
              onStart={visitInWords('sign you out')}
              variant="secondary"
              size={props.compact ? 'md' : 'lg'}
              iconOnly
              aria-label="Log out"
              onClick={() => {
                if (props.accountCuid) {
                  removeWhatIsKeptOfAccount(props.accountCuid);
                }
              }}
            >
              <FaSignOutAlt aria-hidden="true" />
            </LinkButton>
          )}

          {props.children}
        </Controls>
      </Bar>
    </header>
  );
}
