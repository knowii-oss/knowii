import type { ReactNode } from 'react';
import type { AccessGroup, AccessGroupMember, AccessReason, CommunityRole, OwnAccess } from '@knowii/common';
import { accessEndInWords, isolate, MAX_ENDED_ACCESS_REASONS } from '@knowii/common';
import { FaChevronDown, FaKey } from 'react-icons/fa6';
import { Card, CardBody, CardHeader, cn, ConfirmDialog, sentence, useAccountTimeZone } from '@/Components/ui';

/**
 * The reasons for access, in words (#1452, ADR 0088, design 4.5). The server leaves out what the reader may not see
 */
function useDay(): (iso: string) => string {
  const timeZone = useAccountTimeZone() ?? undefined;
  return (iso) => new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone });
}

/** For the people who manage the members */
export function reasonWords(reason: AccessReason): string {
  const giver = reason.granted_by ? isolate(reason.granted_by.name) : null;
  switch (reason.kind) {
    case 'manual':
      // No giver: the account is gone, or the group was given before the reasons were kept (the note says so)
      return giver ? `Added by ${giver}` : 'Given by the team';
    case 'invitation':
      return giver ? `By an invitation of ${giver}` : 'By an invitation';
    case 'invite_link':
      return reason.invite_link ? `By the invite link "${isolate(reason.invite_link.name)}"` : 'By an invite link';
    case 'new_member':
      return 'As a new member';
    case 'rule':
      return `From their account at ${reason.account ?? 'the sign-in provider'}`;
    case 'other':
      return 'By another way';
  }
}

/** For the person */
function ownReasonWords(reason: AccessReason): string {
  switch (reason.kind) {
    case 'manual':
      return 'The team gave it to you';
    case 'new_member':
      return 'You got it when you joined';
    case 'rule':
      return `From your account at ${reason.account ?? 'the sign-in provider'}`;
    default:
      return reasonWords(reason);
  }
}

function Reason({ words, reason }: { words: string; reason: AccessReason }) {
  const zone = useAccountTimeZone();
  const day = useDay();
  return (
    <li className="wrap-anywhere">
      {words}
      {reason.starts_at && (
        <span className="text-muted">
          , <span className="whitespace-nowrap">{day(reason.starts_at)}</span>
        </span>
      )}
      {reason.ends_at && (
        <>
          {reason.starts_at && ','} <span className="whitespace-nowrap">until {accessEndInWords(reason.ends_at, zone)}</span>
        </>
      )}
      {reason.note && (
        <span dir="auto" className="block text-muted">
          {reason.note}
        </span>
      )}
    </li>
  );
}

const listClasses = (count: number) => (count > 1 ? 'flex list-disc flex-col gap-1 pl-4 text-sm marker:text-muted' : 'text-sm');

export function ReasonList({ reasons, label }: { reasons: AccessReason[]; label: string }) {
  return (
    <ul className={listClasses(reasons.length)} aria-label={label}>
      {reasons.map((reason, at) => (
        <Reason key={at} words={reasonWords(reason)} reason={reason} />
      ))}
    </ul>
  );
}

/** Under a person whom nobody can remove by hand */
export function howItEnds(reasons: AccessReason[]): string {
  return reasons.some((reason) => reason.kind === 'other') ? 'Ask an admin to change it.' : 'It ends when their account stops giving it.';
}

export function whyTheyStay(staying: AccessReason[]): string {
  return staying.some((reason) => reason.kind === 'other')
    ? 'They have it by another way. Ask an admin.'
    : `${staying.map(reasonWords).join('. ')}.`;
}

export function EndedReasons({ reasons }: { reasons: AccessReason[] }) {
  const day = useDay();
  return (
    <details className="group text-sm">
      <summary className="inline-flex min-h-6 cursor-pointer list-none items-center gap-2 text-muted hover:text-primary [&::-webkit-details-marker]:hidden">
        {reasons.length === 1
          ? '1 earlier reason'
          : `${reasons.length >= MAX_ENDED_ACCESS_REASONS ? 'The last ' : ''}${reasons.length} earlier reasons`}
        <FaChevronDown aria-hidden="true" className="size-3 transition-transform group-open:rotate-180 motion-reduce:transition-none" />
      </summary>
      <ul className="mt-1 flex flex-col gap-1 text-muted">
        {reasons.map((reason, at) => (
          <li key={at} className="wrap-anywhere">
            {reasonWords(reason)}
            {reason.starts_at && `, ${day(reason.starts_at)}`}.{' '}
            {reason.ended_by ? `Taken away by ${isolate(reason.ended_by.name)}` : 'Ended'}
            {reason.ended_at && `, ${day(reason.ended_at)}`}.
          </li>
        ))}
      </ul>
    </details>
  );
}

function Part({ title, children }: { title: string; children: ReactNode }) {
  return (
    <div>
      <h3 className="text-sm font-bold">{title}</h3>
      {children}
    </div>
  );
}

