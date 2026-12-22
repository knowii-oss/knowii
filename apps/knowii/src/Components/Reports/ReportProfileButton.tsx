import type { MemberProfile } from '@knowii/common';
import { FaFlag } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import type { ReportTarget } from './report-context';
import { useReport } from './report-context';
import { REPORT_WORDS } from './report-words';

/**
 * "Report" on the page of a member (#1394, reports design 6.1), next to "Block": the same dialog as the other items. It
 * shows nothing when the reader cannot report the profile.
 */
export function ReportProfileButton({ member }: { member: Pick<MemberProfile, 'cuid' | 'name' | 'username'> }) {
  const { canReport, report } = useReport();
  const target: ReportTarget = { kind: 'profile', cuid: member.cuid, author: { name: member.name, username: member.username } };
  if (!canReport(target)) {
    return null;
  }
  return (
    <Button variant="ghost" size="sm" onClick={(event) => report(target, event.currentTarget)}>
      <FaFlag aria-hidden="true" />
      {REPORT_WORDS.report}
    </Button>
  );
}
