import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import type { AccessGroup, ApiResult, Onboarding, SpaceGroup } from '@knowii/common';
import { knowiiApiClient, openingAccessGroups } from '@knowii/common';
import { FaUserPlus } from 'react-icons/fa6';
import type { SaveState } from '@/Components/ui';
import {
  Button,
  Callout,
  Card,
  CardBody,
  CardHeader,
  Checkbox,
  InputError,
  InputLabel,
  SaveStatus,
  Select,
  Skeleton,
  useFocusAfterRender,
} from '@/Components/ui';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import { ONBOARDING_WORDS } from './onboarding-texts';

export interface NewMembersSettingProps {
  communityCuid: string;
  /**
   * The navigation of the community, as a person who manages it reads it: the spaces of the select, in its order
   */
  spaceGroups: SpaceGroup[];
  /**
   * Changes when the access groups changed elsewhere: the setting and the groups load again
   */
  refreshKey?: number;
  /**
   * The setting was saved: the marks of the access groups may have changed
   */
  onSaved?: () => void;
}

/**
 * The value of the select for the community home, which the API names with null
 */
const COMMUNITY_HOME = 'community-home';

interface FormValues {
  // The cuids of the checked groups, always sorted: the same choice is the same value, whatever the order of the clicks
  groups: string[];
  landing: string;
}

/**
 * The refusals of the server, each at the place where the manager can act on it
 */
interface Refusals {
  byGroup: Record<string, string>;
  groups?: string | undefined;
  landing?: string | undefined;
  form?: string | undefined;
}

const NO_REFUSALS: Refusals = { byGroup: {} };

const isFedByRule = (group: AccessGroup): boolean => (group.entitlement_keys ?? []).length > 0;
const sameGroups = (a: string[], b: string[]): boolean => a.length === b.length && a.every((cuid, index) => cuid === b[index]);

function valuesOf(setting: Onboarding): FormValues {
  return {
    groups: setting.access_groups.map((group) => group.cuid).sort(),
    landing: setting.landing_space?.cuid ?? COMMUNITY_HOME,
  };
}

function refusalsOf(result: Extract<ApiResult<Onboarding>, { ok: false }>, sentGroups: string[]): Refusals {
  const refusals: Refusals = { byGroup: {} };
  for (const [field, messages] of Object.entries(result.errors)) {
    const message = messages[0];
    if (!message) {
      continue;
    }
    // "access_groups.2": the group at that place of the list that was sent
    const place = /^access_groups\.(\d+)$/.exec(field)?.[1];
    const cuid = place === undefined ? undefined : sentGroups[Number(place)];
    if (cuid !== undefined) {
      refusals.byGroup[cuid] = message;
    } else if (field.startsWith('access_groups')) {
      refusals.groups ??= message;
    } else if (field === 'landing_space') {
      refusals.landing = message;
    } else {
      refusals.form ??= message;
    }
  }
  if (Object.keys(refusals.byGroup).length === 0 && !refusals.groups && !refusals.landing && !refusals.form) {
    refusals.form = result.message;
  }
  return refusals;
}

/**
 * The setting "New members" (#1398, ADR 0083, design 6.1): the access groups that every person who joins gets, and the
 * space where they land. The owner and the admins. One "Save" replaces both. A group that an entitlement rule feeds
 * cannot be chosen. Errors show next to their choice and the focus stays; a page with changes asks before it is left.
 *
 * When the groups change elsewhere, both load again: a field that the manager did not touch follows the server, and a
 * field with changes keeps them, so a save of the landing space does not undo the marks that another admin just saved.
 */
