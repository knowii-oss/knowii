import type { ReactNode } from 'react';
import { useId } from 'react';
import { Link } from '@inertiajs/react';
import type { FooterLink } from '@knowii/common';
import {
  buildFooterLinkGroups,
  COMMUNITY_ABOUT_URL,
  COMMUNITY_SETTINGS_URL,
  DASHBOARD_URL,
  EMAIL_VERIFICATION_NOTICE_URL,
  HOME_URL,
  LOGIN_URL,
  MY_EVENTS_URL,
  SOCIAL_MEDIA_LINK_NAMES,
  USER_NOTIFICATIONS_URL,
  USER_PROFILE_URL,
  USER_REPORTS_URL,
  useTypedPage,
} from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { TEAM_SECTION_ID } from '@/Components/Communities/membership-texts';
import { SiteLink, siteLinkKey } from '@/Components/SiteLink';
import { FormattingHelp, PageHeading } from '@/Components/ui';
import SiteLayout from '@/Layouts/SiteLayout';
import { opensMemberPages } from '@/member-account';
import { PAGE_NAMES } from '@/page-names';

const linkClasses = 'touch-target underline underline-offset-2 wrap-anywhere';

interface Props {
  // WARNING: aligned with HelpController.php
  /**
   * The address of the community of a person with exactly one shared community
   */
  onlyCommunitySlug: string | null;
  /**
   * The person can open the settings of a shared community: the owner, an admin, or a moderator with a right that has a part there
   */
  runsCommunity: boolean;
}

function Part({ title, children }: { title: string; children: ReactNode }) {
  const id = useId();
  return (
    <section aria-labelledby={id} className="flex flex-col gap-2 border-t border-border pt-6">
      <h2 id={id} className="text-lg font-extrabold">
        {title}
      </h2>
      {children}
    </section>
  );
}

/**
 * A link on a line of its own: it is 44 px high for a finger, and the lines of the text above keep their height
 */
function Way({ href, children }: { href: string; children: ReactNode }) {
  return (
    <div>
      <Link className={linkClasses} href={href}>
        {children}
      </Link>
    </div>
  );
}

function Links({ links }: { links: readonly FooterLink[] }) {
  return (
    <ul className="flex flex-wrap gap-x-6 gap-y-1">
      {links.map((link) => (
        <li key={siteLinkKey(link)}>
          <SiteLink link={link} className={linkClasses} />
        </li>
      ))}
    </ul>
  );
}

