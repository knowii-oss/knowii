import type { ReactElement, ReactNode } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import {
  API_TOKENS_URL,
  DASHBOARD_URL,
  HOME_URL,
  LOGIN_URL,
  LOGOUT_URL,
  LONG_TOAST_LIFE,
  MY_EVENTS_URL,
  MY_PROGRAMS_URL,
  NOTIFICATIONS_URL,
  REGISTER_URL,
  removeWhatIsKeptOfAccount,
  USER_NOTIFICATIONS_URL,
  USER_PROFILE_URL,
  USER_REPORTS_URL,
  useAppData,
  useTypedPage,
} from '@knowii/common';
import type { ToastMessage } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { FaBars, FaBell, FaHome, FaKey, FaRegCalendar, FaRegFlag, FaRegClock, FaSignOutAlt, FaUser } from 'react-icons/fa';
import { FaRoute } from 'react-icons/fa6';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import PageHeader from '@/Components/PageHeader';
import ApplicationMark from '@/Components/ApplicationMark';
import Footer from '@/Components/Footer';
import MainMenu from '@/Components/MainMenu';
import { useActiveCatchUp } from '@/Components/Notifications/catch-up-state';
import { NotificationBell } from '@/Components/Notifications/NotificationBell';
import { NotificationsProvider } from '@/Components/Notifications/NotificationsProvider';
import { TabTitle } from '@/Components/Notifications/TabTitle';
import { TimeZoneAsk } from '@/Components/TimeZone/TimeZoneAsk';
import PageContentWrapper, { type PageContentWidth } from '@/Components/PageContentWrapper';
import PageWrapper from '@/Components/PageWrapper';
import { VisitorProvider } from '@/Components/Reader/Reader';
import PageTitle from '@/Components/PageTitle';
import type { BreadcrumbItem } from '@/Components/ui';
import {
  AccountTimeZoneProvider,
  Avatar,
  Button,
  cn,
  Drawer,
  DropdownMenu,
  DropdownMenuItem,
  dropdownMenuItemClasses,
  ErrorBoundary,
  getInitials,
  isCurrentUrl,
  letThePageGo,
  LinkButton,
  NavItem,
} from '@/Components/ui';
import { TitleBarEndContext } from './title-bar-end';
import { visitInWords } from '@/visit-action';

interface Props {
  browserPageTitle: string;
  breadcrumbItems?: BreadcrumbItem[];
  breadcrumbHome?: BreadcrumbItem;
  pageActions?: ReactElement | null;
  /**
   * The page shows its own title at the top of its content. On a phone, the title bar then does not repeat it (#1873)
   */
  titleInContent?: boolean;
  /**
   * wide (default): the full page frame, for lists, grids and community pages. form: a narrower centered column, for
   * the settings pages (#1264), so that forms do not stretch over a large screen.
   */
  contentWidth?: PageContentWidth;
  /**
   * For a chat (#1582): on a small screen (under md), the page is as high as the screen, the content takes the height that
   * is left, and the footer does not show. The page then gives a way to the links of the footer that its readers need.
   */
  fillsScreen?: boolean;
  children: ReactNode;
}

