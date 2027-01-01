import type { EventAnswerValue } from '@knowii/common';
import { isolate } from '@knowii/common';

/**
 * The three answers, in the words of the design (3.6)
 */
const ANSWER_NAMES: Record<EventAnswerValue, string> = { yes: 'Yes', replay: 'Replay only', no: 'No' };

/**
 * "12 members", "1 member"
 */
const members = (count: number) => (count === 1 ? '1 member' : `${count} members`);

/**
 * The words of the screens of events (#1514, #1515, ADR 0053), in one place. A text marked [Q] is a text where the
 * design is silent: the owner confirmed these words on 2026-11-20. A text marked [W] is a text of the screens of the
 * answers, of the calendar file and of "Your events" (#1515) that the design does not give: a proposal that waits for the
 * owner. A word changes here, and nowhere else. The specs read these values. The [W] words of slice E3 (#1516: after the
 * event, and "cancel it first") are proposals too; the sentence about the agreement of the people in a recording is the
 * one that the owner approved on 2026-11-17.
 */
export const EVENT_WORDS = {
  // The list of an events space (design 6.1)
  newEvent: 'New event',
  upcoming: 'Upcoming',
  past: 'Past',
  scopesLabel: 'Events',
  // The names of the two lists, for screen readers
  upcomingList: 'Upcoming events',
  pastList: 'Past events',
  loadOlder: 'Load older',
  // [Q] The design names only "Load older" (the past list)
  loadMore: 'Load more',
  // "20 more loaded": the real number of new cards
  loaded: (count: number) => `${count} more loaded`,
  // What the status says after a press on "Upcoming" or "Past": the name of the list that opened, and how many events
  // it holds. [Q] The form of the count
  scopeOpened: (name: string, count: number) => `${name}: ${count}`,
  // [Q] The four texts of the empty lists
  emptyUpcomingTitle: 'No upcoming events',
  emptyUpcomingDescription: 'Events that are planned will show here.',
  emptyPastTitle: 'No past events',
  emptyPastDescription: 'Events that ended will show here.',

  // The labels of a state: always text, never a color alone (design 11.2)
  draft: 'Draft',
  cancelled: 'Cancelled',
  happeningNow: 'Happening now',
  // The chat of the live sessions (#1935)
  chatOfSessions: 'Chat of the sessions',
  messageGone: 'This message is not available. It was deleted, or you may not read it.',
  over: 'This event is over',
  // [Q] Who sees a draft, on its page
  draftNotice: 'Draft. Only the host, the owner and the admins see it.',

  // The host
  hostedBy: (name: string) => `Hosted by ${isolate(name)}`,
  deletedMember: 'Deleted member',
  host: 'Host',
  // ADR 0053 point 5: for the owner and the admins, when another member created the event
  createdBy: 'Created by',

  // The times (design 4.3)
  // The time follows it, in a `time` element: "The host's time: Wednesday 18 November, 17:00 Central European ..."
  hostTimeLabel: "The host's time:",

  // The meeting block (design 3.7, 6.2 point 4)
  meeting: 'Meeting',
  joinMeeting: 'Join the meeting',
  opensInNewTab: 'Opens in a new tab',
  place: 'Place',
  meetingToCome: 'Meeting address to come',
  meetingInRoom: 'This event is here, in a live room.',
  meetingForMembers: 'The meeting address is for members.',
  signIn: 'Sign in',
  // [W] A member of an event whose address is for the members who answer Yes, while the event takes answers
  meetingForYes: 'The meeting address is for the members who answer Yes.',
  // [W] The same member, when the event takes no answers any more (cancelled, over)
  meetingForYesClosed: 'The meeting address is for the members who answered Yes.',
  // The same two for an event in a live room (rooms design, section 4)
  roomForYes: 'The room is for the members who answer Yes.',
  roomForYesClosed: 'The room is for the members who answered Yes.',

  // The answer of a member (#1515, design 3.6, 6.4 and 11.4)
  yourAnswer: 'Your answer',
  answerNames: ANSWER_NAMES,
  // What the status says after a save: "Saved: Yes"
  saved: (answer: EventAnswerValue) => `Saved: ${ANSWER_NAMES[answer]}`,
  // Who sees the answer (design 10.1 point 3, in the words of the approved policy sentence: question 4 of the E2 brief)
  answerPrivacy: 'The host and the team see your answer (Yes or Replay only). Other members do not.',
  signInToAnswer: 'Sign in to answer',
  // [W] A radio cannot be unchecked: a button clears the answer
  clearAnswer: 'Clear my answer',
  // [W] What the status says after a clear
  answerCleared: 'Answer cleared',
  // The question before a member with a Yes on a full event leaves it (the words of the owner, 2026-11-20)
  giveUpPlaceQuestion: 'Give up your place?',
  giveUpPlaceExplanation: 'This event is full. If you change your answer, another member can take your place.',
  giveUpPlaceConfirm: 'Give up my place',
  keepPlace: 'Keep my place',
  // [W] The old answer of a member, as text, on an event that takes no answers: "Your answer: Yes"
  oldAnswer: (answer: EventAnswerValue) => `Your answer: ${ANSWER_NAMES[answer]}`,
  // The places that are left, with a limit (design 7.6 point 4). [W] "1 place left"
  placesLeft: (count: number) => (count === 1 ? '1 place left' : `${count} places left`),
  full: 'Full',

  // The labels of a card and of "Next events" (design 6.1 point 4). [W] "You said Replay only" and "You said No"
  youSaid: (answer: EventAnswerValue) => `You said ${ANSWER_NAMES[answer]}`,

  // "Answers", for the host, the owner and the admins (design 6.4 point 3)
  answers: 'Answers',
  // [W] Everything of the dialog below
  answersDescription: 'The host, the owner and the admins see this list. Other members do not.',
  answersFilter: 'Answers to show',
  // "Yes (12)", "Replay only (3)"
  answersOf: (answer: EventAnswerValue, count: number) => `${ANSWER_NAMES[answer]} (${count})`,
  placesTaken: (taken: number, limit: number) => `${taken} of ${limit} places taken`,
  answeredNo: (count: number) => (count === 0 ? 'No member answered No.' : `${members(count)} answered No.`),
  nobodyAnswered: (answer: EventAnswerValue) => `Nobody answered ${ANSWER_NAMES[answer]} yet`,
  // For screen readers, while the names load
  answersLoading: 'Loading the answers',
  answersNotLoaded: 'The answers did not load.',
  // The name of the list of the members: "Members who answered Yes"
  answersList: (answer: EventAnswerValue) => `Members who answered ${ANSWER_NAMES[answer]}`,

  // The actions of the event page. [Q] The design puts the menu in the form, which a moderator cannot open
  edit: 'Edit',
  publish: 'Publish',
  actionsMenu: 'Event actions',
  cancelEvent: 'Cancel event',
  publishAgain: 'Publish again',
  backToDraft: 'Back to draft',
  duplicate: 'Duplicate',
  delete: 'Delete',
  // [Q] The two questions
  cancelQuestion: 'Cancel this event?',
  cancelExplanation: 'It stays visible with the label Cancelled.',
  cancelConfirm: 'Cancel event',
  deleteQuestion: 'Delete this event?',
  // [W] #1516: the delete takes the comments and the answers with it
  deleteExplanation: 'Its comments and the answers of members are deleted too. This cannot be undone.',
  deleteWithReplayExplanation: 'Its replay, its comments and the answers of members are deleted too. This cannot be undone.',
  // [W] #1516: a published event that members still expect is cancelled first (design 7.2 point 3)
  cancelFirstQuestion: 'Cancel this event first?',
  cancelFirstExplanation: 'Members answered Yes or Replay only. Cancel it first, so members are told.',
  keep: 'Keep the event',
  eventDeleted: 'Event deleted',
  eventCancelled: 'Event cancelled',
  eventBackToDraft: 'Event back to draft',
  eventDuplicated: 'Event duplicated. This is the copy.',

  // The form of the host (design 4.2, 6.3, 11.1)
  newEventTitle: 'New event',
  editEventTitle: 'Edit the event',
  fieldTitle: 'Title',
  fieldDescription: 'Description',
  // [Q] The cover and its description
  fieldCover: 'Cover',
  chooseCover: 'Choose an image',
  changeCover: 'Change the image',
  removeCover: 'Remove the cover',
  coverFormats: 'JPEG, PNG, WebP or GIF, up to 10 MB. It shows in a 16:9 box.',
  coverUploaded: 'Cover added',
  coverRemoved: 'Cover removed',
  fieldCoverAlt: 'Cover description',
  coverAltHint: 'Leave empty when the image is decoration',
  // [Q] The description that the upload needs when the host typed none (never stored as the description of the cover)
  coverUploadAlt: 'Cover of an event',
  when: 'When',
  startDate: 'Start date',
  startTime: 'Start time',
  endTime: 'End time',
  // [Q] Shown only when the end time is not after the start time, set to the next day
  endDate: 'End date',
  endDateHint: 'The end time is not after the start time: the event ends on this day.',
  timeZone: 'Time zone',
  timeZonePlaceholder: 'Choose a time zone',
  // [Q] The design writes "In your zone:" in 4.2 and "For you:" in 4.5: one wording
  inYourZone: (time: string) => `In your zone: ${time}.`,
  inYourZoneTheSame: 'In your zone: the same.',
  skippedTime: (before: string, after: string) =>
    `This time does not exist in this zone. Choose ${before} or earlier, or ${after} or later.`,
  // The clocks go forward at midnight (the Azores, Cairo, Santiago, Havana): the last time before the gap is on the
  // day before the date of the field
  skippedTimeDayBefore: (before: string, after: string) =>
    `This time does not exist in this zone. Choose ${before} the day before or earlier, or ${after} or later.`,
  // What the status of "When" says when the question below appears
  twiceStatus: 'This time exists twice on this day. Choose summer time or winter time below.',
  twiceQuestion: (time: string, summerOffset: string, winterOffset: string) =>
    `${time} in summer time (${summerOffset}) or in winter time (${winterOffset})?`,
  twiceSummer: (offset: string) => `Summer time (${offset})`,
  twiceWinter: (offset: string) => `Winter time (${offset})`,
  twiceStart: 'The start',
  twiceEnd: 'The end',
  twiceMissing: 'Choose summer time or winter time',
  endBeforeStart: 'The end must be after the start',
  tooLong: (hours: number) => `An event lasts ${hours} hours at most`,
  // "Where" (#1933, rooms design 3.1)
  where: 'Where',
  whereRoom: 'Here, in a live room',
  whereAddress: 'At another address',
  // A change to an address or a place while people can be in the room
  endRoomTitle: 'End the session in the live room?',
  endRoomOpen: 'The room is open now. When you save this change, the session ends for everybody who is in it.',
  endRoomUnknown: 'We cannot see at the moment if the room is open. If it is, this change ends the session for everybody who is in it.',
  endRoomConfirm: 'End the session and save',
  wherePlace: 'In a place',
  roomSize: (people: number, minutes: number) =>
    `This room holds ${people} people: the host and ${people - 1} more. An event in it lasts ${durationInWords(minutes)} at most.`,
  placeToo: 'Also in a place (optional)',
  whoJoins: 'Who can join the room',
  capacityHintRoomGoing: (people: number) => `Leave empty for all the places of the room: ${people - 1}, and one for the host.`,
  // The operator lowered the size of the rooms, and more members said Yes before than it takes now
  capacityHintRoomLowered: (people: number) => `Leave empty: a new Yes is possible while fewer than ${people - 1} members said Yes.`,
  capacityHintRoomMembers: (people: number) => `Leave empty: every member can answer Yes. The first ${people} people get in.`,
  chooseFreeStart: 'Choose one of them:',
  freeStartChosen: (when: string) => `Now: ${when}. Nothing is saved yet.`,
  fieldMeetingUrl: 'Meeting address',
  meetingUrlHint: 'An address that starts with https://. Only members see it.',
  // [W] The hint when the address is for the members who answer Yes
  meetingUrlHintGoing: 'An address that starts with https://. Only members who answer Yes see it.',
  fieldPlace: 'Place',
  placeMissing: 'Write where it takes place.',
  placeHint: 'For example a street address. Only members see it.',
  // [W]
  placeHintGoing: 'For example a street address. Only members who answer Yes see it.',
  // The three fields of the answers (#1515, design 6.3 point 2). [W] Every text below, except "A replay will exist"
  fieldLocationVisibility: 'Who sees the meeting address and the place',
  locationVisibilityMembers: 'Every member',
  locationVisibilityGoing: 'Members who answer Yes',
  locationVisibilityGoingHint: 'The host, the owner and the admins always see them.',
  fieldCapacity: 'Limit of places',
  capacityHint: 'Leave empty for no limit. Only the Yes answers take a place.',
  // "12 members answered Yes.", under the limit of a published or cancelled event
  answeredYes: (count: number) => `${members(count)} answered Yes.`,
  // The same line when the typed limit is under that number: a hint, the save is not stopped
  answeredYesOverLimit: (count: number) => `${members(count)} answered Yes. Nobody is removed. No other member can answer Yes.`,
  replayExpected: 'A replay will exist',
  replayExpectedHint: 'Members can then answer Replay only.',
  fieldHost: 'Host',
  hostHint: 'One member. Type a name, then choose with the arrows and Enter.',
  hostPlaceholder: 'Name or username',
  hostChosenPlaceholder: 'Remove the host to choose another member',
  hostMissing: 'Choose a host',
  saveAsDraft: 'Save as draft',
  saveChanges: 'Save changes',
  // [Q] "Publish now" and its hint
  publishNow: 'Publish now',
  publishNowHint: 'Without it, members are told after 5 minutes.',
  cancel: 'Cancel',
  // [Q] The three texts after a save
  draftSaved: 'Draft saved',
  eventPublished: 'Event published',
  changesSaved: 'Changes saved',
  fixTheFields: 'Not saved. Some fields need a change: see the message next to each one.',
  // Before the words about the plan of the community (#1910): they do not say it
  notSaved: 'Not saved.',
  // [Q] A publication takes two or three requests. What is saved when a later one fails, after the message of the server
  savedNotPublished: 'Your changes are saved. The event is not published.',

  // After the event (#1516, design 2.4 and 6.2 point 2): the section of the page
  // [W]
  afterEvent: 'After the event',
  // [W] A replay link that is not of the two video hosts of lessons
  watchReplay: 'Watch the replay',
  // The film or the link that a person had the focus in is gone, and the title of the section has the focus now
  replayGone: 'The replay is not here any more.',
  replayIsAnother: 'This is another replay now.',
  // [W] For a member, when the host said that a replay will exist and no link is there yet
  replayPlanned: 'The host plans a replay. It shows here when the host adds it.',
  // [W] Before the end, under the answer (#1941): where the replay comes, who decides it, and whether we tell this reader. It promises no time.
  // `isTeam`: whoever publishes it is not told
  replayComes: (answer: EventAnswerValue | null, { isMuted = false, isFull = false, isTeam = false } = {}) => {
    const comes = 'comes on this page when the host publishes it';
    const first = answer === 'replay' ? `The replay ${comes}` : `A replay is planned${answer === 'yes' ? ' too' : ''}. It ${comes}`;
    if (isTeam) {
      return `${first}.`;
    }
    if (isMuted) {
      return `${first}. You muted this space, so we do not tell you.`;
    }
    return answer === 'yes' || answer === 'replay'
      ? `${first}, and we tell you then.`
      : `${first}. To be told then, choose ${answer === 'no' || isFull ? '' : '\u201cYes\u201d or '}\u201cReplay only\u201d.`;
  },
  // [W] Somebody went out, and the replay is made again without them (#1941). It says nothing about who, or why. It is
  // published by itself, or a person does it when nobody has watched a session of it: so it promises no moment
  replayAgain: 'We are making this replay again. You can watch it here when it is published.',
  replayIsBack: 'You can watch the replay again.',
  // [W]
  notes: 'Notes',
  // [W] The link of the people who change the event to its form
  addNotes: 'Add notes',
  editNotes: 'Edit the notes',
  // [W] The replay (#1936). The sentence of the design (3.4), 7 days after the end or once the team said it
  replayUnavailable: 'The replay is not available for this session.',
  replay: 'Replay',
  replayBadges: {
    missing: 'No replay yet',
    unpublished: 'Not published',
    published: 'Published',
    none: 'No replay',
    uploading: 'Uploading',
    waiting: 'Waiting',
    making: 'Being made',
    failed: 'Not made',
    again: 'Being made again',
    kept: 'Cannot be published',
  },
  // [W] A film of this server, before it is ready (#1937, #1940): the words of the rooms design (7.5), put together by filmInWords().
  // They say no time that nobody knows, and never who said yes
  replayFilmStates: {
    uploading: 'The film of the replay is being uploaded.',
    recorded: 'We look at the recording of this session now. Its replay comes next if there is something in it.',
    waiting: 'We make the replay when the live rooms are quiet.',
    onceMore: 'Something was missing in the film, so we make it once more.',
    noWait: 'You do not have to wait here.',
    notYet: 'The replay could not be made yet.',
    noSpace: 'There is too little space for the replay at the moment.',
    noAnswer: 'The server cannot make the replay at the moment.',
    again: 'We try again by ourselves.',
    isSafe: (day: string) => `The recording is safe until ${day}.`,
    making: (percent: number) => (percent > 0 ? `The replay is being made: ${percent}\u00a0%.` : 'The replay is being made.'),
    made: 'The replay is made. We store it now.',
    madeNoSpace: 'The replay is made, but there is too little space to store it at the moment.',
    madeNoPlace: 'The replay is made, but we cannot store it at the moment.',
    failed: 'The replay could not be made.',
    isSafeToTry: (day: string) => `The recording is safe until ${day}, so you can try again.`,
    empty: 'There is no replay: the recording has no picture and no sound that we can use. Only the people who say yes are recorded.',
    // Nobody pressed "Record" in a session whose replay was planned (#1939)
    notRecorded: 'This session was not recorded, so no replay comes by itself. To give the members one, add its link here.',
    expired: 'There is no replay: a recording stays for a limited time, and this time is over.',
    // After somebody was taken out (#1941)
    failedAgain: 'Somebody was taken out of this replay, and it could not be made again.',
    // Also when somebody is left, and nothing of them can be used
    emptyAgain: 'There is no replay any more: somebody was taken out of it, and nothing that we can use is left in the recording.',
    expiredAgain: 'There is no replay any more: somebody was taken out of it, and its recording was deleted before we could make it again.',
    takenOut: 'There is no replay any more: somebody was taken out of it, and we could not make it again. You can add a link in its place.',
  },
  replayRemoveFirst: 'To use a link in its place, remove this first.',
  // [W] A link and a recording (#1940)
  replayRecordedToo: 'This session was recorded too. Remove the link to use the recording in its place.',
  // [W] For a film that is ready (#1940): "For about 3 minutes, ..."
  replayMissing: (time: string) => `For about ${time}, a voice or a picture is missing in the film.`,
  replayPublishFrom: (time: string) => `You can publish it when the event is over: ${time}.`,
  replayPublishNever: 'You can publish it when the event is published and over.',
  replayUntilRestored: 'The event is cancelled, so members do not see it. When the event is published again, the replay is as it was.',
  // Somebody waits for an answer, so the replay can change meanwhile
  replayCancelled: 'The event is cancelled, so members do not see it.',
  replayTryAgain: 'Try again',
  replayTryAgainQuestion: 'Try to make the replay again?',
  replayTryAgainExplanation: 'We try up to three more times. You do not have to wait here.',
  replayRemoveRecordingQuestion: 'Remove this replay and its recording?',
  replayRemoveRecordingExplanation: 'No replay is made. What was recorded at this event goes too, and it cannot come back.',
  replayRemoveRestExplanation: 'What is left of the recording goes too, and it cannot come back. Then you can add a link in its place.',
  replayReadyToCheck: 'The replay is ready to check.',
  // [W] "Film, 1 h 2 min, 412 MB"
  replayFilm: (film: string) => `Film, ${film}`,
  // [W] Who is in the film of a recording (#1941): "In this replay: Ada, Bob, and 2 deleted members.", or "..., and 55 more."
  replayPeople: (names: string) => `In this replay: ${names}.`,
  replayPeopleGone: (count: number) => (count === 1 ? 'a deleted member' : `${count} deleted members`),
  replayPeopleMore: (count: number) => `${count} more`,
  // [W] A person is taken out of the replay (#1941, ADR 0104), for the people who run the event. They never read who asked for it
  replayOut: {
    list: 'Take somebody out',
    longList: (count: number) => `All ${count} people, and how to take somebody out`,
    takeOut: 'Take out',
    you: 'This is you. \u201cTake me out\u201d is under this block.',
    isOut: 'Taken out',
    question: (name: string) => `Take ${isolate(name)} out of this replay?`,
    asked: (name: string) => `Are you sure that ${isolate(name)} asked for this? Nothing puts a person back into a replay.`,
    comesBack: (name: string, hasUnwatched: boolean) =>
      `The replay goes offline now, for everybody. We make it again without the voice, the camera and the screen of ${isolate(name)}${hasUnwatched ? '' : ', and it is published again by itself'}. Everybody else stays in it.`,
    comes: (name: string) =>
      `We make the replay again without the voice, the camera and the screen of ${isolate(name)}. Everybody else stays in it.`,
    afterPublish: 'Members see it only after you publish it.',
    isLast: 'Nobody else is in this replay, so it is deleted and it does not come back.',
    // `goes`: "7 January, 10:12", when somebody went out of it before
    staysOffline: (name: string, goes: string | null, isPublished: boolean, isLast: boolean) =>
      `${isPublished ? 'Members cannot watch the replay any more' : 'You cannot publish the replay after it'}, because we cannot make it again without ${isolate(name)}. ${isLast ? 'Nobody else is in it, so you can delete it then.' : `You can keep the talk: download the film, cut ${isolate(name)} out with another tool, and add your new film as a link.`} ${goes === null ? 'You have 7 days at most, then we delete this film.' : `We delete this film on ${goes} at the latest.`}`,
    reads: (name: string) => `${isolate(name)} reads that the people who run this event did this.`,
    done: (name: string) => `${isolate(name)} is out of the replay.`,
    doneKept: 'Saved. Members cannot watch this replay.',
    news: 'Somebody was taken out of this replay.',
    madeAgain: 'Somebody was taken out of this replay, so we make it again without them. Everybody else stays in it.',
    byItself: 'When it is ready, it is published again by itself.',
    // A session that could not be read before can be in it now. Then nobody has watched it, and the server publishes nothing
    unwatched:
      'This time, it can have a session that nobody has watched yet. Then you publish it when it is ready. If not, it is published again by itself.',
    notByItself: 'Do not publish it by itself',
    notByItselfDone: 'Saved. You publish the replay when it is ready.',
    publishedAgain: 'The replay is published again.',
    madeAgainOn: (day: string) =>
      `This replay was made again on ${day}, without somebody who was taken out. Watch it once. If you downloaded it before, delete that copy.`,
    kept: (names: string, areMany: boolean) =>
      `${names} ${areMany ? 'were' : 'was'} taken out of this replay, and we cannot make it again without them. Members cannot watch it.`,
    keptWhat: (goes: string) =>
      `You can keep the talk: download the film, cut them out with another tool, and add your new film as a link. Then delete the copy that shows them. If you do nothing, we delete this film on ${goes}, or earlier when another person in it deletes their account.`,
    // While it is made again, or when that failed: after it, `madeAgainOn` says it
    deleteCopies: 'Delete each copy that you downloaded.',
    keptNobody: (goes: string) =>
      `Nobody else is in it. Delete this replay, and each copy that you downloaded. If you do nothing, we delete this film on ${goes}.`,
    isOver: 'The last day of this film is over, so nobody can watch or download it, and we delete it now.',
    addLink: 'Add your new film as a link',
    // For an event that is cancelled, or not over
    linkLater: 'You can add a link only when the event is published and over.',
    // Before the words about who sees it and who is told
    linkReplaces: 'This film is deleted when you publish the link.',
    somebody: 'Somebody',
    copy: 'If you download the film and somebody is taken out later, delete your copy too.',
  },
  // [W] "Take me out" (#1941, ADR 0104), for the person themselves: on the page of the event and in their profile
  takeMeOut: {
    title: 'Recordings',
    description:
      'The events where you said yes to a recording, or told the host that you did not agree. Where you said yes, you can take yourself out at any time.',
    list: 'Your recordings',
    isIn: 'You are in this replay.',
    isInUnseen: 'You are in this replay. Members cannot watch it now.',
    isInNewer: 'You are in a new replay of this event. Members cannot watch it yet.',
    saidYes: 'You said yes to this recording. You are not in a replay now.',
    // While the replay is made again without somebody else
    // On the page of the event, the words for everybody stand before it
    staysInIt: (isInList: boolean) =>
      `You were in this replay${isInList ? '. We are making it again' : ''}, and you are in the new one too.`,
    isDeleted: 'The replay is deleted.',
    // After it
    nothingOfYou: 'Nothing that was recorded of you is stored any more.',
    // The people who run the event added a link or a film: nobody knows who is in it
    saidYesOnly: 'You said yes to this recording.',
    isOther: 'The people who run this event added another replay. We do not know if you are in it.',
    // Without the button that tells the host
    isOtherTell: 'If you can be heard or seen in it and do not want that, tell the host',
    isOtherTeam:
      'Another replay was added to this event. We do not know if you are in it. If you can be heard or seen in it and do not want that, you can take it back or remove it.',
    nothingStored: 'You are not in a replay. Nothing that was recorded of you is stored any more.',
    press: 'Take me out',
    questionReplay: 'Take yourself out of this replay?',
    questionRecording: 'Take yourself out of this recording?',
    comesBack:
      'It goes offline now, for everybody. We make it again without your voice, your camera and your screen, and the members can watch that one when it is published.',
    isAlone: 'It goes offline now, for everybody. Nobody else is in it, so we delete it and it does not come back.',
    isAloneUnseen: 'The members cannot see it now. Nobody else is in it, so we delete it and it does not come back.',
    // `isTeam`: the person runs the event themselves, so nobody has to be asked or told
    staysOffline: (isPublished: boolean, isTeam: boolean, isAlone: boolean) =>
      `${isPublished ? 'It goes offline now, and the members cannot watch it any more.' : 'The members cannot watch it, now or later.'} We cannot make it again without you${isAlone ? ', and nobody else is in it' : ''}. ${isTeam ? 'You and everybody else who runs this event' : 'The people who run this event'} have 7 days at most to ${isAlone ? 'delete it' : `cut you out of it with another tool${isTeam ? ', or to delete it' : ''}`}. Then we delete it.`,
    notSeen: 'The members cannot see it now. We delete your voice, your camera and your screen. If a replay comes, you are not in it.',
    // A replay that they are not in
    notSeenThere:
      'We delete your voice, your camera and your screen. Nothing changes for the members. If a new replay is made, you are not in it.',
    newer: (canBeMadeAgain: boolean) =>
      `We delete your voice, your camera and your screen. ${canBeMadeAgain ? 'Then we make the new replay again without you.' : 'We cannot make the new replay again without you, so we delete it now.'} Nothing changes for the members.`,
    whatStays: (isTeam: boolean) =>
      `What others said or showed of you can stay. Your messages in the chat stay, and you can delete each one on the page of the event while you are a member. ${isTeam ? 'A copy that somebody downloaded before stays too. Everybody who runs this event can see that you went out.' : 'A copy that the host downloaded before stays with them. The host can see that you went out.'} We cannot put you back.`,
    isOut: 'You are out.',
    byYou: (day: string) => `You took yourself out on ${day}.`,
    byTeam: (day: string) => `The people who run this event or this site took you out on ${day}.`,
    beingDeleted: 'Your voice, your camera and your screen are being deleted. You do not have to do anything.',
    deleted: 'Your voice, your camera and your screen are deleted. You do not have to do anything.',
    // `day`: "7 January"
    kept: (day: string, isTeam: boolean) =>
      `The members cannot watch this replay. We cannot make it again without you, so it is deleted, at the latest on ${day}. Until then, only the people who run this event can watch it. ${isTeam ? 'You can delete it earlier.' : 'You do not have to do anything.'}`,
    // Also before there was one: whoever went out does not read that a film is there
    notWatched: 'The members cannot watch a replay now. If one comes, you are not in it.',
    noReplay: 'There is no replay of this event.',
    notInIt: 'You are not in this replay.',
    notInItTeam: 'You are not in this replay. Can you still be heard or seen in it? You can take it back or delete it.',
    // Under a button that tells the host, or under their answer
    orWrite: 'If you are heard or seen in it and the host cannot help you,',
    write: 'write to us',
  },
  // [W] "I did not agree" (#1941, ADR 0104), for a person who is in the replay without a yes, or still after they went out
  didNotAgree: {
    question: 'Are you in this replay and did not agree?',
    questionOut: 'Can you still be heard or seen in this replay?',
    // Under "You are not in this replay.": the microphone or the camera of somebody else can have them
    questionLeftOut: 'Can you be heard or seen in this replay?',
    tell: 'Tell the host',
    what: 'The people who run this event have 7 days to answer. They can take somebody out whose microphone, camera or screen has you, delete the replay, or tell you why you are not in it.',
    // A link, or a film that they added: nobody can be taken out of it here
    whatOther:
      'The people who run this event have 7 days to answer. They can put a video without you in its place, remove it, or tell you why you are not in it.',
    online: 'Until then the members can still watch it. Without an answer, it goes offline.',
    offline: 'The members cannot watch it now. If it comes back while you wait, it goes offline after the 7 days without an answer.',
    reads: 'They read your name and what you write here, and no other member does. What you write is deleted when they answer.',
    here: (place: string) => `I am in it at ${place}, where the player is now`,
    sentence: 'What helps to find you? (optional)',
    sentenceHint: 'For example what you say or wear, and when. Do not name other people.',
    gone: 'This event is not there any more.',
    told: (day: string) => `You told the host on ${day} that you are in this replay and did not agree.`,
    goesOffline: (day: string) => `The members can still watch it. Without an answer, it goes offline on ${day}.`,
    staysOffline: (day: string) =>
      `The members cannot watch it now. If it comes back while you wait, it goes offline on ${day} without an answer.`,
    noAnswer: 'The answer did not come in time, so the members cannot watch it now.',
    // No reason: what they wrote was lost when the site went back to a backup
    notInIt: (reason: string | null) => `They answered that you are not in it${reason === null ? '.' : `: \u201c${reason}\u201d`}`,
    // Only a person who can open the event can report it, and not every site has an address to write to. "write to us" is a link
    ifNot: 'If you do not agree with this,',
    report: 'you can report the event on its page',
    reportIfOpen: 'you can report the event on its page, if you can open it',
    takenOut: 'They took somebody out of the replay because of it.',
    isGone: 'That replay is not there any more.',
  },
  // [W] A newer replay (#1941, ADR 0104), for the people who run the event: a session was recorded after the film
  nextReplay: {
    isMissing: (count: number) => (count === 1 ? 'A recording is not in this replay' : `${count} recordings are not in this replay`),
    offer: 'You can make a new replay with the recordings below. You look at it first.',
    isFull: 'Another session was recorded, and it cannot get in: this replay has as many parts as a replay can have.',
    membersKeep: 'Members keep this replay until you publish the new one.',
    membersWait: 'Members see it only after you publish it.',
    people: (names: string) => `In the new replay: ${names}.`,
    parts: 'Its recordings:',
    isNew: 'new',
    nothingOf: 'nothing of it could be used',
    leftOut: (parts: string) => `Only in this replay, because we cannot use the recording any more: ${parts}.`,
    deletedPeople: (count: number) =>
      count === 1
        ? 'A person in this replay deleted their account. They are not in the new one.'
        : `${count} people in this replay deleted their accounts. They are not in the new one.`,
    make: 'Make a new replay',
    making: 'A new replay is on its way',
    stop: 'Stop, and keep this replay',
    ready: 'The new replay is ready to check',
    film: (title: string) => `New replay: ${isolate(title)}`,
    publish: 'Publish the new replay',
    // `film`: "1 h 2 min, 412 MB"
    publishWhat: (film: string | null) =>
      `It takes the place of this replay, which is deleted for good${film === null ? '' : ` (${film})`}. This cannot be undone.`,
    delete: 'Delete the new replay',
    question: { publish: 'Publish the new replay?', delete: 'Delete the new replay?' },
    deleteWhat: 'Its film is deleted, and this replay stays as it is. You can make a new one again while the recordings are here.',
    failed: 'There is no new replay',
    failedBroken: 'The new replay could not be made.',
    failedEmpty: 'The recordings have no picture and no sound that we can use.',
    failedExpired: 'A recording stays for a limited time, and this time is over.',
    failedTakenOut: 'Somebody was taken out of the new replay, and we could not make it again without them. So we deleted it.',
    stays: 'This replay stays as it is.',
    keep: 'Keep this replay',
    goesToo: 'The new replay goes too.',
    goesTooWithRecordings: 'The new replay goes too, and what was recorded at this event. It cannot come back.',
    outComes: (name: string) => `We make the new replay again without ${isolate(name)}.`,
    outQuestion: (name: string) => `Take ${isolate(name)} out of the new replay?`,
    outDone: (name: string) => `${isolate(name)} is out of the new replay.`,
    outGoes: (name: string) => `We cannot make the new replay again without ${isolate(name)}, so we delete it.`,
    done: {
      make: 'We make a new replay.',
      stop: 'This replay stays.',
      publish: 'The new replay is published.',
      delete: 'The new replay is deleted.',
    },
  },
  // [W] The same for the people who run the event
  replayRequests: {
    title: (count: number) =>
      count === 1 ? 'A person did not agree to be in this replay' : `${count} people did not agree to be in this replay`,
    says: 'says that they are in this replay and did not agree.',
    play: (place: string) => `Play from ${place}`,
    isBefore: 'The film was made again since then, so look whether they are still in it.',
    isBeforeLink: 'The link was changed since then, so look whether they are still in it.',
    askedBefore: 'They asked about a replay of this event before.',
    goesOffline: (day: string) => `Members can still watch it. Without your answer, it goes offline on ${day}. It is not deleted then.`,
    staysOffline: (day: string) => `Members cannot watch it now. After ${day}, nobody can publish it before you answer.`,
    isKept: 'Members cannot watch it, whatever you answer.',
    isOver: 'The time is over, so the replay is offline. Nobody can publish it before you answer.',
    answer: 'Answer',
    question: (name: string) => `What do you answer ${isolate(name)}?`,
    orDelete: 'You can also delete the replay, with the button on the page. That answers everybody.',
    // While the film is made, nobody can look who is in it
    whenReady: 'You can answer once its film is there.',
    // A link: this site cannot take anybody out of it
    changeLink: 'If they are in it, change the link to a video without them first. Then say so here.',
    changeLinkLater: 'If they are in it, remove the replay. You can change its link only when the event is published and over.',
    // Beside the field for another link
    linkIsNoAnswer: 'A new link is no answer: whoever did not agree still waits for yours.',
    who: (name: string) => `Whose microphone, camera or screen has ${isolate(name)}?`,
    nobody: (name: string) => `Nobody: ${isolate(name)} is not in this replay`,
    nothingBack: 'Nothing puts a person back into a replay.',
    why: (name: string) => `Why is ${isolate(name)} not in it? They read this`,
    takeOut: 'Take out',
    send: 'Send the answer',
    chooseWho: 'Choose a person, or say that they are not in it.',
    sayWhy: 'Say why, in a few words.',
    done: 'Your answer is sent.',
  },
  replayDownload: 'Download the film',
  replayDelete: 'Delete the replay',
  replayDeleteQuestion: 'Delete this replay?',
  replayDeleteExplanation: (film: string, isRecording: boolean) =>
    `The film${isRecording ? ' and everything that was recorded at this event go' : ' goes'} for good (${film}), and members can no longer watch it. This cannot be undone. To hide it and keep the film, use \u201cTake back\u201d.`,
  replayDeleteUnpublishedExplanation: (film: string, isRecording: boolean) =>
    `The film${isRecording ? ' and everything that was recorded at this event go' : ' goes'} for good (${film}). Members do not see it now. This cannot be undone.`,
  replayPublishedWho: 'Members who can see this event see it. Visitors do not.',
  replayUnpublishedWho: 'Only the people who run this event see it.',
  replayMembersRead: (sentence: string) => `Members read: \u201c${sentence}\u201d`,
  replayMembersReadNothing: 'Members read nothing about a replay.',
  replayMembersReadBefore:
    'Members read under \u201cYour answer\u201d that a replay is planned, and that it comes on this page when the host publishes it.',
  replayPlannedUntil: (day: string) => `From ${day} on, they read that it is not available.`,
  replayTells: 'The members who answered Yes or Replay only are told, one time.',
  replayTellsNobody: 'They were told before, and nobody is told again.',
  replayAtOnce: 'When you publish it, members see it at once.',
  replayNewLinkAtOnce: 'Members see the new link at once. Nobody is told again.',
  replayNewLinkLater: 'Members see it only after you publish it.',
  replayPublish: 'Publish the replay',
  replayTakeBack: 'Take back',
  replayChangeLink: 'Change the link',
  replayAddLink: 'Add a link',
  replaySaveLink: 'Save the link',
  replayRemove: 'Remove',
  replayNever: 'There will be no replay',
  replayUndo: 'Undo',
  replayRemoveQuestion: 'Remove this replay?',
  replayRemoveExplanation: 'The link goes. To hide the replay and keep its link, use \u201cTake back\u201d.',
  replayRemoveUnpublishedExplanation: 'The link goes. Members do not see it now.',
  // [W] The title of the section before the event is over: the session ended early, or somebody recorded a trial
  replayBeforeEnd: 'The replay of this event',
  // The page follows a change of another manager, or of another tab
  replayChangedElsewhere: 'The replay was changed in another place. This is how it is now.',
  // A cancelled event has no replay for its members, and the people who run it keep the link
  replayOfCancelled:
    'The event is cancelled, so members do not see its replay. Only the people who run this event see it. When the event is published again, the replay is as it was.',
  replayLinkMissing: 'Paste the address of the replay',
  replayLinkWrong: 'Use an address that starts with http:// or https://',
  replayDone: {
    published: 'The replay is published.',
    takenBack: 'Members do not see the replay any more. Its link stays here.',
    linkSaved: 'The link is saved.',
    filmTakenBack: 'Members do not see the replay any more. The film stays here.',
    removed: 'The replay is removed.',
    deleted: 'The replay is deleted.',
    recordingRemoved: 'The replay and its recording are removed.',
    again: 'We try again.',
    never: 'Saved. Members read that the replay is not available.',
    undone: 'Undone. You can add a replay.',
  },
  // The form, after the event. [W] The legend; "Replay link" and "Notes" are words of the design
  afterEventLegend: 'After the event',
  fieldReplayUrl: 'Replay link',
  // Approved by the owner on 2026-11-17 (design 2.4 point 5): word for word
  replayConsent: 'Before you add a recording, make sure the people in it agreed.',
  fieldNotes: 'Notes',
  // [W]
  notesWho: 'Everyone who can read the event reads the notes.',

  // "Next events" on the home and on the public page of a community (design 6.7)
  nextEvents: 'Next events',

  // The calendar file of an event (#1515, design 6.5)
  addToCalendar: 'Add to calendar',
  // [W] On a row of a list, the title follows the visible words in the name of the link: "Add to calendar: Weekly review"
  addToCalendarOfTitle: (title: string) => `: ${isolate(title)}`,

  // "Your events" (#1515, design 6.8)
  // [W] The sentence under the title of the page
  myEventsIntro: 'The events that you answered Yes or Replay only, and the events that you host.',
  // [W] The label of an event that the reader hosts (the design writes "I host")
  youHost: 'You host',
  // [W] The line above the title of a row: "Example community, Office hours", or the space alone in one community
  myEventsContext: (community: string | null, space: string) => (community === null ? space : `${isolate(community)}, ${isolate(space)}`),
  // [W] The texts of the two empty lists of "Your events"
  myEventsEmptyUpcomingDescription: 'The events that you answer Yes or Replay only, and the events that you host, show here.',
  myEventsEmptyPastDescription: 'Your events that ended show here.',
} as const;

/**
 * "3 hours and 40 minutes"
 */
function durationInWords(minutes: number): string {
  const parts = [
    [Math.floor(minutes / 60), 'hour'],
    [minutes % 60, 'minute'],
  ] as const;
  return parts
    .filter(([count]) => count > 0)
    .map(([count, unit]) => `${count} ${unit}${count === 1 ? '' : 's'}`)
    .join(' and ');
}