function Place({ name, children }: { name: string; children: ReactNode }) {
  return (
    <div className="grid gap-x-6 sm:grid-cols-[14rem_minmax(0,1fr)]">
      <dt className="font-bold">{name}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/**
 * Who answers which question, and where things are (#1580). For everybody, also without an account. Each link opens for its reader:
 * `tests/Fixtures/help-links.json` has them for each kind of person, `Help.spec.tsx` compares them with the page, and
 * `HelpPageTest.php` opens each one.
 *
 * The page names no community, so that a person can show it to somebody who helps them. It says nothing about prices or plans.
 */
export default function HelpPage({ onlyCommunitySlug, runsCommunity }: Props) {
  const { props } = useTypedPage();
  const route = useRoute();
  const { instance, legalPages, communityCount = 0 } = props;
  const isMember = opensMemberPages(props);
  const isVisitor = !props.auth?.user;
  const inCommunity = isMember && communityCount > 0;
  const community = inCommunity && onlyCommunitySlug ? { communitySlug: onlyCommunitySlug } : null;

  // A person who is no member of a community has no "Report" in the menu of a public text: the way of the site is here
  const groups = buildFooterLinkGroups(instance, legalPages, !inCommunity);
  const linksOf = (title: string) => groups.find((group) => group.title === title)?.links ?? [];
  const legalLinks = linksOf('Legal');
  // Without a legal text, the only link of the group is the way to report: it goes with the address of the site
  const hasLegalPages = (legalPages ?? []).length > 0;
  const siteLinks: FooterLink[] = [
    ...(instance?.footerLinks ?? []),
    ...(instance?.socialLinks ?? []).map(({ property, href }) => ({ label: SOCIAL_MEDIA_LINK_NAMES[property], href })),
  ];

  return (
    <SiteLayout title={PAGE_NAMES.help} contentWidth="form">
      <PageHeading className="mb-2">{PAGE_NAMES.help}</PageHeading>
      <p className="mb-6 text-muted">
        {isMember ? 'Who answers your question, and where things are.' : 'How to take part, and who answers your question.'}
      </p>

      <div className="flex flex-col gap-6">
        {isVisitor && (
          <Part title="Take part in a community">
            <p>
              Open the link that you got from the community: it shows how to join. No link? Ask a person of that community for one. If you
              have an account, sign in first.
            </p>
            <Way href={route(LOGIN_URL)}>Sign in</Way>
          </Part>
        )}

        {!isVisitor && !isMember && (
          <Part title="Verify your email address">
            <p>Open the link in the email that we sent you. Then your account is ready. No email? The next page can send it again.</p>
            <Way href={route(EMAIL_VERIFICATION_NOTICE_URL)}>Email verification</Way>
            <p>Is the address wrong? Change it in your account settings.</p>
            <Way href={route(USER_PROFILE_URL)}>{PAGE_NAMES.account}</Way>
          </Part>
        )}

        {inCommunity && (
          <Part title="A question about a community">
            <p>
              Its team knows its spaces, its events and what you can open there.
              {!community && ' Open the community, then "See the team".'} If you cannot write to one of them, ask your question in a space.
            </p>
            {community ? (
              <Way href={`${route(COMMUNITY_ABOUT_URL, community)}#${TEAM_SECTION_ID}`}>See the team of your community</Way>
            ) : (
              <Way href={route(DASHBOARD_URL)}>Go to your communities</Way>
            )}
          </Part>
        )}

        {isMember && (
          <Part title="Where things are">
            <dl className="flex flex-col gap-4">
              <Place name="Emails and notifications">
                Choose when emails come, pause them or stop them.
                {inCommunity && ' Choose what you hear about from each space.'}
                <Way href={route(USER_NOTIFICATIONS_URL)}>{PAGE_NAMES.notificationSettings}</Way>
              </Place>
              <Place name="Your name, picture, email address and password">
                Change them, or delete your account.
                <Way href={route(USER_PROFILE_URL)}>{PAGE_NAMES.account}</Way>
              </Place>
              <Place name={FIRST_STEPS_WORDS.start.join}>{FIRST_STEPS_WORDS.start.joinText}</Place>
              <Place name={FIRST_STEPS_WORDS.start.create}>
                {`${FIRST_STEPS_WORDS.start.createText} Press "${FIRST_STEPS_WORDS.start.createButton}" on the page "${PAGE_NAMES.home}".`}
                <Way href={route(DASHBOARD_URL)}>{PAGE_NAMES.home}</Way>
              </Place>
              {inCommunity && (
                <>
                  <Place name="Direct messages">
                    {
                      'Write to one member or to a small group: open the community, then "Messages". On a phone, press "Spaces" first. A community can turn them off.'
                    }
                  </Place>
                  <Place name="Events">
                    A community has its events in its spaces. Here are the ones that you answered with "Yes" or "Replay only", and the ones
                    that you host, from all your communities.
                    <Way href={route(MY_EVENTS_URL)}>{PAGE_NAMES.events}</Way>
                  </Place>
                  <Place name="Report something">
                    {
                      'Open the menu with three dots beside the post, the comment, the message or the event. Then press "Report this post", "Report this comment" and so on. For a person, open their page and press "Report". You find the result here.'
                    }
                    <Way href={route(USER_REPORTS_URL)}>{PAGE_NAMES.reports}</Way>
                  </Place>
                </>
              )}
              {inCommunity && runsCommunity && (
                <Place name="Run your community">
                  Its spaces, its members and the invitations: the settings show what your role can change.
                  {community ? (
                    <Way href={route(COMMUNITY_SETTINGS_URL, community)}>Settings of your community</Way>
                  ) : (
                    ' Open the community, then "Settings". On a phone, press "Spaces" first.'
                  )}
                </Place>
              )}
            </dl>
          </Part>
        )}

        {isMember && (
          <Part title="Bold words, lists and links in a text">
            <p>
              The buttons above a text write these marks for you, and "Preview" shows the result. On a phone, first press "Formatting and
              preview", the letter A under the text.
            </p>
            <FormattingHelp mentions={inCommunity} videos plain />
          </Part>
        )}

        <Part title="A question about this site">
          <p>
            {instance?.operator ? (
              <>
                <span dir="auto">{instance.operator}</span> runs this site.
              </>
            ) : (
              'The people who run this site answer it.'
            )}{' '}
            {instance?.contactEmail ? 'Write to this address:' : 'This site gives no address to write to.'}
          </p>
          {instance?.contactEmail && (
            <div>
              <a className={linkClasses} href={`mailto:${instance.contactEmail}`}>
                {instance.contactEmail}
              </a>
            </div>
          )}
          {!hasLegalPages && legalLinks.length > 0 && <Links links={legalLinks} />}
          {siteLinks.length > 0 && <Links links={siteLinks} />}
        </Part>

        {hasLegalPages && (
          <Part title="Rules and privacy">
            <Links links={legalLinks} />
          </Part>
        )}

        <Part title="The software behind this site">
          <p>
            This site runs on Knowii. Knowii is open source: everybody can read its code, change it and run it on a server of their own.
          </p>
          <Links links={[{ label: 'What Knowii is', path: HOME_URL }, ...linksOf('Product'), ...linksOf('Open source')]} />
        </Part>
      </div>
    </SiteLayout>
  );
}
