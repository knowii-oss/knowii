import { useId, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import type { ApiReplaceResult, Author, Cohort, CohortInput, Community, NavigationSpaceGroup, PlanNotice, Program } from '@knowii/common';
import {
  browserTimeZone,
  knowiiApiClient,
  MAX_COHORT_PLACES_AT_ONCE,
  MAX_HOSTS_PER_COHORT,
  MAX_LENGTH_COHORT_TITLE,
  PROGRAM_URL,
  timeZoneOptions,
  useAppData,
} from '@knowii/common';
import { planNoticeOf } from '@/Components/Communities/plan-refusal-words';
import { PlanRefusalAlert } from '@/Components/Communities/PlanRefusal';
import { LeaveGuard, leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { MemberChoice } from '@/Components/Members/MemberChoice';
import {
  Button,
  Callout,
  Combobox,
  FormField,
  InputError,
  InputLabel,
  LinkButton,
  Radio,
  TextInput,
  useAccountTimeZone,
  useFocusAfterRender,
  useFocusOnRefusal,
} from '@/Components/ui';
import { wordsBesideFields } from '@/refusal-words';
import { StepsToOpen } from './ClosedSteps';
import type { CohortDraft, CohortErrors, CohortFields } from './cohort-form';
import { blankCohort, changedByOthers, changeDraft, errorsOf, fieldsOf, MAX_WEEKS, requestOf } from './cohort-form';
import { COHORT_HOST_WORDS as WORDS } from './cohort-host-words';
import { cohortHref } from './cohort-href';
import { keepUnfinished } from './cohort-unfinished';
import { COHORT_WORDS } from './cohort-words';
import { CohortPart } from './CohortPart';
import { NameList } from './CohortPeople';
import { useIsHere } from './use-is-here';

export interface CohortFormProps {
  community: Pick<Community, 'cuid' | 'slug'>;
  program: Pick<Program, 'cuid' | 'slug'>;
  /** The cohort of now, also after a change of another person. Null: a new one */
  cohort: Cohort | null;
  /** The first host of a new cohort */
  me: Author;
  spaceGroups: NavigationSpaceGroup[];
}

// A date in the props of a page is a text until somebody reads it
const versionOf = (cohort: Cohort): Date => new Date(cohort.updated_at);

/**
 * A new cohort, or the settings of one (#2064, design 4.1). Everything has a default, so the name and the first day are enough. The form holds
 * only what the person changed: what another person saves meanwhile shows in the other fields, and a refusal takes no word away
 */
export function CohortForm({ community, program, cohort, me, spaceGroups }: CohortFormProps) {
  const id = useId();
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const isHere = useIsHere();
  const zone = useAccountTimeZone() ?? browserTimeZone() ?? 'UTC';
  const [blank] = useState(() => blankCohort(zone));
  const stored = cohort ?? blank;
  const isNew = cohort === null;
  // What the person read first: the form says what changed since then
  const [read] = useState(cohort);
  const [draft, setDraft] = useState<CohortDraft>({});
  const [people, setPeople] = useState<Author[]>([]);
  const [hosts, setHosts] = useState<Author[]>([me]);
  const [choosesHosts, setChoosesHosts] = useState(false);
  const [spaces, setSpaces] = useState<string[]>([]);
  const [errors, setErrors] = useState<CohortErrors>({});
  const [refusal, setRefusal] = useState<{ message: string | null; ofPlan: PlanNotice | null }>({ message: null, ofPlan: null });
  const [busy, setBusy] = useState(false);
  const { fields: form, refused } = useFocusOnRefusal<HTMLFormElement>({ busy });

  const fields = fieldsOf(draft, stored);
  const change = (next: CohortDraft) => {
    setDraft((now) => changeDraft(now, stored, next));
    setErrors((now) => ({ ...now, ...Object.fromEntries(Object.keys(next).map((field) => [field, undefined])) }));
  };
  const text = (field: 'title' | 'starts_on' | 'weeks' | 'places' | 'entry_until') => ({
    value: fields[field],
    onChange: (event: { target: { value: string } }) => change({ [field]: event.target.value }),
  });
  const named = people.filter(({ cuid }) => !hosts.some((host) => host.cuid === cuid));
  const isChanged = Object.keys(draft).length + people.length + spaces.length > 0 || hosts.length !== 1 || hosts[0]?.cuid !== me.cuid;
  const zones = useMemo(() => timeZoneOptions([zone, stored.time_zone]), [zone, stored.time_zone]);
  const pinned = useMemo(() => [zone], [zone]);
  const of = { communitySlug: community.slug, programSlug: program.slug };
  const hrefOf = (one: Cohort) => cohortHref(community, program, one);
  const others = read === null || cohort === null ? [] : changedByOthers(read, cohort);

  const api = knowiiApiClient.communities.cohorts;
  // The cohort is there from now on. What does not work after it does not take it back: its page says it
  const finish = async (made: Cohort): Promise<boolean> => {
    const at = [community.cuid, program.cuid, made.cuid] as const;
    const opened = spaces.length === 0 ? null : await api.openSpaces(...at, spaces);
    const kept =
      named.length === 0
        ? null
        : await api.keepPlaces(
            ...at,
            named.map(({ cuid }) => cuid),
          );
    const messages = [opened, kept].flatMap((result) => (result === null || result.ok ? [] : [result.message]));
    if (messages.length > 0) {
      keepUnfinished(made.cuid, { messages: [...new Set(messages)], people: kept?.ok === false ? named : [] });
    }
    return messages.length === 0;
  };
  const save = async () => {
    const wrong: CohortErrors = { ...errorsOf(fields), ...(isNew && hosts.length === 0 ? { hosts: WORDS.errors.hosts } : {}) };
    setErrors(wrong);
    setRefusal({ message: null, ofPlan: null });
    if (Object.keys(wrong).length > 0) {
      setChoosesHosts((now) => now || wrong.hosts !== undefined);
      refused();
      return;
    }
    if (!isNew && Object.keys(draft).length === 0) {
      leaveWithoutQuestion(hrefOf(cohort));
      return;
    }
    setBusy(true);
    const input = requestOf(draft, stored, isNew);
    const result: ApiReplaceResult<Cohort> = isNew
      ? await api.create(community.cuid, program.cuid, { ...(input as CohortInput), hosts: hosts.map(({ cuid }) => cuid) })
      : await api.update(community.cuid, program.cuid, cohort.cuid, { ...input, version_at: versionOf(cohort) });
    if (result.ok) {
      const isWhole = !isNew || (await finish(result.data));
      if (!isNew) {
        showToast({ severity: 'success', summary: WORDS.saved });
      } else if (!isHere()) {
        showToast(
          isWhole ? { severity: 'success', summary: WORDS.made(result.data.title) } : { severity: 'warn', summary: WORDS.madeNotAll },
        );
      }
      // The person went to another page before the answer: they stay there
      if (!isHere()) {
        return;
      }
      leaveWithoutQuestion(hrefOf(result.data), { replace: true, onFinish: () => setBusy(false) });
      return;
    }
    if (!isHere()) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    setBusy(false);
    if (cohort !== null && result.current && versionOf(result.current).getTime() !== versionOf(cohort).getTime()) {
      // The cohort of now: the form keeps what the person changed, and says what the other one did
      router.replaceProp('cohort', result.current);
      return;
    }
    const shown: CohortErrors = {};
    const message = wordsBesideFields(result, (field, words) => {
      const at = field === 'ends_on' ? 'weeks' : field.split('.')[0];
      const isShown = at === 'hosts' ? isNew : at === 'entry_until' ? fields.entry === 'door' : at !== undefined && at in fields;
      if (isShown) {
        shown[at as keyof CohortFields] = words;
      }
      return isShown;
    });
    setErrors(shown);
    setRefusal({ message, ofPlan: planNoticeOf(result) });
    refused();
  };

  return (
    <>
      <LeaveGuard when={isChanged && !busy} />
      <form
        ref={form}
        noValidate
        className="flex flex-col gap-6"
        onSubmit={(event) => {
          event.preventDefault();
          if (!busy) {
            void save();
          }
        }}
      >
        <CohortPart title={COHORT_WORDS.when}>
          <FormField label={WORDS.name} error={errors.title}>
            {(control) => <TextInput {...control} dir="auto" maxLength={MAX_LENGTH_COHORT_TITLE} {...text('title')} />}
          </FormField>
          <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
            <FormField label={WORDS.firstDay} error={errors.starts_on}>
              {(control) => <TextInput {...control} type="date" {...text('starts_on')} />}
            </FormField>
            <FormField label={WORDS.weeks} error={errors.weeks}>
              {(control) => <TextInput {...control} type="number" inputMode="numeric" min={1} max={MAX_WEEKS} {...text('weeks')} />}
            </FormField>
          </div>
          <p role="status" className="font-bold empty:hidden">
            {fields.ends_on !== null && WORDS.lastDay(fields.ends_on)}
          </p>
          <div>
            <InputLabel id={`${id}-zone-label`} htmlFor={`${id}-zone`}>
              {WORDS.zone}
            </InputLabel>
            <div className="mt-1">
              <Combobox<string>
                id={`${id}-zone`}
                aria-labelledby={`${id}-zone-label`}
                aria-describedby={`${id}-zone-hint ${id}-zone-error`}
                options={zones}
                pinned={pinned}
                invalid={errors.time_zone !== undefined}
                value={fields.time_zone}
                onChange={(next) => change({ time_zone: next })}
              />
            </div>
            <p id={`${id}-zone-hint`} className="mt-1 text-xs text-muted">
              {WORDS.zoneHint}
            </p>
            <InputError id={`${id}-zone-error`} message={errors.time_zone} />
          </div>
        </CohortPart>
        {isNew && <StepsToOpen community={community} program={program} spaceGroups={spaceGroups} chosen={spaces} onChange={setSpaces} />}
        <CohortPart title={COHORT_WORDS.people}>
          <FormField label={WORDS.places} hint={WORDS.placesHint} error={errors.places}>
            {(control) => <TextInput {...control} inputMode="numeric" wrapperClassName="max-w-32" {...text('places')} />}
          </FormField>
          <fieldset data-invalid={errors.entry === undefined ? undefined : ''} className="flex flex-col">
            <legend className="mb-1 font-bold">{WORDS.who}</legend>
            {(['named', 'door'] as const).map((entry) => (
              <label key={entry} className="flex min-h-11 cursor-pointer items-start gap-3 py-2">
                <Radio name={`${id}-entry`} checked={fields.entry === entry} onChange={() => change({ entry })} />
                <span className="min-w-0">
                  <span className="font-bold">{WORDS.entries[entry].label}</span>
                  <span className="block text-sm text-muted">{WORDS.entries[entry].about}</span>
                </span>
              </label>
            ))}
            <InputError message={errors.entry} />
          </fieldset>
          {fields.entry === 'door' && (
            <FormField label={WORDS.until} hint={WORDS.untilHint} error={errors.entry_until}>
              {(control) => (
                <TextInput
                  {...control}
                  type="date"
                  wrapperClassName="@lg:max-w-1/2"
                  max={fields.ends_on ?? undefined}
                  {...text('entry_until')}
                />
              )}
            </FormField>
          )}
          {isNew && (
            <>
              <MemberChoice
                label={WORDS.nameThem(named.length)}
                hint={WORDS.nameThemHint}
                communityCuid={community.cuid}
                value={named}
                onChange={setPeople}
                taken={(cuid) => (hosts.some((host) => host.cuid === cuid) ? WORDS.taken.host : undefined)}
                max={MAX_COHORT_PLACES_AT_ONCE}
              />
              {choosesHosts ? (
                <div id={`${id}-hosts`}>
                  <MemberChoice
                    label={WORDS.hosts}
                    hint={WORDS.hostsHint}
                    communityCuid={community.cuid}
                    value={hosts}
                    onChange={(next) => {
                      setHosts(next);
                      setErrors((now) => ({ ...now, hosts: undefined }));
                    }}
                    max={MAX_HOSTS_PER_COHORT}
                    error={errors.hosts}
                  />
                </div>
              ) : (
                <div className="flex flex-col items-start gap-2">
                  <h3 className="font-bold">{WORDS.hosts}</h3>
                  <NameList people={hosts} />
                  <p className="text-sm text-muted">{WORDS.hostsHint}</p>
                  <Button
                    size="sm"
                    variant="secondary"
                    className="touch-target"
                    onClick={() => {
                      setChoosesHosts(true);
                      focusAfterRender(() => document.getElementById(`${id}-hosts`)?.querySelector<HTMLElement>('input[type=search]'));
                    }}
                  >
                    {WORDS.changeHosts}
                  </Button>
                </div>
              )}
            </>
          )}
        </CohortPart>
        <div className="flex flex-col gap-4">
          {/* Always in the page: a screen reader hears one time what another person changed */}
          <div role="status" className="empty:hidden">
            {others.length > 0 && (
              <Callout tone="warning" title={WORDS.changedByOther}>
                <ul className="my-1 flex list-disc flex-col gap-1 pl-5 large-text:pl-[20px]">
                  {others.map((line) => (
                    <li key={line}>{line}</li>
                  ))}
                </ul>
                {Object.keys(draft).length > 0 && <p>{WORDS.yoursStays}</p>}
              </Callout>
            )}
          </div>
          <PlanRefusalAlert notice={refusal.ofPlan} />
          {refusal.ofPlan === null && <InputError message={refusal.message ?? undefined} />}
          <div className="flex flex-wrap gap-2">
            <Button type="submit" size="lg" loading={busy}>
              {isNew ? WORDS.make : WORDS.save}
            </Button>
            <LinkButton size="lg" variant="ghost" href={isNew ? route(PROGRAM_URL, of) : hrefOf(cohort)}>
              {WORDS.cancel}
            </LinkButton>
          </div>
        </div>
      </form>
    </>
  );
}
