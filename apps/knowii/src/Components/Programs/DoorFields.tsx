import { useEffect, useState } from 'react';
import type { AccessGroup, Community, ProgramDoorGroup } from '@knowii/common';
import { COMMUNITY_SETTINGS_URL, knowiiApiClient, MAX_LENGTH_PROGRAM_WAY_IN_NAME } from '@knowii/common';
import { NO_ACCESS_GROUPS } from '@/Components/Communities/access-group-words';
import { Checkbox, EmptyState, InputError, InputLabel, LinkButton, LoadError, Radio, TextInput } from '@/Components/ui';
import { LineField } from './LineField';
import type { DoorDraft, DoorErrors } from './program-door';
import { countOf } from './program-words';

export interface DoorFieldsProps {
  /**
   * The start of the ids of the fields: `<id>-groups`
   */
  id: string;
  community: Pick<Community, 'cuid' | 'slug'>;
  door: DoorDraft;
  errors: DoorErrors;
  onChange: (changes: Partial<DoorDraft>) => void;
}

const CHOICE = 'flex min-h-11 cursor-pointer items-start gap-3 py-2';

/**
 * Who can start the program, and the link that its page gives to the others (#1867, design 6.5)
 */
export function DoorFields({ id, community, door, errors, onChange }: DoorFieldsProps) {
  const forGroups = door.who === 'groups';
  return (
    <section aria-labelledby={`${id}-who`} className="flex flex-col gap-3">
      <h2 id={`${id}-who`} className="text-xl font-extrabold md:text-xl">
        Who can start it
      </h2>
      <div className="@container overflow-hidden rounded-xl border border-border bg-surface">
        <fieldset aria-labelledby={`${id}-who`} className="flex flex-col px-3 py-2 @xl:px-4">
          <label className={CHOICE}>
            <Radio name={`${id}-door`} checked={!forGroups} onChange={() => onChange({ who: 'members' })} />
            <span className="font-bold">Every member</span>
          </label>
          <label className={CHOICE}>
            <Radio
              name={`${id}-door`}
              checked={forGroups}
              aria-labelledby={`${id}-door-groups`}
              aria-describedby={`${id}-door-help`}
              onChange={() => onChange({ who: 'groups' })}
            />
            <span className="min-w-0">
              <span id={`${id}-door-groups`} className="font-bold">
                Only the people of these access groups
              </span>
              <span id={`${id}-door-help`} className="block text-sm text-muted">
                One of the groups is enough. This opens no step: each space keeps its own access.
              </span>
            </span>
          </label>
          {forGroups && (
            <div className="pb-2 pl-9">
              <DoorGroups
                id={id}
                community={community}
                chosen={door.groups}
                isWrong={errors.groups !== undefined}
                onChange={(groups) => onChange({ groups })}
              />
              <InputError id={`${id}-groups-error`} className="mt-1" message={errors.groups} />
            </div>
          )}
        </fieldset>
        {forGroups && (
          <div className="flex flex-col gap-3 border-t border-border px-3 py-4 @xl:px-4">
            <div>
              <h3 className="text-base font-extrabold md:text-base">A link for the others (optional)</h3>
              <p className="text-sm text-muted">
                Every member sees the page of the program. The people outside these groups get this link on it. Without a link, they get
                &quot;How to get access&quot; or &quot;Ask the team&quot;.
              </p>
            </div>
            <LineField
              id={`${id}-wayInName`}
              label="Words of the link"
              help="Say what is behind the link. For example: See what Gold gives you"
              value={door.wayInName}
              max={MAX_LENGTH_PROGRAM_WAY_IN_NAME}
              error={errors.wayInName}
              className="text-base"
              onChange={(wayInName) => onChange({ wayInName })}
            />
            <div>
              <InputLabel htmlFor={`${id}-wayInUrl`}>Web address</InputLabel>
              <TextInput
                id={`${id}-wayInUrl`}
                type="url"
                inputMode="url"
                wrapperClassName="mt-1"
                invalid={errors.wayInUrl !== undefined}
                value={door.wayInUrl}
                aria-describedby={errors.wayInUrl === undefined ? undefined : `${id}-wayInUrl-error`}
                onChange={(event) => onChange({ wayInUrl: event.target.value })}
              />
              <InputError id={`${id}-wayInUrl-error`} className="mt-1" message={errors.wayInUrl} />
            </div>
          </div>
        )}
      </div>
    </section>
  );
}