/**
 * The question before "Remove": what goes, what stays, and whether the person stays in the group
 */
export function RemoveQuestion(props: {
  member: AccessGroupMember | null;
  group: AccessGroup;
  onClose: () => void;
  onAfterClose: () => void;
  onConfirm: (member: AccessGroupMember) => Promise<string | undefined>;
}) {
  const { member, group, onClose, onAfterClose, onConfirm } = props;
  const going = member?.reasons.filter((reason) => reason.removable) ?? [];
  const staying = member?.reasons.filter((reason) => !reason.removable) ?? [];
  const stays = staying.length > 0;
  const name = member?.name ?? '';

  return (
    <ConfirmDialog
      open={member !== null}
      onClose={onClose}
      onAfterClose={onAfterClose}
      size="md"
      title={stays ? sentence`${name} will stay in ${group.name}` : sentence`Remove ${name} from ${group.name}?`}
      description={
        stays
          ? 'You can take away what the team gave. The rest has its own end, so nothing changes in what they can read.'
          : member?.reads_every_space
            ? 'They still read every space, because of their role in the community. You can add them again.'
            : `They lose the spaces that only ${isolate(group.name)} opens. What they wrote stays, and you can add them again.`
      }
      confirmLabel={stays ? (going.length === 1 ? 'Take away 1 reason' : `Take away ${going.length} reasons`) : 'Remove from the group'}
      confirmVariant={stays ? 'primary' : 'danger'}
      onConfirm={() => (member ? onConfirm(member) : undefined)}
    >
      {stays || going.length > 1 ? (
        <div className="flex flex-col gap-4">
          <Part title={stays ? 'This goes' : 'These reasons go'}>
            <ReasonList reasons={going} label="What goes" />
          </Part>
          {stays && (
            <Part title="This stays">
              <ReasonList reasons={staying} label="What stays" />
              <p className="mt-1 text-sm text-muted">{howItEnds(staying)}</p>
            </Part>
          )}
        </div>
      ) : null}
    </ConfirmDialog>
  );
}

/**
 * What the person reads about an end or a start of an access (design 4.3). No countdown, and no word about "losing"
 */
export function ownAccessWords(group: string, state: OwnAccess['state'], at: string, zone: string | null): string {
  const name = isolate(group);
  switch (state) {
    case 'holds':
      return `You have ${name} until ${accessEndInWords(at, zone)}. What you wrote stays.`;
    case 'starts':
      return `${name} opens for you on ${accessEndInWords(at, zone)}.`;
    case 'ended':
      return `Your access to ${name} ended on ${accessEndInWords(at, zone)}. What you wrote and what you did stays.`;
    case 'had':
      return `You had ${name} until ${accessEndInWords(at, zone)}. An invitation gives it for a number of days once. Ask the team if you need it again.`;
  }
}

/**
 * The groups of the person and why they have each one: only their own (design 4.3, 4.5)
 */
export function YourAccess({ access, role }: { access: OwnAccess[]; role: CommunityRole }) {
  const zone = useAccountTimeZone();
  if (access.length === 0) {
    return null;
  }
  return (
    <Card as="section" aria-labelledby="your-access-title">
      {/* The link of the reminder opens the page here: the title has room above it */}
      <CardHeader
        title={
          <span id="your-access-title" className="scroll-mt-6">
            Your access
          </span>
        }
        icon={<FaKey aria-hidden="true" />}
      />
      <CardBody className="flex flex-col gap-3">
        {access.some(({ state }) => state === 'holds') && (
          <p className="text-sm text-muted">
            {role === 'owner' || role === 'admin'
              ? `You read every space, because you are ${role === 'owner' ? 'the owner' : 'an admin'}. These groups count again when your role changes.`
              : 'These groups open more spaces for you. You keep a group while one of its reasons holds.'}
          </p>
        )}
        <ul className="flex flex-col divide-y divide-border">
          {access.map(({ group, reasons, state, at }) => (
            <li key={group.cuid} className="flex flex-col gap-1 py-3 first:pt-0 last:pb-0">
              <span dir="auto" className="font-bold wrap-anywhere">
                {group.name}
              </span>
              {at !== null && <p className="wrap-anywhere">{ownAccessWords(group.name, state, at, zone)}</p>}
              {reasons.length > 0 && (
                <ul
                  className={cn(listClasses(reasons.length), state !== 'holds' && 'text-muted')}
                  aria-label={`Why you have ${group.name}`}
                >
                  {reasons.map((reason, index) => (
                    // The sentence above says this end already
                    <Reason
                      key={index}
                      words={ownReasonWords(reason)}
                      reason={reasons.length === 1 && reason.ends_at === at ? { ...reason, ends_at: null } : reason}
                    />
                  ))}
                </ul>
              )}
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  );
}
