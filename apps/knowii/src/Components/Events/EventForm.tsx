import type { SyntheticEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type {
  ApiMetadataResult,
  Author,
  Community,
  EventForm as EventFormValues,
  EventFormPermissions,
  EventFormRooms,
  EventRequest,
  EventUpdateRequest,
  PlanNotice,
  Space,
  SpaceEvent,
  ZonedDateTime,
} from '@knowii/common';
import {
  ACCEPTED_IMAGE_TYPES,
  browserTimeZone,
  EVENT_URL,
  eventCapacityOf,
  eventFormSchema,
  formatEventRange,
  instantToZonedDateTime,
  knowiiApiClient,
  MAX_EVENT_CAPACITY,
  MAX_EVENT_DURATION_HOURS,
  MAX_LENGTH_EVENT_COVER_ALT,
  MAX_LENGTH_EVENT_PLACE,
  MAX_LENGTH_EVENT_TITLE,
  MAX_UPLOAD_SIZE_BYTES,
  MIN_EVENT_CAPACITY,
  POST_EDITOR_ROWS,
  readsTheSameInZones,
  SPACE_URL,
  timeZoneOptions,
  useAppData,
  utcOffsetLabel,
  zonedDateTimeToIso,
} from '@knowii/common';
import { FaImage, FaTrash } from 'react-icons/fa6';
import { planNoticeOf } from '@/Components/Communities/plan-refusal-words';
import { PlanRefusal, SeePlans } from '@/Components/Communities/PlanRefusal';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import { MemberPicker } from '@/Components/Messages/MemberPicker';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import { readersOf } from '@/Components/Spaces/readers';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import {
  Button,
  buttonClasses,
  Checkbox,
  Combobox,
  ConfirmDialog,
  CoverImage,
  InputError,
  InputLabel,
  MarkdownEditor,
  Radio,
  TextInput,
  useAccountTimeZone,
  useFocusAfterRender,
  UPLOAD_WAITS,
  useFocusOnRefusal,
  useWaiting,
} from '@/Components/ui';
import { wordsBesideFields } from '@/refusal-words';
import { EVENT_WORDS } from './event-words';
import { useAfterPress } from './use-after-press';

export interface EventFormProps {
  community: Community;
  space: Space;
  /**
   * The event to change, with its description. Null: a new event
   */
  event: SpaceEvent | null;
  /**
   * The zones that the server accepts
   */
  timeZones: readonly string[];
  /**
   * The size of a live room and its longest event (#1933). Null: the community may not use the rooms
   */
  rooms: EventFormRooms | null;
  /**
   * The plan of the community has no live rooms (#1910), in the words of the server for this person
   */
  noRooms?: PlanNotice | undefined;
  permissions: EventFormPermissions;
  /**
   * The reader: the host of a new event, unless they are the owner or an admin and name another member
   */
  currentUser: Author;
}

/**
 * What the person wants from a save
 */
type Intent = 'draft' | 'publish' | 'save';

/**
 * "Where" (#1933): a live room of the platform, a meeting address, or a place alone. With the first two, the event can have a place too
 */
type Where = 'room' | 'address' | 'place';

/**
 * The five fields of "When", as they were when the person left a field: the sentence, the alerts and the questions
 * about the clocks follow this copy, never each key (design 11.1 point 3)
 */
type WhenValues = Pick<EventFormValues, 'start_date' | 'start_time' | 'end_date' | 'end_time' | 'time_zone'>;

/**
 * The answer to "summer time or winter time?", for one date, time and zone
 */
interface TwiceChoice {
  key: string;
  value: 'summer' | 'winter';
}

const whenOf = (values: EventFormValues): WhenValues => ({
  start_date: values.start_date,
  start_time: values.start_time,
  end_date: values.end_date,
  end_time: values.end_time,
  time_zone: values.time_zone,
});

/**
 * The choice of "Where" that the event has now. A new event is in a room when the community has them
 */
function whereOf(event: SpaceEvent | null, hasRooms: boolean): Where {
  if (event === null) {
    return hasRooms ? 'room' : 'address';
  }
  if (event.has_room) {
    return 'room';
  }
  return !event.meeting_url && event.place ? 'place' : 'address';
}

/**
 * The next free times that a refusal of the rooms names
 */
function freeStartsOf(metadata: unknown): Date[] {
  const starts = typeof metadata === 'object' && metadata !== null && 'free_starts' in metadata ? metadata.free_starts : null;
  return Array.isArray(starts)
    ? starts.map((start) => new Date(typeof start === 'string' ? start : '')).filter((start) => !Number.isNaN(start.getTime()))
    : [];
}

/**
 * "17:30", or "Wed, 18 Nov, 17:30" on another day than the one of the form
 */
function freeStartLabel(start: Date, zone: string, day: string): string {
  const local = instantToZonedDateTime(start, zone);
  if (local === null) {
    return '';
  }
  const date = start.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: zone });
  return local.date === day ? local.time : `${date}, ${local.time}`;
}

/**
 * The day after a date of a date field: "2026-11-18" gives "2026-11-19". An empty text for a text that is no date.
 */
function nextDay(date: string): string {
  const next = new Date(`${date}T00:00:00Z`);
  if (Number.isNaN(next.getTime())) {
    return '';
  }
  next.setUTCDate(next.getUTCDate() + 1);
  return next.toISOString().slice(0, 10);
}

/**
 * The end is on another day than the start when its time is not after the start time: an event lasts 24 hours at most
 */
function endsOnAnotherDay(startTime: string, endTime: string): boolean {
  return startTime !== '' && endTime !== '' && endTime <= startTime;
}

const WHERE_LABELS: Record<Where, string> = {
  room: EVENT_WORDS.whereRoom,
  address: EVENT_WORDS.whereAddress,
  place: EVENT_WORDS.wherePlace,
};

// The fields of the server, with the ones of the form that show their errors. The server names the instants: the person typed them in
// "Start time" and "End time"
const FIELD_OF: Record<string, keyof EventFormValues> = {
  title: 'title',
  body: 'body',
  cover_alt: 'cover_alt',
  starts_at: 'start_time',
  ends_at: 'end_time',
  time_zone: 'time_zone',
  meeting_url: 'meeting_url',
  place: 'place',
  location_visibility: 'location_visibility',
  capacity: 'capacity',
  replay_expected: 'replay_expected',
  notes: 'notes',
};

const choiceKey = (date: string, time: string, zone: string) => `${date}T${time}@${zone}`;

/**
 * The instant of a local time: itself, or for a time that exists twice the one that the person chose (null until then)
 */
function instantOf(time: ZonedDateTime, choice: TwiceChoice | null, key: string): { iso: string; offsetMinutes: number } | null {
  if (time.kind === 'instant') {
    return { iso: time.iso, offsetMinutes: time.offsetMinutes };
  }
  if (time.kind === 'twice' && choice?.key === key) {
    return time[choice.value];
  }
  return null;
}

/**
 * The start values of the form: the event in its own zone, or an empty form in the zone of the reader
 */
