import { useId, useState } from 'react';
import type { AccessGroup, AccessGroupMember, AccessReason } from '@knowii/common';
import {
  accessEndInWords,
  addDays,
  browserTimeZone,
  dayIn,
  endOfDayIso,
  isolate,
  knowiiApiClient,
  MAX_ACCESS_DAYS,
  MAX_ACCESS_YEARS,
  timeZonePlace,
  useAppData,
} from '@knowii/common';
import {
  Button,
  Dialog,
  DialogCloseButton,
  InputError,
  InputLabel,
  Radio,
  sentence,
  TextInput,
  useAccountTimeZone,
  useFocusOnRefusal,
} from '@/Components/ui';
import { reasonWords } from './AccessReasons';

/**
 * How long an access holds, as a form keeps it (#1452): `value` is a day ("2027-01-28") or a number of days ("30")
 */
export interface AccessLength {
  hasEnd: boolean;
  value: string;
}
export const NO_END: AccessLength = { hasEnd: false, value: '' };

export const useZone = () => useAccountTimeZone() ?? browserTimeZone() ?? 'UTC';

/** The problem of a last day, or null */
export function lastDayError({ hasEnd, value }: AccessLength, zone: string): string | null {
  const today = dayIn(new Date(), zone);
  if (!hasEnd) {
    return null;
  }
  if (endOfDayIso(value, zone) === null) {
    return 'Choose the last day';
  }
  if (value < today) {
    return 'Choose today or a later day';
  }
  return value > `${Number(today.slice(0, 4)) + MAX_ACCESS_YEARS}${today.slice(4)}`
    ? `Choose a day in the next ${MAX_ACCESS_YEARS} years`
    : null;
}

/** The problem of a number of days, or null */
export function daysError({ hasEnd, value }: AccessLength): string | null {
  const isGood = /^\d+$/.test(value.trim()) && Number(value) >= 1 && Number(value) <= MAX_ACCESS_DAYS;
  return !hasEnd || isGood ? null : `Enter a number of days from 1 to ${MAX_ACCESS_DAYS}`;
}

/** What the server gets: a number of days, or null */
export const daysOf = ({ hasEnd, value }: AccessLength): number | null => (hasEnd ? Number(value) : null);
export const lengthOfDays = (days: number | null): AccessLength => (days === null ? NO_END : { hasEnd: true, value: String(days) });
export const daysInWords = (days: number) => (days === 1 ? '1 day' : `${days} days`);

/**
 * "For how long": without an end, or until a day (`date`, by hand), or for a number of days (`days`, an invitation or a link)
 */
export function AccessLengthField(props: {
  mode: 'date' | 'days';
  length: AccessLength;
  onChange: (length: AccessLength) => void;
  error?: string | null | undefined;
}) {
  const { mode, length, onChange, error } = props;
  const zone = useZone();
  const id = useId();
  const today = dayIn(new Date(), zone);
  const choices = [
    { hasEnd: false, label: 'Without an end' },
    { hasEnd: true, label: mode === 'date' ? 'Until a date' : 'For a number of days' },
  ];
  return (
    <fieldset className="min-w-0">
      <legend className="text-sm font-bold">For how long</legend>
      <div className="mt-1 flex flex-wrap gap-x-6">
        {choices.map((choice) => (
          <label key={choice.label} className="flex min-h-11 cursor-pointer items-center gap-2">
            <Radio
              name={`${id}-kind`}
              checked={length.hasEnd === choice.hasEnd}
              onChange={() => onChange({ hasEnd: choice.hasEnd, value: length.value || (mode === 'date' ? addDays(today, 30) : '30') })}
            />
            {choice.label}
          </label>
        ))}
      </div>
      {length.hasEnd && (
        <div className="mt-2">
          <InputLabel htmlFor={`${id}-value`}>{mode === 'date' ? 'Last day' : 'Number of days'}</InputLabel>
          <TextInput
            id={`${id}-value`}
            {...(mode === 'date' ? { type: 'date', min: today } : { type: 'text', inputMode: 'numeric' as const })}
            wrapperClassName="mt-1 sm:max-w-48"
            autoComplete="off"
            value={length.value}
            onChange={(event) => onChange({ hasEnd: true, value: event.target.value })}
            invalid={!!error}
            aria-describedby={`${id}-hint${error ? ` ${id}-error` : ''}`}
          />
          <p id={`${id}-hint`} className="mt-1 text-sm text-muted">
            {mode === 'date'
              ? `The access ends at the end of this day, ${timeZonePlace(zone)}.`
              : 'Counted from the day of the join. Each person gets this once for a group: someone who comes back gets no second time.'}
          </p>
          <InputError id={`${id}-error`} className="mt-2" message={error ?? undefined} />
        </div>
      )}
    </fieldset>
  );
}

/** The name of the button and of its dialog */
export const endWords = (member: AccessGroupMember) =>
  member.reasons.some((reason) => reason.removable && reason.ends_at) ? 'Change the end' : 'Set an end';

/** The end of a reason as a number: one without an end is after every other one */
const endTime = (end: string | null) => (end === null ? Infinity : Date.parse(end));