export default function AppLayout(props: Props) {
  const page = useTypedPage();
  const route = useRoute();
  const user = page.props.auth.user;
  // Nobody is signed in: a visitor reads the public spaces (#1387)
  const isVisitor = !user;
  // A visitor has no start page: "Home" goes to the home page of the site (#1485). A member has "Home" in the header: on a phone, the
  // path does not repeat it (#1580)
  const breadcrumbHome = props.breadcrumbHome && { ...props.breadcrumbHome, ...(isVisitor ? { href: HOME_URL } : { wideOnly: true }) };
  const steps = props.breadcrumbItems ?? [];

  const [mainMenuVisible, setMainMenuVisible] = useState(false);
  // React renders again with the element before the browser paints: the bar never shows without the button of its end
  const [titleBarEnd, setTitleBarEnd] = useState<HTMLElement | null>(null);
  const pageActions = props.pageActions ?? null;
  const titleBar = useMemo(() => ({ end: titleBarEnd, actions: pageActions }), [titleBarEnd, pageActions]);
  // The "Catch up" entry of the user menu shows while the card has a date, until the member clears it (#1476)
  const catchUpSince = useActiveCatchUp(page.props.catchUp?.since);

  // The texts that the account did not send (#1622) and its places in films (#1937) leave the browser with it, when the log out starts: a log out that a
  // page stops before it starts (the question of LeaveGuard, #1421) keeps them, and the same log out sent again after
  // "Discard" removes them
  const userCuid = user?.cuid;
  const logoutPath = new URL(route(LOGOUT_URL), window.location.origin).pathname;
  useEffect(() => {
    if (!userCuid) {
      return;
    }
    let loggingOut = false;
    const stops = [
      router.on('start', (event) => {
        const { visit } = event.detail;
        if (visit.method === 'post' && visit.url.pathname === logoutPath) {
          loggingOut = true;
          removeWhatIsKeptOfAccount(userCuid);
        }
      }),
      // The answer of "Log out" loads the next page in full. The session is over: no question of the browser holds the page (#1595)
      router.on('location', () => {
        if (loggingOut) {
          letThePageGo();
        }
      }),
    ];
    return () => stops.forEach((stop) => stop());
  }, [userCuid, logoutPath]);

  // A message flashed by a redirect of the server (for example the link of an invitation, #1242) shows as a toast
  const { showToast } = useAppData();
  const flashMessage = page.props.jetstream.flash?.banner;
  const flashStyle = page.props.jetstream.flash?.bannerStyle;
  // A long message, for example of a join that hid the person (#1396), stays until the person closes it
  const flashSticky = page.props.jetstream.flash?.bannerSticky === true;
  // A link under the message, for example to the setting that it names (#1795)
  const flashAction = page.props.jetstream.flash?.bannerAction;
  // Once per page: React runs effects twice in development (StrictMode)
  const shownFlash = useRef<string | null>(null);
  useEffect(() => {
    if (flashMessage && shownFlash.current !== flashMessage) {
      shownFlash.current = flashMessage;
      const severity = flashStyle === 'danger' ? 'error' : (flashStyle ?? 'success');
      const message: ToastMessage = flashSticky
        ? { severity, summary: flashMessage, sticky: true }
        : { severity, summary: flashMessage, life: LONG_TOAST_LIFE };
      showToast(flashAction ? { ...message, action: { label: flashAction.label, href: flashAction.href } } : message);
    }
  }, [flashMessage, flashStyle, flashSticky, flashAction, showToast]);

  const layout = (
    <>
      <TabTitle title={props.browserPageTitle} />

      <PageWrapper fillsScreen={props.fillsScreen}>
        <PageHeader
          compact={true}
          addLinkOnLogo={true}
          showRegisterButton={false}
          showLoginButton={false}
          showDashboardButton={false}
          showLogoutButton={false}
          memberHome={isVisitor ? undefined : { isOpen: isCurrentUrl(route(DASHBOARD_URL), page.url) }}
        >
          {isVisitor ? (
            // A visitor has no menu and no dashboard: the way in, and the theme switch of the header
            <>
              <LinkButton href={route(LOGIN_URL)} variant="secondary" className="max-md:h-11 max-md:px-3">
                Sign in
              </LinkButton>
              <LinkButton href={route(REGISTER_URL)} className="max-md:h-11 max-md:px-3">
                Sign up
              </LinkButton>
            </>
          ) : (
            <>
              {/* The bell of the notifications: members only, so a visitor opens no connection (#1484) */}
              <NotificationBell />

              {/* MAIN menu */}
              <Button
                variant="secondary"
                iconOnly
                className="max-md:size-11"
                aria-label="Open the main menu"
                aria-expanded={mainMenuVisible}
                onClick={() => setMainMenuVisible(true)}
              >
                <FaBars aria-hidden="true" />
              </Button>
              <Drawer
                open={mainMenuVisible}
                onClose={() => setMainMenuVisible(false)}
                title={
                  <>
                    <ApplicationMark className="w-8" />
                    Menu
                  </>
                }
              >
                <MainMenu
                  entries={[
                    { label: 'Dashboard', href: route(DASHBOARD_URL), icon: <FaHome /> },
                    ...(page.props.hasPrograms
                      ? [{ label: PROGRAM_WORDS.yourPrograms, href: route(MY_PROGRAMS_URL), icon: <FaRoute /> }]
                      : []),
                  ]}
                  currentUrl={page.url}
                  onNavigate={() => setMainMenuVisible(false)}
                />
              </Drawer>

              {/* USER menu */}
              <DropdownMenu
                // The button shows the initials without a picture, and when the picture cannot load: its name holds them.
                // Not in parentheses: axe and WCAG 2.5.3 do not count such a part of a name
                label={`Open the user menu, ${getInitials(user?.name)}`}
                trigger={<Avatar name={user?.name} imageUrl={user?.avatar_url} size="md" />}
                triggerClassName="justify-center rounded-full max-md:size-11"
                header={
                  <div className="flex items-center gap-3">
                    <Avatar name={user?.name} imageUrl={user?.avatar_url} size="lg" />
                    <div className="min-w-0">
                      <p dir="auto" className="truncate font-bold">
                        {user?.name}
                      </p>
                      <p className="truncate text-xs text-muted">{user?.email}</p>
                    </div>
                  </div>
                }
              >
                {catchUpSince && (
                  <DropdownMenuItem>
                    <NavItem
                      href={route(NOTIFICATIONS_URL)}
                      preserveState={true}
                      current={isCurrentUrl(route(NOTIFICATIONS_URL), page.url)}
                      icon={<FaRegClock />}
                      className={dropdownMenuItemClasses}
                    >
                      Catch up
                    </NavItem>
                  </DropdownMenuItem>
                )}
                {/* "My events" (#1515): the events that the member answered and the ones they host, in all their communities */}
                <DropdownMenuItem>
                  <NavItem
                    href={route(MY_EVENTS_URL)}
                    preserveState={true}
                    current={isCurrentUrl(route(MY_EVENTS_URL), page.url)}
                    icon={<FaRegCalendar />}
                    className={dropdownMenuItemClasses}
                  >
                    My events
                  </NavItem>
                </DropdownMenuItem>
                {/* "Your reports" (#1394): the reports that the member sent, and the decisions about their content */}
                <DropdownMenuItem>
                  <NavItem
                    href={route(USER_REPORTS_URL)}
                    preserveState={true}
                    current={isCurrentUrl(route(USER_REPORTS_URL), page.url)}
                    icon={<FaRegFlag />}
                    className={dropdownMenuItemClasses}
                  >
                    Your reports
                  </NavItem>
                </DropdownMenuItem>
                <DropdownMenuItem>
                  <NavItem
                    href={route(USER_PROFILE_URL)}
                    preserveState={true}
                    current={isCurrentUrl(route(USER_PROFILE_URL), page.url)}
                    icon={<FaUser />}
                    className={dropdownMenuItemClasses}
                  >
                    Edit profile
                  </NavItem>
                </DropdownMenuItem>
                <DropdownMenuItem>
                  <NavItem
                    href={route(USER_NOTIFICATIONS_URL)}
                    preserveState={true}
                    current={isCurrentUrl(route(USER_NOTIFICATIONS_URL), page.url)}
                    icon={<FaBell />}
                    className={dropdownMenuItemClasses}
                  >
                    Notification settings
                  </NavItem>
                </DropdownMenuItem>
                {page.props.jetstream.hasApiFeatures && (
                  <DropdownMenuItem>
                    <NavItem
                      href={route(API_TOKENS_URL)}
                      preserveState={true}
                      current={isCurrentUrl(route(API_TOKENS_URL), page.url)}
                      icon={<FaKey />}
                      className={dropdownMenuItemClasses}
                    >
                      API tokens
                    </NavItem>
                  </DropdownMenuItem>
                )}
                <DropdownMenuItem>
                  <NavItem
                    href={route(LOGOUT_URL)}
                    method="post"
                    as="button"
                    onStart={visitInWords('sign you out')}
                    icon={<FaSignOutAlt />}
                    className={dropdownMenuItemClasses}
                  >
                    Log out
                  </NavItem>
                </DropdownMenuItem>
              </DropdownMenu>
            </>
          )}
        </PageHeader>

        {/* The question about the time zone (#1476): members only, a plain region, never a dialog */}
        {!isVisitor && <TimeZoneAsk />}

        {(breadcrumbHome || steps.length > 0 || pageActions) && (
          <div
            data-slot="title-bar"
            className={cn(
              'border-b border-border bg-surface',
              // Only the title of the page, which its content shows too: on a phone the bar stays for a control at its end ("Spaces")
              !isVisitor && steps.length < 2 && !pageActions && 'max-md:not-has-[[data-slot=title-bar-end]>*]:hidden',
            )}
          >
            <div className="page-container py-3 max-md:py-0">
              <PageTitle
                breadcrumbItems={steps}
                home={breadcrumbHome}
                pageActions={pageActions}
                titleInContent={props.titleInContent}
                endRef={setTitleBarEnd}
              />
            </div>
          </div>
        )}

        <PageContentWrapper width={props.contentWidth} fillsScreen={props.fillsScreen}>
          {/* A failing page keeps the header, the navigation and the footer; a visit to another URL clears the error */}
          <TitleBarEndContext value={titleBar}>
            <ErrorBoundary resetKey={page.url}>{props.children}</ErrorBoundary>
          </TitleBarEndContext>
        </PageContentWrapper>

        {props.fillsScreen ? (
          <div className="max-md:hidden">
            <Footer />
          </div>
        ) : (
          <Footer />
        )}
      </PageWrapper>
    </>
  );

  return (
    <VisitorProvider value={isVisitor}>
      <AccountTimeZoneProvider value={user?.time_zone ?? null}>
        {/* The bell number, the tab title, the pop-up and the live region share one provider: members only (#1484, #1476) */}
        {isVisitor ? layout : <NotificationsProvider userCuid={user?.cuid ?? ''}>{layout}</NotificationsProvider>}
      </AccountTimeZoneProvider>
    </VisitorProvider>
  );
}