function startValues(event: SpaceEvent | null, defaultZone: string): EventFormValues {
  const start = event ? instantToZonedDateTime(event.starts_at, event.time_zone) : null;
  const end = event ? instantToZonedDateTime(event.ends_at, event.time_zone) : null;
  return {
    title: event?.title ?? '',
    body: event?.body ?? '',
    cover_alt: event?.cover_alt ?? '',
    start_date: start?.date ?? '',
    start_time: start?.time ?? '',
    end_date: start && end && end.date !== start.date ? end.date : '',
    end_time: end?.time ?? '',
    time_zone: event?.time_zone ?? defaultZone,
    meeting_url: event?.meeting_url ?? '',
    place: event?.place ?? '',
    location_visibility: event?.location_visibility ?? 'members',
    // Empty: no limit
    capacity: typeof event?.capacity === 'number' ? String(event.capacity) : '',
    replay_expected: event?.replay_expected ?? false,
    // After the event (#1516): empty means none
    notes: event?.notes ?? '',
  };
}

/**
 * The limit that a text of the field means, or null: an empty text, and a text that is no limit
 */
function limitOf(text: string): number | null {
  const value = text.trim();
  if (!/^\d+$/.test(value)) {
    return null;
  }
  const limit = Number(value);
  return limit >= MIN_EVENT_CAPACITY && limit <= MAX_EVENT_CAPACITY ? limit : null;
}

/**
 * The choice that the stored instant of an event means, when its local time exists twice
 */
function storedChoice(date: string, time: string, zone: string, offsetMinutes: number | undefined): TwiceChoice | null {
  const local = zonedDateTimeToIso(date, time, zone);
  if (local.kind !== 'twice' || offsetMinutes === undefined) {
    return null;
  }
  return { key: choiceKey(date, time, zone), value: local.summer.offsetMinutes === offsetMinutes ? 'summer' : 'winter' };
}

/**
 * The form of the host of an event (#1514, ADR 0053, design 4.2, 6.3 and 11.1): the title, the description, the cover,
 * "When" (native date and time fields, and the zone in a list that filters), the meeting address, the place, who sees
 * them, the limit of places, "A replay will exist" (#1515) and, for a person who may name another one, the host (ADR 0053
 * point 5: any other person hosts the event that they create). It is a page, not a dialog. Every save goes through the API.
 *
 * The times. The host types a date and a time in a zone; the form sends the instant with the offset of the zone at
 * that time, and the zone. A status under the fields repeats what was typed, in words, with the zone and its offset,
 * and what it is in the zone of the reader: it is the check against a wrong zone. It changes when the person leaves a
 * field, never at each key. A time that the zone skips shows an alert with the two times around the gap, and nothing
 * is sent. A time that exists twice asks "summer time or winter time?".
 *
 * The publication of a draft takes two requests (the changes, then the state). The form follows the event that the
 * server answered after each one: when the second request fails, its buttons are the ones of the state that the event
 * really has, and the message says what was saved.
 *
 * The answers (#1515, design 6.3 point 2 and 7.6 point 5). "Who sees the meeting address and the place": every member,
 * or the members who answer Yes, and the hints of the two fields follow the choice. "Limit of places": empty means no
 * limit, and only the Yes answers take a place. The form of a published or cancelled event reads the number of Yes
 * answers once, and says it under the limit. A limit under that number is accepted: nobody is removed, and the line
 * says so when the person leaves the field. "A replay will exist" offers the answer "Replay only".
 *
 * "Where" (#1933, rooms design 3.1): the room says how many people it holds and how long an event in it lasts. The rooms are
 * booked: a publication that they refuse names the next free times, and each one is a button that moves the event there. A change
 * from the room to an address asks first when a session is open. A plan without live rooms (#1910) says so under the choice, which is off
 * for an event that has no room. An event that has one keeps it, and its publication asks the plan.
 *
 * With changes that are not saved, the page asks before a link leaves it, and the browser before a reload (`LeaveGuard`, #1589).
 *
 * After the event (#1516, design 2.4): the form of a published event that ended has the group "After the event" with
 * "Notes" (Markdown). They are sent only when they changed; an empty field clears the value. The replay is on the page of
 * the event (#1936).
 */
