import { Link } from '@inertiajs/react';
import type { ModerationCase } from '@knowii/common';
import { MODERATION_CASE_URL, NO_TEXT_TO_PREVIEW, REPORT_REASON_LABELS } from '@knowii/common';
import { Card, RelativeTime, sentence, useAccountTimeZone } from '@/Components/ui';
import { DecisionReasons } from './DecisionReasons';
import { caseDate, caseLine, MODERATION_WORDS, peopleReported } from './moderation-words';

export interface ModerationCaseListProps {
  cases: readonly ModerationCase[];
  communitySlug: string;
  /**
   * The name of the list: "Open reports" or "Closed reports"
   */
  label: string;
  /**
   * The list is loading again (a live update): `aria-busy`
   */
  busy?: boolean;
}

/**
 * The lines of the queue of the team (#1394, reports design 6.4 point 3): a `ul`, one `li` per case, each with a heading
 * whose link opens the case. A line says the kind and the place, the author, the excerpt of the copy as plain text, how
 * many people reported and their reasons in words (or that the team found it), and the age (the full date for a screen
 * reader). A closed line adds the result, in the words of the server, who decided, the rule and the start of the note. It never
 * names who reported.
 */
export function ModerationCaseList({ cases, communitySlug, label, busy = false }: ModerationCaseListProps) {
  const zone = useAccountTimeZone();

  return (
    <ul aria-label={label} aria-busy={busy} className="flex flex-col gap-3">
      {cases.map((moderationCase) => (
        <li key={moderationCase.cuid} className="min-w-0">
          <Card as="article" className="flex flex-col gap-2 p-4">
            <h2 className="text-base font-bold wrap-anywhere">
              <Link
                href={route(MODERATION_CASE_URL, { communitySlug, moderationCase: moderationCase.cuid })}
                data-case-cuid={moderationCase.cuid}
                className="touch-target rounded text-secondary-text underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
              >
                {caseLine(moderationCase)}
              </Link>
            </h2>
            {(moderationCase.content_title || moderationCase.excerpt !== null) && (
              <p className="whitespace-pre-line text-sm wrap-anywhere">
                {/* The space stands between the two texts: each one has its own direction, and a space at the end of a text goes
                    to its other side when the directions differ */}
                {moderationCase.content_title && (
                  <>
                    <span dir="auto" className="font-semibold">{`${moderationCase.content_title}.`}</span>{' '}
                  </>
                )}
                <span dir="auto">{moderationCase.excerpt === '' ? NO_TEXT_TO_PREVIEW : moderationCase.excerpt}</span>
              </p>
            )}
            <p className="flex flex-wrap gap-x-2 text-sm text-muted">
              <span>{moderationCase.source === 'team' ? MODERATION_WORDS.foundByTeam : peopleReported(moderationCase.reports_count)}</span>
              {moderationCase.reasons.length > 0 && (
                <span>{moderationCase.reasons.map((reason) => REPORT_REASON_LABELS[reason]).join(', ')}</span>
              )}
              <span>
                <RelativeTime date={moderationCase.created_at} />
                <span className="sr-only">{`, ${caseDate(moderationCase.created_at, zone)}`}</span>
              </span>
            </p>
            {moderationCase.status !== 'open' && (
              <p className="text-sm">
                <span className="font-semibold">{moderationCase.result}</span>
                {moderationCase.status === 'decided' &&
                  sentence`. Decided by ${moderationCase.decided_by?.name ?? MODERATION_WORDS.deletedMember}`}
              </p>
            )}
            <DecisionReasons decision={moderationCase} short />
          </Card>
        </li>
      ))}
    </ul>
  );
}