/** When the person leaves the group: null while one reason has no end */
const endOfAccess = (reasons: AccessReason[]): string | null =>
  reasons.reduce<string | null>((last, { ends_at }, at) => (at === 0 || endTime(ends_at) > endTime(last) ? ends_at : last), null);

/**
 * Give a reason an end, move it or take it away. The dialog says what it does for the person before the save
 */
export function ChangeEndDialog(props: {
  communityCuid: string;
  group: AccessGroup;
  member: AccessGroupMember;
  open: boolean;
  onClose: () => void;
  onAfterClose: () => void;
  /** The person with their reasons, as the server gives them now */
  onSaved: (member: AccessGroupMember) => void;
}) {
  const { communityCuid, group, member, open, onClose, onAfterClose, onSaved } = props;
  const zone = useZone();
  const id = useId();
  const { showToast } = useAppData();
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const changeable = member.reasons.filter((reason) => reason.removable);
  // The one that ends last keeps the person: it is the one to change most of the time
  const [chosen, setChosen] = useState<AccessReason | undefined>(
    () =>
      [...changeable].sort((a, b) => (endTime(b.ends_at) > endTime(a.ends_at) ? 1 : endTime(b.ends_at) < endTime(a.ends_at) ? -1 : 0))[0],
  );
  const lengthOf = (reason: AccessReason | undefined): AccessLength =>
    reason?.ends_at ? { hasEnd: true, value: dayIn(reason.ends_at, zone) } : NO_END;
  const [length, setLength] = useState<AccessLength>(() => lengthOf(chosen));
  const [error, setError] = useState<string | null>(null);
  const [failure, setFailure] = useState('');
  const [busy, setBusy] = useState(false);

  const isRight = lastDayError(length, zone) === null;
  const nextEnd = length.hasEnd && isRight ? endOfDayIso(length.value, zone) : null;
  const next = endOfAccess(member.reasons.map((reason) => (reason === chosen ? { ...reason, ends_at: nextEnd } : reason)));
  const name = isolate(member.name);
  const groupName = isolate(group.name);
  const isKeptByAnother = nextEnd !== null && endTime(next) > endTime(nextEnd);
  const result = !isRight
    ? ''
    : next === null
      ? `${name} has ${groupName} without an end${isKeptByAnother ? ', because another reason has none' : ''}.`
      : `${name} has ${groupName} until ${accessEndInWords(next, zone)}${isKeptByAnother ? ', because of another reason' : ''}.`;

  const save = async () => {
    const problem = lastDayError(length, zone);
    setError(problem);
    if (problem !== null || !chosen?.cuid) {
      refused();
      return;
    }
    setFailure('');
    setBusy(true);
    const answer = await knowiiApiClient.communities.accessGrants.update(communityCuid, chosen.cuid, { ends_at: nextEnd });
    setBusy(false);
    if (!answer.ok) {
      // The server says only "Not found" for a reason that ended while the dialog was open
      setFailure(answer.status === 404 ? 'This reason ended. Close this window and look at the list again.' : answer.message);
      return;
    }
    showToast({ severity: 'success', summary: 'Saved', detail: result });
    onSaved(answer.data);
  };

  return (
    <Dialog
      open={open}
      // The answer of a save belongs to the list under this dialog: nothing leaves it before
      onClose={() => !busy && onClose()}
      onAfterClose={onAfterClose}
      title={sentence`${endWords(member)} for ${member.name}`}
      description={`They read the end in "Your access". When ${groupName} ends, what they wrote stays.`}
      footer={
        <>
          <DialogCloseButton disabled={busy}>Cancel</DialogCloseButton>
          <Button type="submit" form={`${id}-form`} loading={busy}>
            Save
          </Button>
        </>
      }
    >
      <form
        ref={fields}
        id={`${id}-form`}
        noValidate
        className="flex flex-col gap-5"
        onSubmit={(event) => {
          event.preventDefault();
          void save();
        }}
      >
        {changeable.length > 1 && (
          <fieldset>
            <legend className="text-sm font-bold">Which reason</legend>
            {changeable.map((reason, at) => (
              <label key={reason.cuid ?? at} className="flex min-h-11 cursor-pointer items-center gap-2 py-1">
                <Radio
                  name={`${id}-reason`}
                  checked={reason === chosen}
                  onChange={() => {
                    setChosen(reason);
                    setLength(lengthOf(reason));
                    setError(null);
                  }}
                />
                <span className="min-w-0 wrap-anywhere">
                  {reasonWords(reason)}
                  <span className="text-muted">
                    , {reason.ends_at ? `until ${accessEndInWords(reason.ends_at, zone)}` : 'without an end'}
                  </span>
                </span>
              </label>
            ))}
          </fieldset>
        )}
        <AccessLengthField
          mode="date"
          length={length}
          onChange={(value) => {
            setLength(value);
            setError(null);
          }}
          error={error}
        />
        <p role="status" className="text-sm font-bold wrap-anywhere">
          {result}
        </p>
        {failure !== '' && (
          <p role="alert" className="text-sm text-danger-text">
            {failure}
          </p>
        )}
      </form>
    </Dialog>
  );
}