export function EventForm({ community, space, event, timeZones, rooms, noRooms, permissions, currentUser }: EventFormProps) {
  const { showToast } = useAppData();
  const accountZone = useAccountTimeZone();
  const browserZone = useMemo(() => browserTimeZone(), []);
  const readerZone = accountZone ?? browserZone ?? 'UTC';
  const focusAfterRender = useFocusAfterRender();
  const afterPress = useAfterPress();
  const images = useImageUploader(community.cuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, community.cuid),
    [community.cuid],
  );

  // The event as the server last answered it: the prop at the start, then the answer of each request of a save
  const [current, setCurrent] = useState<SpaceEvent | null>(event);
  const initial = useMemo(() => startValues(event, readerZone), [event, readerZone]);
  const form = useForm<EventFormValues>({
    resolver: zodResolver(eventFormSchema),
    defaultValues: initial,
    // The errors show after a save, next to their fields, and the focus goes to the first one (design 11.1 point 3)
    shouldFocusError: false,
  });
  const { fields: formFields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const waiting = useWaiting(formFields);
  const errors = form.formState.errors;

  // The zones of the list: the ones that the server accepts, under the names that the browser knows
  const zoneOptions = useMemo(() => {
    const accepted = new Set(timeZones);
    const options = timeZoneOptions([...timeZones, initial.time_zone]);
    return accepted.size === 0 ? options : options.filter((option) => accepted.has(option.value) || option.value === initial.time_zone);
  }, [timeZones, initial.time_zone]);
  // At the top of the list: the zone of the account, then the zone of the browser
  const pinnedZones = useMemo(() => [accountZone, browserZone].filter((zone) => zone !== null), [accountZone, browserZone]);

  // "When", as it was when the person left a field
  const [checked, setChecked] = useState<WhenValues>(() => whenOf(initial));
  const [startChoice, setStartChoice] = useState<TwiceChoice | null>(() =>
    event
      ? storedChoice(
          initial.start_date,
          initial.start_time,
          initial.time_zone,
          instantToZonedDateTime(event.starts_at, event.time_zone)?.offsetMinutes,
        )
      : null,
  );
  const [endChoice, setEndChoice] = useState<TwiceChoice | null>(() =>
    event
      ? storedChoice(
          initial.end_date || initial.start_date,
          initial.end_time,
          initial.time_zone,
          instantToZonedDateTime(event.ends_at, event.time_zone)?.offsetMinutes,
        )
      : null,
  );
  // The answers of the stored event (when the form opened, then after each request that worked): a save compares with them
  const startChoiceAtStart = useRef(startChoice);
  const endChoiceAtStart = useRef(endChoice);
  // The questions about the clocks show their own error only after a save without an answer
  const [choiceMissing, setChoiceMissing] = useState(false);

  const [cover, setCover] = useState<{ cuid: string; url: string } | null>(
    event?.cover ? { cuid: event.cover.cuid, url: event.cover.url } : null,
  );
  const [coverBusy, setCoverBusy] = useState(false);
  const [coverError, setCoverError] = useState<string | null>(null);
  const [coverStatus, setCoverStatus] = useState('');
  const coverInput = useRef<HTMLInputElement>(null);
  const coverButton = useRef<HTMLButtonElement>(null);

  const [host, setHost] = useState<Author[]>(() => (event ? (event.host ? [event.host] : []) : [currentUser]));
  const [hostError, setHostError] = useState<string | null>(null);

  // The number of Yes answers of a published or cancelled event, read once. Null: not read, a draft, a new event
  const [yesCount, setYesCount] = useState<number | null>(null);
  // The limit as it was when the person left its field: the line under it follows this copy, never each key
  const [checkedCapacity, setCheckedCapacity] = useState(initial.capacity);
  useEffect(() => {
    // A new event and a draft have no answers. The people who open this form may read the answers of the event
    if (event === null || event.state === 'draft') {
      return;
    }
    let closed = false;
    void knowiiApiClient.communities.events.answers.list(community.cuid, space.cuid, event.cuid, 'yes', 1, 0).then((result) => {
      // A failure shows no line and no error: the number is a help, the save does not need it
      if (!closed && result.ok) {
        setYesCount(result.data.counts.yes);
      }
    });
    return () => {
      closed = true;
    };
    // Once, for the event of the form: `Form.tsx` gives another event another form
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const [notifyNow, setNotifyNow] = useState(false);
  const [busy, setBusy] = useState<Intent | null>(null);
  const busyRef = useRef(false);
  const [formError, setFormError] = useState<string | null>(null);
  // Whether these words are about the room: another choice in "Where" makes them untrue
  const isAboutRoom = useRef(false);
  // What the requests before the refused one saved: true with every choice
  const [savedBefore, setSavedBefore] = useState<string | null>(null);
  const [freeStarts, setFreeStarts] = useState<Date[]>([]);
  // The refusal above the buttons, when it is one of the plan of the community (#1910)
  const [ofPlan, setOfPlan] = useState<PlanNotice | null>(null);
  // The same words under "Where", for a page from before the end of the plan. The next answer of the server for this page counts more
  const [learned, setLearned] = useState<PlanNotice | null>(null);
  useEffect(() => router.on('success', () => setLearned(null)), []);
  const [chosenStart, setChosenStart] = useState('');
  // A question before a save goes on. Its words stay while it closes
  const [roomQuestion, setRoomQuestion] = useState<{ words: string; answer: (isYes: boolean) => void } | null>(null);
  const [isAsking, setIsAsking] = useState(false);
  const saveBlock = useRef<HTMLDivElement>(null);
  const saveButton = useRef<HTMLButtonElement>(null);
  // The focus stays on the button that was pressed. The words above it push it down: the block of both comes into view, from
  // its top on a screen that is too small for it. One scroll: a second one would stop it
  useEffect(() => {
    if (formError !== null) {
      saveBlock.current?.scrollIntoView({ block: 'nearest' });
    }
  }, [formError, freeStarts]);

  const [where, setWhere] = useState<Where>(() => whereOf(event, rooms !== null));
  // The rooms can come and go while the form is open, and the choice of the person stays
  const [startedInRoom] = useState(where === 'room');
  const inRoom = where === 'room';
  // Nothing to say about the plan while the event goes elsewhere, and the choice "Here" is still open
  const planNotice = inRoom || rooms === null ? (noRooms ?? (inRoom ? learned : null) ?? undefined) : undefined;
  // The address that the person typed comes back with "At another address"
  const typedAddress = useRef(initial.meeting_url);

  const chooseWhere = (choice: Where) => {
    if (where === 'address') {
      typedAddress.current = form.getValues('meeting_url');
    }
    setWhere(choice);
    // What the server or the form said about the choice of before goes. What is wrong with every choice stays
    form.clearErrors(['meeting_url', 'place']);
    if (errors.capacity) {
      // Too many for the room, or no number at all
      void form.trigger('capacity');
    }
    const isOnlyWhere =
      Object.keys(errors).every((name) => name === 'meeting_url' || name === 'place') &&
      hostError === null &&
      when.startInstant !== null &&
      when.endInstant !== null &&
      when.order === null;
    if (formError === EVENT_WORDS.fixTheFields ? isOnlyWhere : isAboutRoom.current) {
      setFormError(null);
    }
    setFreeStarts([]);
    if (ofPlan !== null) {
      setLearned(ofPlan);
      setOfPlan(null);
    }
    // A hidden field never stops a save
    form.setValue('meeting_url', choice === 'address' ? typedAddress.current : '', { shouldDirty: true });
  };

  const isDraft = current === null || current.state === 'draft';
  // "After the event" (#1516): the notes, for a published event that ended, as the server says it
  const showsAfterEvent = current !== null && current.state === 'published' && current.is_past;
  const slugs = { communitySlug: community.slug, spaceSlug: space.slug };
  const cancelHref = current ? route(EVENT_URL, { ...slugs, eventSlug: current.slug }) : route(SPACE_URL, slugs);
  const chosenHost = host[0] ?? null;
  // The server says who names another host (ADR 0053 point 5): the field is theirs
  const choosesHost = permissions.canChooseHost;

  /**
   * What "When" means: the two local times, the instants when they are known, and what is wrong
   */
  const resolve = (when: WhenValues, start: TwiceChoice | null, end: TwiceChoice | null) => {
    const endDate = when.end_date !== '' ? when.end_date : when.start_date;
    const startKey = choiceKey(when.start_date, when.start_time, when.time_zone);
    const endKey = choiceKey(endDate, when.end_time, when.time_zone);
    const startLocal = zonedDateTimeToIso(when.start_date, when.start_time, when.time_zone);
    const endLocal = zonedDateTimeToIso(endDate, when.end_time, when.time_zone);
    const startInstant = instantOf(startLocal, start, startKey);
    const endInstant = instantOf(endLocal, end, endKey);
    let order: string | null = null;
    if (startInstant && endInstant) {
      const length = new Date(endInstant.iso).getTime() - new Date(startInstant.iso).getTime();
      if (length <= 0) {
        order = EVENT_WORDS.endBeforeStart;
      } else if (length > MAX_EVENT_DURATION_HOURS * 3_600_000) {
        order = EVENT_WORDS.tooLong(MAX_EVENT_DURATION_HOURS);
      }
    }
    return { startLocal, endLocal, startInstant, endInstant, startKey, endKey, order };
  };

  const when = resolve(checked, startChoice, endChoice);

  // "Wednesday 18 November 2026, 17:00 to 18:00, Central European Standard Time (UTC+1). In your zone: the same."
  let summary = '';
  if (when.startInstant && when.endInstant && when.order === null) {
    const start = new Date(when.startInstant.iso);
    const end = new Date(when.endInstant.iso);
    const same = readsTheSameInZones(start, checked.time_zone, readerZone) && readsTheSameInZones(end, checked.time_zone, readerZone);
    summary = `${formatEventRange(start, end, checked.time_zone, { year: 'always', offset: true })}. ${
      same ? EVENT_WORDS.inYourZoneTheSame : EVENT_WORDS.inYourZone(formatEventRange(start, end, readerZone))
    }`;
  } else if ((when.startLocal.kind === 'twice' && !when.startInstant) || (when.endLocal.kind === 'twice' && !when.endInstant)) {
    // The question "summer time or winter time?" appeared above, before the field that has the focus: the status says so
    summary = EVENT_WORDS.twiceStatus;
  }

  // The person left a field of "When": the sentence, the alerts and the questions follow. Not in the middle of a press
  // on a button: what appears under the fields would move the button away, and the click would be lost
  const check = () => afterPress(() => setChecked(whenOf(form.getValues())));

  // An event of the API can end on the next day with an end time after its start time (24 hours over a change of the
  // clocks: 12:00 to 13:00 the next day). Its "End date" shows, and only the person changes it
  const keepsEndDate = initial.end_date !== '' && !endsOnAnotherDay(initial.start_time, initial.end_time);

  // "End date" follows the two times: the next day when the end time is not after the start time, else no field
  const syncEndDate = () => {
    const values = form.getValues();
    const anotherDay = endsOnAnotherDay(values.start_time, values.end_time);
    if (!anotherDay && keepsEndDate) {
      return;
    }
    const next = anotherDay ? nextDay(values.start_date) : '';
    if (values.end_date !== next) {
      form.setValue('end_date', next, { shouldDirty: true });
    }
  };

  const [startTime, endTime, coverAlt, locationVisibility] = useWatch({
    control: form.control,
    name: ['start_time', 'end_time', 'cover_alt', 'location_visibility'],
  });
  const forGoing = locationVisibility === 'going';
  // A room for the members who said Yes can be larger than the ones of today
  const roomPeople = (forGoing ? rooms?.own_people : null) ?? rooms?.max_people ?? 0;
  // "12 members answered Yes.", and what a limit under that number means. Nothing without a Yes answer
  const checkedLimit = limitOf(checkedCapacity);
  const yesLine =
    yesCount === null || yesCount === 0
      ? ''
      : checkedLimit !== null && checkedLimit < yesCount
        ? EVENT_WORDS.answeredYesOverLimit(yesCount)
        : EVENT_WORDS.answeredYes(yesCount);
  const endTimeNotAfterStart = endsOnAnotherDay(startTime, endTime);
  const showEndDate = endTimeNotAfterStart || keepsEndDate;

  const chooseCover = async (file: File) => {
    setCoverError(null);
    setCoverStatus('');
    if (!(ACCEPTED_IMAGE_TYPES as readonly string[]).includes(file.type)) {
      setCoverError('Choose a JPEG, PNG, WebP or GIF image.');
      return;
    }
    if (file.size > MAX_UPLOAD_SIZE_BYTES) {
      setCoverError(`The image is too large (maximum ${MAX_UPLOAD_SIZE_BYTES / (1024 * 1024)} MB).`);
      return;
    }
    setCoverBusy(true);
    waiting.onWaits('cover')(UPLOAD_WAITS);
    // The upload needs a description. The description of the cover stays what the host typed, also when it is empty
    const description = form.getValues('cover_alt').trim() || EVENT_WORDS.coverUploadAlt;
    const result = await knowiiApiClient.communities.uploads.image(community.cuid, file, description);
    setCoverBusy(false);
    waiting.onWaits('cover')(null);
    if (coverInput.current) {
      coverInput.current.value = '';
    }
    if (!result.ok) {
      setCoverError(result.message);
      return;
    }
    setCover({ cuid: result.data.cuid, url: result.data.url });
    setCoverStatus(EVENT_WORDS.coverUploaded);
  };

  const removeCover = () => {
    setCover(null);
    setCoverError(null);
    setCoverStatus(EVENT_WORDS.coverRemoved);
    // The button goes away with the cover: the focus goes to the button that chooses an image
    focusAfterRender(() => coverButton.current);
  };

  /**
   * An error of the server next to its field. False when the form does not show that field now
   */
  const showAtField = (name: string, message: string): boolean => {
    if (name === 'cover_upload_cuid') {
      setCoverError(message);
    } else if (name === 'host_cuid' && choosesHost) {
      setHostError(message);
    } else {
      const field = FIELD_OF[name];
      if (field === undefined || (field === 'meeting_url' && where !== 'address') || (field === 'notes' && !showsAfterEvent)) {
        return false;
      }
      form.setError(field, { message });
    }
    return true;
  };

  /**
   * A request failed. A refused rule (422), a missing right, a failure of the network: above the buttons, with the
   * words of the server; a field error shows next to its field, or above the buttons when the form does not show the field.
   * `saved`: what the requests before this one saved.
   */
  const fail = (result: Extract<ApiMetadataResult<unknown>, { ok: false }>, saved: string | null = null) => {
    let isAtField = false;
    const words = wordsBesideFields(result, (name, message) => {
      const isShown = showAtField(name, message);
      isAtField ||= isShown;
      return isShown;
    });
    // A refused rule can be one of the room. A missing right or a failure of the network never is
    isAboutRoom.current = result.errors['has_room'] !== undefined || (inRoom && result.status === 422);
    // The words about the plan say what the community does not have. What became of the text comes with them
    const notice = planNoticeOf(result);
    setFormError(notice !== null && saved === null ? `${EVENT_WORDS.notSaved} ${words ?? result.message}` : words);
    setOfPlan(notice);
    if (isAtField) {
      refused();
    }
    setSavedBefore(saved);
    setFreeStarts(freeStartsOf(result.metadata));
  };

  /**
   * A free time of the rooms: the event moves there and lasts as long as before. The person saves it with the same button
   */
  const chooseStart = (start: Date) => {
    const { startInstant, endInstant } = resolve(whenOf(form.getValues()), startChoice, endChoice);
    const zone = form.getValues('time_zone');
    if (!startInstant || !endInstant) {
      return;
    }
    const end = new Date(start.getTime() + new Date(endInstant.iso).getTime() - new Date(startInstant.iso).getTime());
    const from = instantToZonedDateTime(start, zone);
    const to = instantToZonedDateTime(end, zone);
    if (from === null || to === null) {
      return;
    }
    const options = { shouldDirty: true };
    form.setValue('start_date', from.date, options);
    form.setValue('start_time', from.time, options);
    form.setValue('end_date', to.date === from.date ? '' : to.date, options);
    form.setValue('end_time', to.time, options);
    // A time that exists twice is the one that the server named
    setStartChoice(storedChoice(from.date, from.time, zone, from.offsetMinutes));
    setEndChoice(storedChoice(to.date, to.time, zone, to.offsetMinutes));
    setChecked(whenOf(form.getValues()));
    setFormError(null);
    setSavedBefore(null);
    setFreeStarts([]);
    setOfPlan(null);
    setChosenStart(EVENT_WORDS.freeStartChosen(formatEventRange(start, end, zone)));
    saveButton.current?.focus();
  };

  // Something that is not on the server. The choices about the clocks alone are not worth a question
  const isChanged =
    form.formState.isDirty ||
    cover?.cuid !== current?.cover?.cuid ||
    inRoom !== (current === null ? startedInRoom : current.has_room === true) ||
    chosenHost?.cuid !== (current === null ? currentUser.cuid : current.host?.cuid);

  /**
   * The event as the server answered it: the buttons, the next save and its toast follow its real state, and only what the person
   * changes after the words of this save (`typed`) is not saved
   */
  const keep = (answer: SpaceEvent, typed: EventFormValues) => {
    setCurrent(answer);
    form.reset(typed, { keepValues: true, keepErrors: true });
    startChoiceAtStart.current = startChoice;
    endChoiceAtStart.current = endChoice;
  };

  /**
   * The event leaves its live room: a session that is open ends with it, so the person who saves says yes first. True: go on
   */
  const mayLeaveRoom = async (ids: readonly [string, string, string]): Promise<boolean> => {
    const room = await knowiiApiClient.communities.events.room.get(...ids);
    if (room.ok ? !room.data.open : room.status === 404) {
      return true;
    }
    const isYes = await new Promise<boolean>((answer) => {
      setRoomQuestion({ words: room.ok ? EVENT_WORDS.endRoomOpen : EVENT_WORDS.endRoomUnknown, answer });
      setIsAsking(true);
    });
    setIsAsking(false);
    return isYes;
  };

  const save = async (intent: Intent, values: EventFormValues, typed: EventFormValues) => {
    setFormError(null);
    setSavedBefore(null);
    setFreeStarts([]);
    setOfPlan(null);
    setChosenStart('');
    setHostError(null);
    setCoverError(null);
    setChecked(whenOf(values));
    setCheckedCapacity(values.capacity);
    const times = resolve(whenOf(values), startChoice, endChoice);
    if (!times.startInstant || !times.endInstant || times.order !== null) {
      // A time that the zone skips, a question without an answer, an end before the start: nothing is sent
      setChoiceMissing(true);
      setFormError(EVENT_WORDS.fixTheFields);
      refused();
      return;
    }
    if (choosesHost && chosenHost === null) {
      setHostError(EVENT_WORDS.hostMissing);
      setFormError(EVENT_WORDS.fixTheFields);
      refused();
      return;
    }
    // A draft can wait for its place. The members read a published event
    const isForMembers = intent === 'publish' || (intent === 'save' && current?.state === 'published');
    if (where === 'place' && values.place.trim() === '' && isForMembers) {
      form.setError('place', { message: EVENT_WORDS.placeMissing });
      setFormError(EVENT_WORDS.fixTheFields);
      refused();
      return;
    }

    const fields = {
      title: values.title,
      body: values.body,
      starts_at: times.startInstant.iso,
      ends_at: times.endInstant.iso,
      time_zone: values.time_zone,
      meeting_url: values.meeting_url === '' ? null : values.meeting_url,
      place: values.place === '' ? null : values.place,
      cover_upload_cuid: cover?.cuid ?? null,
      cover_alt: values.cover_alt === '' ? null : values.cover_alt,
    };
    // Who sees the meeting address, the limit of places (null: no limit) and the replay choice
    const answerFields = {
      location_visibility: values.location_visibility,
      capacity: eventCapacityOf(values.capacity),
      replay_expected: values.replay_expected,
    };
    const tellNow = intent === 'publish' && permissions.canNotifyNow && notifyNow;

    let saved: SpaceEvent;
    if (current === null) {
      const request: EventRequest = {
        ...fields,
        ...answerFields,
        ...(inRoom ? { has_room: true } : {}),
        // Absent: the person who creates the event is its host
        ...(choosesHost && chosenHost !== null && chosenHost.cuid !== currentUser.cuid ? { host_cuid: chosenHost.cuid } : {}),
        state: intent === 'publish' ? 'published' : 'draft',
        ...(tellNow ? { notify_now: true } : {}),
      };
      const created = await knowiiApiClient.communities.events.create(community.cuid, space.cuid, request);
      if (!created.ok) {
        fail(created);
        return;
      }
      // From here it is an event of the server: a second press saves it again, and never makes a second one
      keep(created.data, typed);
      saved = created.data;
    } else {
      // Only what changed: a save of an untouched form changes nothing, and never moves the times of an old event
      const before = startValues(current, readerZone);
      const stored = resolve(whenOf(before), startChoiceAtStart.current, endChoiceAtStart.current);
      const changes: EventUpdateRequest = {};
      if (fields.title !== before.title.trim()) {
        changes.title = fields.title;
      }
      if (fields.body !== before.body) {
        changes.body = fields.body;
      }
      if (
        fields.starts_at !== stored.startInstant?.iso ||
        fields.ends_at !== stored.endInstant?.iso ||
        fields.time_zone !== before.time_zone
      ) {
        changes.starts_at = fields.starts_at;
        changes.ends_at = fields.ends_at;
        changes.time_zone = fields.time_zone;
      }
      if (inRoom !== (current.has_room === true)) {
        changes.has_room = inRoom;
      }
      if ((fields.meeting_url ?? '') !== before.meeting_url) {
        changes.meeting_url = fields.meeting_url;
      }
      if ((fields.place ?? '') !== before.place) {
        changes.place = fields.place;
      }
      if (fields.cover_upload_cuid !== (current.cover?.cuid ?? null)) {
        changes.cover_upload_cuid = fields.cover_upload_cuid;
      }
      if ((fields.cover_alt ?? '') !== before.cover_alt) {
        changes.cover_alt = fields.cover_alt;
      }
      if (answerFields.location_visibility !== current.location_visibility) {
        changes.location_visibility = answerFields.location_visibility;
      }
      if (answerFields.capacity !== current.capacity) {
        changes.capacity = answerFields.capacity;
      }
      if (answerFields.replay_expected !== current.replay_expected) {
        changes.replay_expected = answerFields.replay_expected;
      }
      // After the event (#1516): only the form of a published event that ended shows the two fields. An empty field
      // clears its value
      if (showsAfterEvent) {
        if (values.notes !== before.notes) {
          changes.notes = values.notes;
        }
      }
      // The new host goes with the other changes
      if (choosesHost && chosenHost !== null && chosenHost.cuid !== current.host?.cuid) {
        changes.host_cuid = chosenHost.cuid;
      }

      const ids = [community.cuid, space.cuid, current.cuid] as const;
      if (changes.has_room === false && current.state === 'published' && !(await mayLeaveRoom(ids))) {
        return;
      }
      const updated = await knowiiApiClient.communities.events.update(...ids, changes);
      if (!updated.ok) {
        fail(updated);
        return;
      }
      keep(updated.data, typed);
      saved = updated.data;
      if (intent === 'publish') {
        const published = await knowiiApiClient.communities.events.setState(...ids, 'published', tellNow);
        if (!published.ok) {
          fail(published, EVENT_WORDS.savedNotPublished);
          return;
        }
        // From here the event is published: the form is the one of a published event
        keep(published.data, typed);
        saved = published.data;
      }
    }

    showToast({
      severity: 'success',
      summary: intent === 'publish' ? EVENT_WORDS.eventPublished : intent === 'draft' ? EVENT_WORDS.draftSaved : EVENT_WORDS.changesSaved,
    });
    router.visit(route(EVENT_URL, { ...slugs, eventSlug: saved.slug }));
  };

  // No words of the last answer stay beside the ones of this press
  const clearAnswer = () => {
    setFormError(null);
    setSavedBefore(null);
    setFreeStarts([]);
    setOfPlan(null);
    setChosenStart('');
  };

  const send = (intent: Intent) =>
    form.handleSubmit(
      async (values) => {
        if (busyRef.current) {
          return;
        }
        busyRef.current = true;
        setBusy(intent);
        try {
          // As the fields have them: the values of the save are without the spaces around the words
          await save(intent, values, form.getValues());
        } finally {
          busyRef.current = false;
          setBusy(null);
        }
      },
      () => {
        setChecked(whenOf(form.getValues()));
        setChoiceMissing(true);
        clearAnswer();
        setFormError(EVENT_WORDS.fixTheFields);
        refused();
      },
    );

  /**
   * One save at a time. A busy button keeps the focus (`Button loading`), and a second click does nothing. Nothing goes out while an
   * image waits.
   */
  const submit = (intent: Intent) => (submitEvent?: SyntheticEvent<HTMLFormElement>) => {
    if (waiting.stops(intent === 'publish' ? 'publish' : 'save')) {
      submitEvent?.preventDefault();
      clearAnswer();
      return;
    }
    void send(intent)(submitEvent);
  };

  const describedBy = (...ids: (string | false | undefined)[]) => ids.filter(Boolean).join(' ') || undefined;
  // "Choose 01:59 or earlier, or 03:00 or later", or "23:59 the day before" when the clocks go forward at midnight
  const skippedWords = (local: ZonedDateTime) =>
    local.kind === 'skipped'
      ? (local.beforeIsDayBefore ? EVENT_WORDS.skippedTimeDayBefore : EVENT_WORDS.skippedTime)(local.before, local.after)
      : null;
  const startSkipped = skippedWords(when.startLocal);
  const endSkipped = skippedWords(when.endLocal);
  const startTimeError = errors.start_time?.message ?? startSkipped ?? undefined;
  const endTimeError = errors.end_time?.message ?? endSkipped ?? when.order ?? undefined;

  const twiceQuestion = (
    side: 'start' | 'end',
    local: ZonedDateTime,
    time: string,
    key: string,
    choice: TwiceChoice | null,
    choose: (value: TwiceChoice) => void,
  ) => {
    if (local.kind !== 'twice') {
      return null;
    }
    const summer = utcOffsetLabel(local.summer.iso, checked.time_zone);
    const winter = utcOffsetLabel(local.winter.iso, checked.time_zone);
    const answered = choice?.key === key;
    return (
      <fieldset
        data-invalid={(choiceMissing && !answered) || undefined}
        className="flex flex-col gap-2 rounded-lg border border-border p-3 @2xl:col-span-2"
      >
        <legend className="px-1 text-sm font-bold">
          <span className="sr-only">{side === 'start' ? EVENT_WORDS.twiceStart : EVENT_WORDS.twiceEnd}:</span>{' '}
          {EVENT_WORDS.twiceQuestion(time, summer, winter)}
        </legend>
        {(['summer', 'winter'] as const).map((value) => (
          <label key={value} className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
            <Radio
              name={`event-${side}-clock`}
              value={value}
              checked={answered && choice.value === value}
              onChange={() => choose({ key, value })}
            />
            {value === 'summer' ? EVENT_WORDS.twiceSummer(summer) : EVENT_WORDS.twiceWinter(winter)}
          </label>
        ))}
        {choiceMissing && !answered && <InputError message={EVENT_WORDS.twiceMissing} />}
      </fieldset>
    );
  };

  return (
    <form
      ref={formFields}
      onSubmit={submit(isDraft ? 'draft' : 'save')}
      noValidate
      aria-labelledby="event-form-title"
      className="flex flex-col gap-6"
    >
      <div>
        <InputLabel htmlFor="event-title">{EVENT_WORDS.fieldTitle}</InputLabel>
        <TextInput
          id="event-title"
          wrapperClassName="mt-1"
          required
          maxLength={MAX_LENGTH_EVENT_TITLE}
          invalid={!!errors.title}
          aria-describedby={describedBy(errors.title && 'event-title-error')}
          {...form.register('title')}
        />
        <InputError id="event-title-error" className="mt-2" message={errors.title?.message} />
      </div>

      <div>
        <InputLabel htmlFor="event-body">{EVENT_WORDS.fieldDescription}</InputLabel>
        <AudienceNotice
          id="event-body-readers"
          readers={readersOf(community, space)}
          oncePublished={isDraft}
          // The page of the event shows the host
          underAnotherName={chosenHost?.cuid !== currentUser.cuid}
        />
        <div className="mt-1">
          <Controller
            name="body"
            control={form.control}
            render={({ field }) => (
              <MarkdownEditor
                id="event-body"
                value={field.value}
                onChange={field.onChange}
                onBlur={field.onBlur}
                renderPreview={renderPreview}
                rows={POST_EDITOR_ROWS}
                invalid={!!errors.body}
                images={images}
                onWaits={waiting.onWaits('body')}
                aria-describedby={describedBy(errors.body && 'event-body-error', 'event-body-readers')}
              />
            )}
          />
        </div>
        <InputError id="event-body-error" className="mt-2" message={errors.body?.message} />
      </div>

      <div role="group" aria-labelledby="event-cover-label" className="flex flex-col gap-2">
        <p id="event-cover-label" className="text-sm font-bold">
          {EVENT_WORDS.fieldCover}
        </p>
        {cover && <CoverImage src={cover.url} alt={coverAlt.trim()} className="max-w-md" />}
        <input
          ref={coverInput}
          id="event-cover-file"
          type="file"
          accept={ACCEPTED_IMAGE_TYPES.join(',')}
          className="sr-only"
          tabIndex={-1}
          aria-hidden="true"
          onChange={(changeEvent) => {
            const file = changeEvent.target.files?.[0];
            if (file) {
              void chooseCover(file);
            }
          }}
        />
        <div className="flex flex-wrap items-center gap-2">
          <Button
            ref={coverButton}
            variant="secondary"
            loading={coverBusy}
            data-invalid={coverError !== null || undefined}
            leftIcon={<FaImage aria-hidden="true" />}
            aria-describedby={describedBy('event-cover-hint', coverError !== null && 'event-cover-error')}
            onClick={() => coverInput.current?.click()}
          >
            {cover ? EVENT_WORDS.changeCover : EVENT_WORDS.chooseCover}
          </Button>
          {cover && (
            <Button variant="ghost" disabled={coverBusy} leftIcon={<FaTrash aria-hidden="true" />} onClick={removeCover}>
              {EVENT_WORDS.removeCover}
            </Button>
          )}
        </div>
        <p id="event-cover-hint" className="text-xs text-muted">
          {EVENT_WORDS.coverFormats}
        </p>
        <p role="status" aria-live="polite" className="sr-only">
          {coverStatus}
        </p>
        <InputError id="event-cover-error" message={coverError ?? undefined} />
      </div>

      <div>
        <InputLabel htmlFor="event-cover-alt">{EVENT_WORDS.fieldCoverAlt}</InputLabel>
        <TextInput
          id="event-cover-alt"
          wrapperClassName="mt-1"
          maxLength={MAX_LENGTH_EVENT_COVER_ALT}
          invalid={!!errors.cover_alt}
          aria-describedby={describedBy('event-cover-alt-hint', errors.cover_alt && 'event-cover-alt-error')}
          {...form.register('cover_alt')}
        />
        <p id="event-cover-alt-hint" className="mt-1 text-xs text-muted">
          {EVENT_WORDS.coverAltHint}
        </p>
        <InputError id="event-cover-alt-error" className="mt-2" message={errors.cover_alt?.message} />
      </div>

      <fieldset className="flex flex-col gap-4 rounded-xl border border-border p-4">
        <legend className="px-1 text-base font-extrabold">{EVENT_WORDS.when}</legend>
        <div className="grid grid-cols-1 gap-4 @2xl:grid-cols-2">
          <div>
            <InputLabel htmlFor="event-start-date">{EVENT_WORDS.startDate}</InputLabel>
            <TextInput
              id="event-start-date"
              type="date"
              wrapperClassName="mt-1"
              required
              invalid={!!errors.start_date}
              aria-describedby={describedBy(errors.start_date && 'event-start-date-error')}
              {...form.register('start_date', { onChange: syncEndDate, onBlur: check })}
            />
            <InputError id="event-start-date-error" className="mt-2" message={errors.start_date?.message} />
          </div>
          <div>
            <InputLabel htmlFor="event-start-time">{EVENT_WORDS.startTime}</InputLabel>
            <TextInput
              id="event-start-time"
              type="time"
              wrapperClassName="mt-1"
              required
              invalid={startTimeError !== undefined}
              aria-describedby={describedBy(startTimeError !== undefined && 'event-start-time-error')}
              {...form.register('start_time', { onChange: syncEndDate, onBlur: check })}
            />
            <InputError id="event-start-time-error" className="mt-2" message={startTimeError} />
          </div>
          {twiceQuestion('start', when.startLocal, checked.start_time, when.startKey, startChoice, setStartChoice)}
          <div>
            <InputLabel htmlFor="event-end-time">{EVENT_WORDS.endTime}</InputLabel>
            <TextInput
              id="event-end-time"
              type="time"
              wrapperClassName="mt-1"
              required
              invalid={endTimeError !== undefined}
              aria-describedby={describedBy(endTimeError !== undefined && 'event-end-time-error')}
              {...form.register('end_time', { onChange: syncEndDate, onBlur: check })}
            />
            <InputError id="event-end-time-error" className="mt-2" message={endTimeError} />
          </div>
          {showEndDate && (
            <div>
              <InputLabel htmlFor="event-end-date">{EVENT_WORDS.endDate}</InputLabel>
              <TextInput
                id="event-end-date"
                type="date"
                wrapperClassName="mt-1"
                invalid={!!errors.end_date}
                aria-describedby={describedBy(endTimeNotAfterStart && 'event-end-date-hint', errors.end_date && 'event-end-date-error')}
                {...form.register('end_date', { onBlur: check })}
              />
              {endTimeNotAfterStart && (
                <p id="event-end-date-hint" className="mt-1 text-xs text-muted">
                  {EVENT_WORDS.endDateHint}
                </p>
              )}
              <InputError id="event-end-date-error" className="mt-2" message={errors.end_date?.message} />
            </div>
          )}
          {twiceQuestion('end', when.endLocal, checked.end_time, when.endKey, endChoice, setEndChoice)}
          <div className="@2xl:col-span-2">
            <label id="event-time-zone-label" htmlFor="event-time-zone" className="block text-sm font-bold text-primary">
              {EVENT_WORDS.timeZone}
            </label>
            <div className="mt-1">
              <Controller
                name="time_zone"
                control={form.control}
                render={({ field }) => (
                  <Combobox<string>
                    id="event-time-zone"
                    aria-labelledby="event-time-zone-label"
                    options={zoneOptions}
                    pinned={pinnedZones}
                    value={field.value === '' ? null : field.value}
                    placeholder={EVENT_WORDS.timeZonePlaceholder}
                    invalid={!!errors.time_zone}
                    aria-describedby={describedBy(errors.time_zone && 'event-time-zone-error')}
                    onChange={(zone) => {
                      field.onChange(zone);
                      // A choice in the list is one step, like leaving a field
                      setChecked({ ...whenOf(form.getValues()), time_zone: zone });
                    }}
                  />
                )}
              />
            </div>
            <InputError id="event-time-zone-error" className="mt-2" message={errors.time_zone?.message} />
          </div>
        </div>
        {/* Always in the page and in the accessibility tree: a screen reader reads each change, the first one too. Empty,
            it takes no room, but it is never `display: none`. It changes when a field is left, never at each key */}
        <p role="status" aria-live="polite" data-slot="event-when-summary" className="text-sm empty:sr-only">
          {summary}
        </p>
      </fieldset>

      <fieldset className="flex flex-col gap-4 rounded-xl border border-border p-4">
        <legend className="px-1 text-base font-extrabold">{EVENT_WORDS.where}</legend>
        <div className="flex flex-col gap-1">
          {/* The rooms can go while the form is open: a chosen "Here" stays, or no choice would be there */}
          {([...(rooms === null && noRooms === undefined && !inRoom ? [] : ['room' as const]), 'address', 'place'] as const).map(
            (value) => (
              <label
                key={value}
                className="flex min-h-11 cursor-pointer items-center gap-3 has-disabled:cursor-not-allowed has-disabled:text-muted md:min-h-0 md:py-1"
              >
                <Radio
                  name="event-where"
                  value={value}
                  checked={where === value}
                  disabled={value === 'room' && rooms === null}
                  onChange={() => chooseWhere(value)}
                  aria-describedby={describedBy(
                    value === 'room' && planNotice !== undefined && 'event-room-plan',
                    value === 'room' && inRoom && 'event-room-size',
                  )}
                />
                {WHERE_LABELS[value]}
              </label>
            ),
          )}
        </div>
        {/* As the line under it: it comes and goes with the choice */}
        <div role="status" aria-live="polite" className="empty:sr-only">
          {planNotice && <PlanRefusal notice={planNotice} id="event-room-plan" inForm />}
        </div>
        {/* Always in the page and in the accessibility tree (empty, it takes no room): read when the choice is the room */}
        <p id="event-room-size" role="status" aria-live="polite" className="text-sm empty:sr-only">
          {inRoom && rooms !== null ? EVENT_WORDS.roomSize(roomPeople, rooms.longest_minutes) : ''}
        </p>
        {where === 'address' && (
          <div>
            <InputLabel htmlFor="event-meeting-url">{EVENT_WORDS.fieldMeetingUrl}</InputLabel>
            <TextInput
              id="event-meeting-url"
              type="url"
              inputMode="url"
              autoComplete="off"
              wrapperClassName="mt-1"
              invalid={!!errors.meeting_url}
              aria-describedby={describedBy('event-meeting-url-hint', errors.meeting_url && 'event-meeting-url-error')}
              {...form.register('meeting_url')}
            />
            <p id="event-meeting-url-hint" className="mt-1 text-xs text-muted">
              {forGoing ? EVENT_WORDS.meetingUrlHintGoing : EVENT_WORDS.meetingUrlHint}
            </p>
            <InputError id="event-meeting-url-error" className="mt-2" message={errors.meeting_url?.message} />
          </div>
        )}

        <div>
          <InputLabel htmlFor="event-place">{where === 'place' ? EVENT_WORDS.fieldPlace : EVENT_WORDS.placeToo}</InputLabel>
          <TextInput
            id="event-place"
            wrapperClassName="mt-1"
            maxLength={MAX_LENGTH_EVENT_PLACE}
            invalid={!!errors.place}
            aria-describedby={describedBy('event-place-hint', errors.place && 'event-place-error')}
            {...form.register('place')}
          />
          <p id="event-place-hint" className="mt-1 text-xs text-muted">
            {forGoing ? EVENT_WORDS.placeHintGoing : EVENT_WORDS.placeHint}
          </p>
          <InputError id="event-place-error" className="mt-2" message={errors.place?.message} />
        </div>
      </fieldset>

      <fieldset
        className="flex flex-col gap-1"
        data-invalid={!!errors.location_visibility || undefined}
        aria-describedby={describedBy(
          forGoing && !inRoom && 'event-location-visibility-hint',
          errors.location_visibility && 'event-location-visibility-error',
        )}
      >
        <legend className="mb-1 text-sm font-bold text-primary">
          {inRoom ? EVENT_WORDS.whoJoins : EVENT_WORDS.fieldLocationVisibility}
        </legend>
        <Controller
          name="location_visibility"
          control={form.control}
          render={({ field }) => (
            <>
              {(['members', 'going'] as const).map((value) => (
                <label key={value} className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0 md:py-1">
                  <Radio
                    name={field.name}
                    value={value}
                    checked={field.value === value}
                    onChange={() => field.onChange(value)}
                    onBlur={field.onBlur}
                  />
                  {value === 'members' ? EVENT_WORDS.locationVisibilityMembers : EVENT_WORDS.locationVisibilityGoing}
                </label>
              ))}
            </>
          )}
        />
        {/* Shows with "Members who answer Yes". Always in the page and in the accessibility tree (empty, it takes no room,
            but it is never `display: none`), so that a screen reader reads it when it comes */}
        <p id="event-location-visibility-hint" role="status" aria-live="polite" className="text-xs text-muted empty:sr-only">
          {forGoing && !inRoom ? EVENT_WORDS.locationVisibilityGoingHint : ''}
        </p>
        <InputError id="event-location-visibility-error" className="mt-1" message={errors.location_visibility?.message} />
      </fieldset>

      <div>
        <InputLabel htmlFor="event-capacity">{EVENT_WORDS.fieldCapacity}</InputLabel>
        <TextInput
          id="event-capacity"
          // Digits in a text field: a native number field gives an empty value for a text that is no number, and an
          // empty value means "no limit"
          type="text"
          inputMode="numeric"
          autoComplete="off"
          wrapperClassName="mt-1 max-w-40"
          invalid={!!errors.capacity}
          aria-describedby={describedBy(
            'event-capacity-hint',
            yesLine !== '' && 'event-capacity-status',
            errors.capacity && 'event-capacity-error',
          )}
          {...form.register('capacity', { onBlur: () => afterPress(() => setCheckedCapacity(form.getValues('capacity'))) })}
        />
        <p id="event-capacity-hint" className="mt-1 text-xs text-muted">
          {!inRoom || rooms === null
            ? EVENT_WORDS.capacityHint
            : forGoing
              ? (roomPeople > rooms.max_people ? EVENT_WORDS.capacityHintRoomLowered : EVENT_WORDS.capacityHintRoomGoing)(rooms.max_people)
              : EVENT_WORDS.capacityHintRoomMembers(rooms.max_people)}
        </p>
        {/* "12 members answered Yes.", and what a limit under that number means: a hint, never an error. Always in the
            page and in the accessibility tree. It changes when the field is left, never at each key */}
        <p
          id="event-capacity-status"
          role="status"
          aria-live="polite"
          data-slot="event-capacity-status"
          className="mt-1 text-sm empty:sr-only"
        >
          {yesLine}
        </p>
        <InputError id="event-capacity-error" className="mt-2" message={errors.capacity?.message} />
      </div>

      <div>
        <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
          <Controller
            name="replay_expected"
            control={form.control}
            render={({ field }) => (
              <Checkbox
                name={field.name}
                checked={field.value}
                onChange={(changeEvent) => field.onChange(changeEvent.target.checked)}
                onBlur={field.onBlur}
                aria-invalid={!!errors.replay_expected || undefined}
                aria-describedby={describedBy('event-replay-hint', errors.replay_expected && 'event-replay-error')}
              />
            )}
          />
          <span className="text-sm font-bold">{EVENT_WORDS.replayExpected}</span>
        </label>
        <p id="event-replay-hint" className="mt-1 text-xs text-muted">
          {EVENT_WORDS.replayExpectedHint}
        </p>
        <InputError id="event-replay-error" className="mt-2" message={errors.replay_expected?.message} />
      </div>

      {showsAfterEvent && (
        <fieldset id="event-after" className="flex flex-col gap-4 rounded-xl border border-border p-4">
          <legend className="px-1 text-base font-extrabold">{EVENT_WORDS.afterEventLegend}</legend>
          <div>
            <InputLabel htmlFor="event-notes">{EVENT_WORDS.fieldNotes}</InputLabel>
            <div className="mt-1">
              <Controller
                name="notes"
                control={form.control}
                render={({ field }) => (
                  <MarkdownEditor
                    id="event-notes"
                    value={field.value}
                    onChange={field.onChange}
                    onBlur={field.onBlur}
                    renderPreview={renderPreview}
                    rows={POST_EDITOR_ROWS}
                    invalid={!!errors.notes}
                    images={images}
                    onWaits={waiting.onWaits('notes')}
                    aria-describedby={describedBy('event-notes-who', errors.notes && 'event-notes-error')}
                  />
                )}
              />
            </div>
            <p id="event-notes-who" className="mt-1 text-xs text-muted">
              {EVENT_WORDS.notesWho}
            </p>
            <InputError id="event-notes-error" className="mt-2" message={errors.notes?.message} />
          </div>
        </fieldset>
      )}

      {choosesHost && (
        <div>
          <MemberPicker
            id="event-host"
            label={EVENT_WORDS.fieldHost}
            communityCuid={community.cuid}
            value={host}
            onChange={(members) => {
              setHost(members);
              setHostError(null);
            }}
            excludeCuids={[]}
            max={1}
            hint={EVENT_WORDS.hostHint}
            fullPlaceholder={EVENT_WORDS.hostChosenPlaceholder}
            invalid={hostError !== null}
            errorId={hostError !== null ? 'event-host-error' : undefined}
          />
          <InputError id="event-host-error" className="mt-2" message={hostError ?? undefined} />
        </div>
      )}

      <div ref={saveBlock} className="flex scroll-my-4 flex-col gap-3 border-t border-border pt-4">
        {/* A refusal of the server (422), or what stops the save: always in the page and in the accessibility tree (empty,
            it takes no room, but it is never `display: none`), read when it comes */}
        <div role="alert" data-slot="event-form-error" className="text-sm font-bold text-danger-text empty:sr-only">
          {/* The free times stand under the sentence that names them */}
          {waiting.why ??
            (freeStarts.length > 0 ? [savedBefore, formError] : [formError, savedBefore]).filter((words) => words !== null).join(' ')}
        </div>
        {ofPlan?.plan_url !== undefined && <SeePlans href={ofPlan.plan_url} inForm className="self-start" />}
        {freeStarts.length > 0 && (
          <div role="group" aria-labelledby="event-free-starts" className="flex flex-wrap items-center gap-2">
            <span id="event-free-starts" className="text-sm">
              {EVENT_WORDS.chooseFreeStart}
            </span>
            {freeStarts.map((start) => (
              <Button key={start.toISOString()} variant="secondary" className="max-md:h-11" onClick={() => chooseStart(start)}>
                {freeStartLabel(start, checked.time_zone, checked.start_date)}
              </Button>
            ))}
          </div>
        )}
        <p role="status" aria-live="polite" data-slot="event-chosen-start" className="text-sm font-bold empty:sr-only">
          {chosenStart}
        </p>
        {isDraft && permissions.canNotifyNow && (
          <div>
            <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
              <Checkbox
                checked={notifyNow}
                onChange={(changeEvent) => setNotifyNow(changeEvent.target.checked)}
                aria-describedby="event-publish-now-hint"
              />
              <span className="text-sm font-bold">{EVENT_WORDS.publishNow}</span>
            </label>
            <p id="event-publish-now-hint" className="mt-1 text-xs text-muted">
              {EVENT_WORDS.publishNowHint}
            </p>
          </div>
        )}
        <div className="flex flex-wrap items-center gap-2">
          {isDraft ? (
            <>
              <Button type="submit" variant="secondary" loading={busy === 'draft'}>
                {EVENT_WORDS.saveAsDraft}
              </Button>
              <Button ref={saveButton} loading={busy === 'publish'} onClick={() => submit('publish')()}>
                {EVENT_WORDS.publish}
              </Button>
            </>
          ) : (
            <Button ref={saveButton} type="submit" loading={busy === 'save'}>
              {EVENT_WORDS.saveChanges}
            </Button>
          )}
          <Link href={cancelHref} className={buttonClasses({ variant: 'ghost' })}>
            {EVENT_WORDS.cancel}
          </Link>
        </div>
      </div>
      {/* An image that came during the save is not in it */}
      <LeaveGuard when={(isChanged && busy === null) || waiting.isWaiting} />
      <ConfirmDialog
        open={isAsking}
        onClose={() => roomQuestion?.answer(false)}
        title={EVENT_WORDS.endRoomTitle}
        description={roomQuestion?.words}
        confirmLabel={EVENT_WORDS.endRoomConfirm}
        onConfirm={() => roomQuestion?.answer(true)}
      />
    </form>
  );
}
