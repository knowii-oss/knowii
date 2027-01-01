import { useId } from 'react';
import type { ReplaysOfAccount, UserRecording } from '@knowii/common';
import { dayInWords } from '@/Components/Events/replay-film';
import { RECORDINGS_ANCHOR } from '@/Components/Notifications/notification-link';
import { InputError, Radio, useAccountTimeZone } from '@/Components/ui';

/**
 * With more replays, the question has the first ones and how many more there are
 */
export const REPLAYS_IN_THE_QUESTION = 5;

const howMany = (count: number) => (count === 1 ? 'a replay' : `${count} replays`);

/**
 * Before the button (#1941): the person can still decide about each replay by itself. Nothing for a person who is in none
 */
export function OwnReplaysNotice({ replays }: { replays: UserRecording[] }) {
  return replays.length === 0 ? null : (
    <p className="mt-4 max-w-xl text-sm">
      {`You are in ${howMany(replays.length)}. We ask you once what happens with ${replays.length === 1 ? 'it' : 'them'} when you delete your account. `}
      <a href={`#${RECORDINGS_ANCHOR}`} className="simple-link">
        {replays.length === 1 ? 'Look at it' : 'Look at them one by one'}
      </a>
    </p>
  );
}

/**
 * A replay that the members never had does not go offline
 */
function goesOffline(replays: UserRecording[]): string {
  const published = replays.filter(({ replay }) => replay === 'published').length;
  if (published === 0) {
    return '';
  }
  return published === replays.length
    ? `${published === 1 ? 'It goes' : 'They go'} offline now. `
    : `The ${published === 1 ? 'one that is published goes' : `${published} that are published go`} offline now. `;
}

/**
 * A person who told a host that they did not agree, and deletes the account before the answer (#1941): the request goes with it, and no day
 * takes the replay offline any more. It was said to them that it goes offline, so they read this before
 */
export function openRequestsInWords(recordings: UserRecording[]): string | null {
  const count = recordings.filter(({ request }) => request !== null && request.answer === null).length;
  return count === 0
    ? null
    : count === 1
      ? 'You told the host that you are in a replay and did not agree, and you have no answer yet. This request ends with your account: nobody has to answer it then, and the replay can stay online or come back. To be heard, wait for the answer.'
      : `You told the hosts of ${count} replays that you are in them and did not agree, and you have no answer yet. These requests end with your account: nobody has to answer them then, and the replays can stay online or come back. To be heard, wait for the answers.`;
}

/**
 * What "Take me out" does: a replay that cannot be made again without the person, or that shows nobody else, goes now
 */
function whatGoes(replays: UserRecording[]): string {
  const again = replays.filter(({ can_be_made_again: can, is_alone: isAlone }) => can === true && !isAlone).length;
  const deleted = replays.length - again;
  if (deleted === 0) {
    return `We make ${again === 1 ? 'it' : 'them'} again without you.`;
  }
  const goes = `${deleted === 1 ? 'is' : 'are'} deleted now, for everybody.`;
  return again === 0
    ? `We cannot make ${deleted === 1 ? 'it' : 'them'} again without you, so ${deleted === 1 ? 'it' : 'they'} ${goes}`
    : `We make ${again} of them again without you. We cannot do that with the other ${deleted === 1 ? 'one, so it' : `${deleted}, so they`} ${goes}`;
}

export interface ReplaysQuestionProps {
  replays: UserRecording[];
  value: ReplaysOfAccount | '';
  onChoose: (value: ReplaysOfAccount) => void;
  error?: string | undefined;
}

/**
 * The question about the replays that show a person who deletes their account (#1941, ADR 0104): both answers are for good, so none is chosen
 * before, and the browser asks for one
 */
export function ReplaysQuestion({ replays, value, onChoose, error }: ReplaysQuestionProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  const [isOne, more] = [replays.length === 1, replays.length - REPLAYS_IN_THE_QUESTION];
  const answers: [ReplaysOfAccount, string, string][] = [
    ['take_out', 'Take me out', `${goesOffline(replays)}${whatGoes(replays)} A copy that somebody downloaded before stays with them.`],
    [
      'leave',
      `Leave me in ${isOne ? 'it' : 'them'}`,
      `Your voice, your picture and your name stay in ${isOne ? 'it' : 'them'}. Only the whole replay can be deleted then.`,
    ],
  ];
  return (
    <>
      {replays.length > 0 && (
        <fieldset
          className="mb-5 min-w-0"
          role="radiogroup"
          aria-invalid={error === undefined ? undefined : true}
          aria-describedby={error === undefined ? `${id}-help` : `${id}-help ${id}-error`}
        >
          <legend className="text-sm font-bold">{`You are in ${howMany(replays.length)}. What happens with ${isOne ? 'it' : 'them'}?`}</legend>
          <ul className="mt-2 flex list-disc flex-col gap-1 pl-5 text-sm wrap-anywhere">
            {replays.slice(0, REPLAYS_IN_THE_QUESTION).map(({ event, title, starts_at: startsAt }) => (
              <li key={event}>
                <span dir="auto">{title}</span>, {dayInWords(startsAt, zone)}
              </li>
            ))}
            {more > 0 && <li>{`${more} more`}</li>}
          </ul>
          <p id={`${id}-help`} className="mt-2 text-sm">
            Later, nobody can take you out of {isOne ? 'it' : 'them'}, and nobody can put you back. What was recorded of you and is in no
            replay yet is deleted in both cases.
          </p>
          {answers.map(([answer, name, follows]) => (
            <label key={answer} className="mt-3 flex min-h-11 cursor-pointer items-start gap-3 text-sm">
              <Radio
                name="replays"
                value={answer}
                required
                checked={value === answer}
                onChange={() => onChoose(answer)}
                aria-labelledby={`${id}-${answer}`}
                aria-describedby={`${id}-${answer}-follows`}
              />
              <span className="min-w-0 pt-0.5 wrap-anywhere">
                <span id={`${id}-${answer}`} className="font-bold">
                  {name}
                </span>
                <span id={`${id}-${answer}-follows`} className="block text-muted">
                  {follows}
                </span>
              </span>
            </label>
          ))}
        </fieldset>
      )}
      <InputError id={`${id}-error`} className="mb-4" message={error} />
    </>
  );
}
