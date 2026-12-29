import type { ComponentProps, KeyboardEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Combobox, ComboboxInput, ComboboxOption, ComboboxOptions, Label } from '@headlessui/react';
import type { Author } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { FaXmark } from 'react-icons/fa6';
import { Avatar, cn, InputError, useFocusAfterRender } from '@/Components/ui';

export interface MemberPickerProps {
  communityCuid: string;
  value: Author[];
  onChange: (members: Author[]) => void;
  // Never offered (the current member)
  excludeCuids: string[];
  max: number;
  label: string;
  id: string;
  autoFocus?: boolean;
  /**
   * The text under the field. Default: the one of a conversation ("Up to 10 members. ...")
   */
  hint?: string;
  /**
   * The placeholder of the field while it is full. Default: the one of a conversation
   */
  fullPlaceholder?: string;
  /**
   * Marks the field as invalid, and names the element that holds its error
   */
  invalid?: boolean;
  errorId?: string | undefined;
  /**
   * A key in the empty field, before the list of names: after a choice the list is open without a name and out of view, and would
   * keep the key that sends the form
   */
  onKeyDown?: ((event: KeyboardEvent<HTMLInputElement>) => void) | undefined;
}

const SUGGESTIONS = 8;

// Headless UI sets `aria-describedby` of its field itself, over the one of the props
const PickerField = ({ describedBy, ...props }: ComponentProps<'input'> & { describedBy: string }) => (
  <input dir="auto" {...props} aria-describedby={describedBy} />
);

/**
 * Choose members of the community by name or username (#1186): a combobox. Type to search, Up and Down to move,
 * Enter to add, Backspace in the empty field removes the last member. The chosen members show as chips with a remove
 * button each. A press on a remove button takes the button away: the focus then goes to the field, which is enabled
 * again when the picker was full (with `max` 1, the remove button is the only way to the field for the keyboard).
 */
export function MemberPicker({
  communityCuid,
  value,
  onChange,
  excludeCuids,
  max,
  label,
  id,
  autoFocus = false,
  hint,
  fullPlaceholder = 'The conversation is full',
  invalid = false,
  errorId,
  onKeyDown,
}: MemberPickerProps) {
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<Author[]>([]);
  // A search that did not work found nobody, which is no answer: the member can exist
  const [searchError, setSearchError] = useState<string | undefined>(undefined);
  const inputRef = useRef<HTMLInputElement>(null);
  const focusAfterRender = useFocusAfterRender();

  useEffect(() => {
    const trimmed = query.trim();
    if (trimmed === '') {
      return;
    }
    const controller = new AbortController();
    const timer = setTimeout(() => {
      void knowiiApiClient.communities.members
        .search(communityCuid, trimmed, SUGGESTIONS + excludeCuids.length, controller.signal)
        .then((result) => {
          if (controller.signal.aborted) {
            return;
          }
          setResults(result.ok ? result.data : []);
          setSearchError(result.ok ? undefined : result.message);
        });
    }, 150);
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [query, communityCuid, excludeCuids.length]);

  // The failure of a search goes with its words: a new search has its own answer
  const search = (text: string) => {
    setQuery(text);
    if (text.trim() === '') {
      setSearchError(undefined);
    }
  };

  const full = value.length >= max;
  // An empty field shows no suggestions, whatever the last search found
  const options = (query.trim() === '' ? [] : results).filter(
    (member) => !excludeCuids.includes(member.cuid) && !value.some((chosen) => chosen.cuid === member.cuid),
  );

  return (
    <Combobox
      multiple
      value={value}
      by="cuid"
      onChange={(members: Author[]) => {
        onChange(members.slice(0, max));
        search('');
      }}
    >
      <Label htmlFor={id} className="block text-sm font-bold text-primary">
        {label}
      </Label>
      <div className="mt-1 flex flex-wrap items-center gap-1 rounded-lg border border-border bg-well p-1 focus-within:outline-2 focus-within:outline-primary">
        {value.map((member) => (
          <span key={member.cuid} className="flex max-w-full items-center gap-1 rounded-full bg-overlay/10 py-0.5 pr-1 pl-2 text-sm">
            <span dir="auto" className="min-w-0 wrap-anywhere">
              {member.name}
            </span>
            <button
              type="button"
              aria-label={`Remove ${member.name}`}
              onClick={() => {
                onChange(value.filter((chosen) => chosen.cuid !== member.cuid));
                // The button goes away with its chip: the field takes the focus, after the render that enables it
                focusAfterRender(() => inputRef.current);
              }}
              // 44 px on a touch screen (`touch-target`), 24 px from the `md` width, where the chip stays one line high
              className="touch-target min-w-11 shrink-0 justify-center rounded-full hover:bg-overlay/20 focus-visible:outline-2 focus-visible:outline-primary md:size-6 md:min-w-0"
            >
              <FaXmark aria-hidden="true" className="size-3" />
            </button>
          </span>
        ))}
        <ComboboxInput
          as={PickerField}
          ref={inputRef}
          id={id}
          autoFocus={autoFocus}
          {...(autoFocus ? { 'data-autofocus': true } : {})}
          className="min-w-32 grow bg-transparent px-2 py-1.5 text-base outline-none"
          placeholder={full ? fullPlaceholder : 'Name or username'}
          disabled={full}
          value={query}
          onChange={(event) => search(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === 'Backspace' && query === '' && value.length > 0) {
              onChange(value.slice(0, -1));
            }
            if (query === '') {
              onKeyDown?.(event);
            }
          }}
          aria-invalid={invalid || undefined}
          describedBy={errorId ? `${id}-hint ${errorId}` : `${id}-hint`}
        />
      </div>
      <InputError className="mt-1" message={searchError} />
      <p id={`${id}-hint`} className="mt-1 text-xs text-muted">
        {hint ?? `Up to ${max} members. Type a name, then choose with the arrows and Enter.`}
      </p>
      <ComboboxOptions
        anchor="bottom start"
        // The list stays open after a choice, for the next member. A modal list would keep the first click on another
        // field of the form
        modal={false}
        className="z-50 w-(--input-width) rounded-lg border border-border bg-surface-elevated p-1 shadow-lg empty:invisible"
      >
        {options.map((member) => (
          <ComboboxOption
            key={member.cuid}
            value={member}
            className={({ focus }) => cn('flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm', focus && 'bg-overlay/10')}
          >
            <Avatar name={member.name} imageUrl={member.avatar_url} size="sm" />
            <span dir="auto" className="min-w-0 font-bold wrap-anywhere">
              {member.name}
            </span>
            <span className="text-muted">@{member.username}</span>
          </ComboboxOption>
        ))}
      </ComboboxOptions>
    </Combobox>
  );
}