function DoorGroups({
  id,
  community,
  chosen,
  isWrong,
  onChange,
}: {
  id: string;
  community: Pick<Community, 'cuid' | 'slug'>;
  chosen: ProgramDoorGroup[];
  isWrong: boolean;
  onChange: (groups: ProgramDoorGroup[]) => void;
}) {
  const [groups, setGroups] = useState<AccessGroup[] | 'loading' | 'failed'>('loading');
  const [tries, setTries] = useState(0);
  // A row does not go away under the hand of a person who clears it
  const [atFirst] = useState(chosen);
  useEffect(() => {
    let isHere = true;
    void knowiiApiClient.communities.accessGroups.list(community.cuid).then((result) => {
      if (isHere) {
        setGroups(result.ok ? result.data : 'failed');
      }
    });
    return () => {
      isHere = false;
    };
  }, [community.cuid, tries]);

  const isLoaded = typeof groups !== 'string';
  // A chosen group that is not in the list was deleted meanwhile, or the list is not there: the person still sees it
  const rows: (ProgramDoorGroup & { members?: number | undefined; isDeleted?: boolean })[] = [
    ...(isLoaded ? groups.map(({ cuid, name, members_count }) => ({ cuid, name, members: members_count })) : []),
    // One that came after the list, with the version of another person, can be new: only one that was there before it is deleted
    ...[
      ...atFirst.map((group) => ({ ...group, isDeleted: isLoaded })),
      ...chosen.filter(({ cuid }) => !atFirst.some((group) => group.cuid === cuid)),
    ].filter(({ cuid }) => !isLoaded || !groups.some((group) => group.cuid === cuid)),
  ];
  const isChosen = (cuid: string) => chosen.some((group) => group.cuid === cuid);
  const describedBy = isWrong ? `${id}-groups-error` : undefined;

  return (
    <>
      {rows.length > 0 && (
        <fieldset aria-describedby={describedBy}>
          <legend className="sr-only">The access groups that can start it</legend>
          <ul className="grid grid-cols-1 gap-x-6 @lg:grid-cols-2">
            {rows.map(({ cuid, name, members, isDeleted }, at) => (
              <li key={cuid}>
                <label className={CHOICE}>
                  <Checkbox
                    id={at === 0 ? `${id}-groups` : undefined}
                    // The check of the program gives the focus to the first one: what is above it stays in view
                    className="[&_input]:scroll-mt-14"
                    checked={isChosen(cuid)}
                    aria-describedby={at === 0 ? describedBy : undefined}
                    onChange={(event) =>
                      onChange(event.target.checked ? [...chosen, { cuid, name }] : chosen.filter((group) => group.cuid !== cuid))
                    }
                  />
                  <span className="min-w-0 wrap-anywhere">
                    <span dir="auto" className="font-bold">
                      {name}
                    </span>{' '}
                    {members !== undefined && <span className="text-sm text-muted">{countOf(members, 'member')}</span>}
                    {isDeleted === true && <span className="text-sm text-muted">deleted</span>}
                  </span>
                </label>
              </li>
            ))}
          </ul>
        </fieldset>
      )}
      {groups === 'loading' && tries === 0 && (
        <p id={rows.length === 0 ? `${id}-groups` : undefined} tabIndex={-1} className="text-sm text-muted">
          Loading the access groups…
        </p>
      )}
      {(groups === 'failed' || (groups === 'loading' && tries > 0)) && (
        <LoadError
          message="The access groups did not load."
          retrying={groups === 'loading'}
          onRetry={() => {
            setGroups('loading');
            setTries((all) => all + 1);
          }}
          focusAfterLoad={() => document.getElementById(`${id}-groups`)}
        />
      )}
      {isLoaded && rows.length === 0 && (
        <EmptyState
          size="inline"
          title={NO_ACCESS_GROUPS.title}
          description={NO_ACCESS_GROUPS.description}
          action={
            <LinkButton
              id={`${id}-groups`}
              href={route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug })}
              variant="secondary"
              size="sm"
              aria-describedby={describedBy}
            >
              Open the settings
            </LinkButton>
          }
        />
      )}
    </>
  );
}