export function NewMembersSetting({ communityCuid, spaceGroups, refreshKey = 0, onSaved }: NewMembersSettingProps) {
  const id = useId();
  const form = useForm<FormValues>({ defaultValues: { groups: [], landing: COMMUNITY_HOME } });
  const values = useWatch({ control: form.control }) as FormValues;
  const { isDirty, isSubmitting } = form.formState;
  // Null until the first load: no form, so a save never replaces a setting that this page did not read
  const [accessGroups, setAccessGroups] = useState<AccessGroup[] | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [retrying, setRetrying] = useState(false);
  const [refusals, setRefusals] = useState<Refusals>(NO_REFUSALS);
  const [saveState, setSaveState] = useState<SaveState>({ status: 'idle' });
  const titleRef = useRef<HTMLSpanElement>(null);
  const focusAfterRender = useFocusAfterRender();
  // What the server holds, as this page last read it
  const stored = useRef<FormValues>({ groups: [], landing: COMMUNITY_HOME });
  // The number of the last load or save: the answer of an older load does not replace what came after it
  const turn = useRef(0);
  // A save runs: no load changes the form under it. Every save ends with a new load
  const saving = useRef(false);

  /**
   * Take the values of the server. A field that differs from `known` has changes of the manager: it keeps them
   */
  const follow = useCallback(
    (next: FormValues, known: FormValues) => {
      const current = form.getValues();
      const groups = sameGroups(current.groups, known.groups) ? next.groups : current.groups;
      const landing = current.landing === known.landing ? next.landing : current.landing;
      stored.current = next;
      form.reset(next);
      form.setValue('groups', groups, { shouldDirty: true });
      form.setValue('landing', landing, { shouldDirty: true });
    },
    [form],
  );

  const read = useCallback(async () => {
    turn.current += 1;
    const mine = turn.current;
    const [setting, groups] = await Promise.all([
      knowiiApiClient.communities.onboarding.get(communityCuid),
      knowiiApiClient.communities.accessGroups.list(communityCuid),
    ]);
    return { mine, setting, groups };
  }, [communityCuid]);

  /**
   * Show what a load answered. False: it failed, or something newer came
   */
  const take = useCallback(
    ({ mine, setting, groups }: Awaited<ReturnType<typeof read>>): boolean => {
      if (mine !== turn.current || saving.current) {
        return false;
      }
      if (!setting.ok) {
        setLoadError(setting.message);
        return false;
      }
      if (!groups.ok) {
        setLoadError(groups.message);
        return false;
      }
      follow(valuesOf(setting.data), stored.current);
      // A group that is gone, or that a rule feeds now, cannot stay checked
      const free = new Set(groups.data.filter((group) => !isFedByRule(group)).map((group) => group.cuid));
      const checked = form.getValues('groups');
      if (checked.some((cuid) => !free.has(cuid))) {
        form.setValue(
          'groups',
          checked.filter((cuid) => free.has(cuid)),
          { shouldDirty: true },
        );
      }
      setAccessGroups(groups.data);
      setLoadError(null);
      return true;
    },
    [follow, form],
  );

  useEffect(() => {
    let active = true;
    void read().then((answer) => {
      if (active) {
        take(answer);
      }
    });
    return () => {
      active = false;
    };
  }, [read, take, refreshKey]);

  const retry = async () => {
    setRetrying(true);
    const loaded = take(await read());
    setRetrying(false);
    if (loaded) {
      // The button goes away with the focus: the title of the section takes it
      focusAfterRender(() => titleRef.current);
    }
  };

  const spaces = spaceGroups.flatMap((spaceGroup) =>
    (spaceGroup.spaces ?? [])
      .filter((space) => space.type !== 'link')
      .map((space) => ({ space, label: ONBOARDING_WORDS.spaceOption(space.name, spaceGroup.name) })),
  );
  // A space that was deleted while the page is open: the setting is empty then, as on the server
  const landingSpace = spaces.find(({ space }) => space.cuid === values.landing)?.space;

  const change = (field: Partial<FormValues>) => {
    if (field.groups) {
      form.setValue('groups', field.groups, { shouldDirty: true });
      setRefusals((current) => ({ ...current, byGroup: {}, groups: undefined, form: undefined }));
    }
    if (field.landing !== undefined) {
      form.setValue('landing', field.landing, { shouldDirty: true });
      setRefusals((current) => ({ ...current, landing: undefined, form: undefined }));
    }
    setSaveState({ status: 'idle' });
  };

  const save = async (sent: FormValues) => {
    saving.current = true;
    setRefusals(NO_REFUSALS);
    setSaveState({ status: 'saving' });
    const result = await knowiiApiClient.communities.onboarding.update(communityCuid, {
      access_groups: sent.groups,
      landing_space: landingSpace?.cuid ?? null,
    });
    saving.current = false;
    // A load that started before the end of the save may hold the setting of before it
    turn.current += 1;
    if (!result.ok) {
      setRefusals(refusalsOf(result, sent.groups));
      setSaveState({ status: 'idle' });
      // The refusal can come from a change that this page did not see (a deleted group, a new rule)
      void read().then(take);
      return;
    }
    follow(valuesOf(result.data), sent);
    setSaveState({ status: 'saved' });
    if (onSaved) {
      onSaved();
    } else {
      void read().then(take);
    }
  };

  // The groups that open the chosen space, by the space itself or by its space group
  const opening =
    landingSpace?.visibility === 'groups'
      ? openingAccessGroups(
          accessGroups ?? [],
          (landingSpace.access_groups ?? []).map((group) => group.cuid),
          landingSpace.space_group_cuid,
        ).map((group) => group.cuid)
      : null;
  const notReadable = opening !== null && !opening.some((cuid) => values.groups.includes(cuid));
  const openedByRule = notReadable && (accessGroups ?? []).some((group) => opening.includes(group.cuid) && isFedByRule(group));

  // A refused group that is no longer in the list still says why, under the list
  const goneRefusal = Object.entries(refusals.byGroup).find(([cuid]) => !(accessGroups ?? []).some((group) => group.cuid === cuid))?.[1];

  const landingId = `${id}-landing`;
  const titleId = `${id}-title`;

  return (
    <Card as="section" aria-labelledby={titleId}>
      <CardHeader
        title={
          <span id={titleId} ref={titleRef} tabIndex={-1}>
            {ONBOARDING_WORDS.title}
          </span>
        }
        icon={<FaUserPlus aria-hidden="true" />}
      />
      <CardBody className="flex flex-col gap-6">
        <p className="text-sm text-muted">{ONBOARDING_WORDS.intro}</p>

        {accessGroups === null && loadError === null && <Skeleton label={ONBOARDING_WORDS.loading} rows={2} />}
        {accessGroups === null && loadError !== null && (
          <div className="flex flex-col items-start gap-3">
            <InputError message={loadError} />
            <Button variant="secondary" loading={retrying} onClick={() => void retry()}>
              {ONBOARDING_WORDS.tryAgain}
            </Button>
          </div>
        )}

        {accessGroups !== null && (
          <form
            noValidate
            aria-labelledby={titleId}
            className="flex flex-col gap-6"
            onSubmit={(event) => void form.handleSubmit(save)(event)}
          >
            <LeaveGuard when={isDirty && !isSubmitting} />

            <fieldset
              aria-describedby={
                [accessGroups.length > 0 && `${id}-groups-hint`, (refusals.groups ?? goneRefusal) && `${id}-groups-error`]
                  .filter(Boolean)
                  .join(' ') || undefined
              }
            >
              <legend className="text-sm font-bold">{ONBOARDING_WORDS.groups}</legend>
              {accessGroups.length === 0 ? (
                <p className="mt-2 text-sm">
                  {ONBOARDING_WORDS.noGroup} {/* The section "Access groups" of the same page (AccessGroupsManager) */}
                  <a
                    href="#access-groups-title"
                    className="touch-target text-secondary-text underline focus-visible:outline-2 focus-visible:outline-primary"
                  >
                    {ONBOARDING_WORDS.noGroupLink}
                  </a>
                </p>
              ) : (
                <>
                  <ul className="mt-2 flex flex-col gap-1">
                    {accessGroups.map((group) => {
                      const boxId = `${id}-group-${group.cuid}`;
                      const fed = isFedByRule(group);
                      const refusal = refusals.byGroup[group.cuid];
                      return (
                        <li key={group.cuid}>
                          <label
                            htmlFor={boxId}
                            className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-1 hover:bg-overlay/5 has-disabled:cursor-not-allowed md:min-h-9"
                          >
                            <Checkbox
                              id={boxId}
                              checked={!fed && values.groups.includes(group.cuid)}
                              disabled={fed}
                              aria-invalid={refusal ? true : undefined}
                              aria-describedby={
                                [fed && `${boxId}-note`, refusal && `${boxId}-error`].filter(Boolean).join(' ') || undefined
                              }
                              onChange={(event) =>
                                change({
                                  groups: event.target.checked
                                    ? [...values.groups, group.cuid].sort()
                                    : values.groups.filter((cuid) => cuid !== group.cuid),
                                })
                              }
                            />
                            <span className="min-w-0 wrap-anywhere">{group.name}</span>
                          </label>
                          {fed && (
                            <p id={`${boxId}-note`} className="ml-10 text-sm text-muted">
                              {ONBOARDING_WORDS.fedByRule}
                            </p>
                          )}
                          <InputError id={`${boxId}-error`} className="ml-10" message={refusal} />
                        </li>
                      );
                    })}
                  </ul>
                  <p id={`${id}-groups-hint`} className="mt-2 text-sm text-muted">
                    {ONBOARDING_WORDS.groupsHint}
                  </p>
                </>
              )}
              <InputError id={`${id}-groups-error`} className="mt-2" message={refusals.groups ?? goneRefusal} />
            </fieldset>

            <div>
              <InputLabel htmlFor={landingId}>{ONBOARDING_WORDS.landing}</InputLabel>
              <Select<string>
                id={landingId}
                className="mt-1"
                options={[
                  { value: COMMUNITY_HOME, label: ONBOARDING_WORDS.communityHome },
                  ...spaces.map(({ space, label }) => ({ value: space.cuid, label })),
                ]}
                value={landingSpace?.cuid ?? COMMUNITY_HOME}
                onChange={(landing) => change({ landing })}
                invalid={!!refusals.landing}
                aria-describedby={[refusals.landing && `${landingId}-error`, `${landingId}-hint`, notReadable && `${landingId}-warning`]
                  .filter(Boolean)
                  .join(' ')}
              />
              <InputError id={`${landingId}-error`} className="mt-2" message={refusals.landing} />
              <p id={`${landingId}-hint`} className="mt-2 text-sm text-muted">
                {ONBOARDING_WORDS.landingHint}
              </p>
              {/* It stays in the page, also when it is empty: a screen reader hears the warning that a choice brings */}
              <div role="status">
                {notReadable && (
                  <Callout tone="warning" id={`${landingId}-warning`} className="mt-3">
                    <p>{ONBOARDING_WORDS.notReadable}</p>
                    {openedByRule && <p className="mt-1">{ONBOARDING_WORDS.ruleComesLater}</p>}
                  </Callout>
                )}
              </div>
            </div>

            <div>
              <Button type="submit" loading={isSubmitting}>
                {ONBOARDING_WORDS.save}
              </Button>
              <InputError className="mt-2" message={refusals.form} />
              <SaveStatus state={saveState} />
            </div>
          </form>
        )}
      </CardBody>
    </Card>
  );
}
