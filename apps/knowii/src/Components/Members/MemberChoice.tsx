import type { ReactNode } from 'react';
import { useEffect, useEffectEvent, useId, useRef, useState } from 'react';
import type { Author } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { FaXmark } from 'react-icons/fa6';
import { Avatar, Checkbox, cn, InputError, TextInput, useFocusAfterRender } from '@/Components/ui';

const SHOWN = 6;
const SEARCH_DELAY_MS = 150;

const WORDS = {
  search: 'Search a member',
  chosen: 'Chosen',
  remove: (name: string) => `Remove ${name}`,
  found: (count: number) => (count === 0 ? 'No member has this name.' : count === 1 ? '1 member found' : `${count} members found`),
  more: (query: string) => (query === '' ? 'Type a name to find the others.' : 'Type more of the name to find the others.'),
  atMost: (most: number) => `${most} people at most.`,
} as const;

interface Answer {
  query: string;
  people: Author[];
  /** How many there are, also the ones that do not show */
  total: number;
  /** What `askTaken` said about the ones that show */
  taken?: ReadonlyMap<string, string>;
  error?: string | undefined;
}

export interface MemberChoiceProps {
  label: ReactNode;
  hint?: ReactNode;
  communityCuid: string;
  value: Author[];
  onChange: (members: Author[]) => void;
  /** One or two words about a member who is not to choose: they show, so who searches them learns why */
  taken?: ((cuid: string) => string | undefined) | undefined;
  /** The same for what the page does not know: asked about the members that show. A text is the reason of a refusal */
  askTaken?: ((cuids: string[]) => Promise<ReadonlyMap<string, string> | string>) | undefined;
  max: number;
  error?: string | undefined;
}

/**
 * Choose several members (#2064): the first ones are there without a word, and a name finds the others. Each row is a check box under the field,
 * in the page and not over it, so a phone with its keyboard open shows both. A press with the pointer leaves the focus in the field, with its
 * text selected: the next name replaces it. `MemberPicker` is the one for a few people in a small place, as a new conversation
 */
export function MemberChoice({ label, hint, communityCuid, value, onChange, taken, askTaken, max, error }: MemberChoiceProps) {
  const id = useId();
  const field = useRef<HTMLInputElement>(null);
  const focusAfterRender = useFocusAfterRender();
  const [query, setQuery] = useState('');
  const [answer, setAnswer] = useState<Answer | null>(null);
  const wanted = query.trim();
  const read = useEffectEvent(async (): Promise<Answer> => {
    const result = await knowiiApiClient.communities.members.list(communityCuid, SHOWN, 0, wanted);
    const nobody = { query: wanted, people: [], total: 0 };
    if (!result.ok) {
      return { ...nobody, error: result.message };
    }
    const { items: people, pagination } = result.data;
    const words = people.length === 0 ? undefined : await askTaken?.(people.map(({ cuid }) => cuid));
    return typeof words === 'string'
      ? { ...nobody, error: words }
      : { query: wanted, people, total: pagination.totalCount, ...(words && { taken: words }) };
  });
  useEffect(() => {
    let isHere = true;
    const timer = setTimeout(
      () =>
        void read().then((next) => {
          if (isHere) {
            setAnswer(next);
          }
        }),
      wanted === '' ? 0 : SEARCH_DELAY_MS,
    );
    return () => {
      isHere = false;
      clearTimeout(timer);
    };
  }, [communityCuid, wanted]);

  const isChosen = (cuid: string) => value.some((member) => member.cuid === cuid);
  const rows = (answer?.people ?? []).map((member) => ({ ...member, word: taken?.(member.cuid) ?? answer?.taken?.get(member.cuid) }));
  const isFull = value.length >= max;
  const describedBy = [hint ? `${id}-hint` : '', error ? `${id}-error` : ''].join(' ').trim() || undefined;
  return (
    <fieldset data-invalid={error === undefined ? undefined : ''} className="flex min-w-0 flex-col gap-2">
      <legend className="mb-1 font-bold">{label}</legend>
      {hint && (
        <p id={`${id}-hint`} className="-mt-1 text-sm text-muted">
          {hint}
        </p>
      )}
      {value.length > 0 && (
        <ul aria-label={WORDS.chosen} className="flex flex-wrap gap-1.5">
          {value.map((member) => (
            <li key={member.cuid} className="flex max-w-full items-center gap-1 rounded-full bg-overlay/10 py-0.5 pr-1 pl-3 text-sm">
              <span dir="auto" className="min-w-0 wrap-anywhere">
                {member.name}
              </span>
              <button
                type="button"
                aria-label={WORDS.remove(member.name)}
                onClick={() => {
                  onChange(value.filter(({ cuid }) => cuid !== member.cuid));
                  focusAfterRender(() => field.current);
                }}
                className="touch-target min-w-11 shrink-0 justify-center rounded-full hover:bg-overlay/20 focus-visible:outline-2 focus-visible:outline-primary md:size-6 md:min-w-0"
              >
                <FaXmark aria-hidden="true" className="size-3" />
              </button>
            </li>
          ))}
        </ul>
      )}
      <TextInput
        ref={field}
        type="search"
        dir="auto"
        autoComplete="off"
        aria-label={WORDS.search}
        placeholder={WORDS.search}
        aria-describedby={describedBy}
        invalid={error !== undefined}
        value={query}
        onChange={(event) => setQuery(event.target.value)}
        onFocus={(event) => event.target.select()}
        // It searches while the person types: the key of a form does not send the form around it
        onKeyDown={(event) => event.key === 'Enter' && event.preventDefault()}
      />
      <InputError id={`${id}-error`} message={error ?? answer?.error} />
      <ul className="flex flex-col">
        {rows.map(({ cuid, name, username, avatar_url: picture, word }) => (
          <li key={cuid}>
            <label
              className={cn(
                'flex min-h-11 items-center gap-3 rounded-md py-1',
                word === undefined ? 'cursor-pointer hover:bg-overlay/5' : 'text-muted',
              )}
              // The keyboard of a phone stays open, for the next name
              onMouseDown={(event) => document.activeElement === field.current && event.preventDefault()}
            >
              <Checkbox
                checked={isChosen(cuid)}
                disabled={(isFull || word !== undefined) && !isChosen(cuid)}
                onChange={(event) => {
                  onChange(
                    event.target.checked
                      ? [...value, { cuid, name, username, avatar_url: picture }]
                      : value.filter((one) => one.cuid !== cuid),
                  );
                  if (document.activeElement === field.current) {
                    field.current?.select();
                  }
                }}
              />
              <Avatar name={name} imageUrl={picture ?? null} size="sm" />
              <span className="min-w-0 wrap-anywhere">
                <span dir="auto">{name}</span> <span className="text-sm text-muted">@{username}</span>{' '}
                {word !== undefined && <span className="block text-sm font-bold">{word}</span>}
              </span>
            </label>
          </li>
        ))}
      </ul>
      {answer !== null && answer.query === wanted && answer.total > rows.length && (
        <p className="text-sm text-muted">{WORDS.more(wanted)}</p>
      )}
      {/* Always in the page: a screen reader hears one time who a name finds */}
      <p role="status" className={rows.length > 0 && !isFull ? 'sr-only' : 'text-sm text-muted empty:hidden'}>
        {isFull ? WORDS.atMost(max) : wanted !== '' && answer?.query === wanted && answer.error === undefined && WORDS.found(answer.total)}
      </p>
    </fieldset>
  );
}
