import { useEffect, useState } from 'react';
import type { Community, Program } from '@knowii/common';
import { knowiiApiClient, MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM, MAX_NEXT_PROGRAMS, MAX_PROGRAMS_PER_COMMUNITY } from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaPlus, FaTrash, FaTriangleExclamation } from 'react-icons/fa6';
import { Button, InputError, InputLabel, LoadError, Select, useFocusAfterRender } from '@/Components/ui';
import { LineField } from './LineField';
import type { NextDraft, NextErrors, NextRow } from './program-next';
import { addNextId, newNextRow, nextFieldId } from './program-next';
import { PROGRAM_WORDS } from './program-words';

export interface NextFieldsProps {
  id: string;
  community: Pick<Community, 'cuid' | 'slug'>;
  /**
   * The program of the editor: it cannot come after itself
   */
  cuid: string | undefined;
  next: NextDraft;
  errors: NextErrors;
  onChange: (next: NextDraft) => void;
}

/**
 * The programs that come after this one (#1868, design 6.5): each with the words that say for whom it is, in the order of the page
 */
export function NextFields({ id, community, cuid, next, errors, onChange }: NextFieldsProps) {
  const [programs, setPrograms] = useState<Program[] | 'loading' | 'failed'>('loading');
  const [said, setSaid] = useState('');
  const [tries, setTries] = useState(0);
  const focusAfterRender = useFocusAfterRender();
  useEffect(() => {
    let isHere = true;
    void knowiiApiClient.communities.programs.list(community.cuid, MAX_PROGRAMS_PER_COMMUNITY, 0).then((result) => {
      if (isHere) {
        setPrograms(result.ok ? result.data.items : 'failed');
      }
    });
    return () => {
      isHere = false;
    };
  }, [community.cuid, tries]);
  const focusOn = (elementId: string) => focusAfterRender(() => document.getElementById(elementId));
  const all = typeof programs === 'string' ? [] : programs.filter((program) => program.cuid !== cuid);
  const free = all.filter((program) => program.state !== 'archived' && !next.some((row) => row.program?.cuid === program.cuid));
  const change = (row: NextRow, changes: Partial<NextRow>) => onChange(next.map((one) => (one === row ? { ...one, ...changes } : one)));
  // A row without a program yet has its place
  const titleOf = (row: NextRow, at: number) => row.program?.title ?? `program ${at + 1}`;
  const move = (at: number, by: -1 | 1) => {
    const [row, other] = [next[at], next[at + by]];
    if (row && other) {
      onChange(next.map((one, index) => (index === at ? other : index === at + by ? row : one)));
      focusOn(nextFieldId(id, row.key, by === -1 ? 'up' : 'down'));
      setSaid(PROGRAM_WORDS.isNow(titleOf(row, at), at + 1 + by, next.length));
    }
  };
  const remove = (at: number) => {
    const beside = next[at + 1] ?? next[at - 1];
    onChange(next.filter((_, index) => index !== at));
    focusOn(beside ? nextFieldId(id, beside.key, 'program') : addNextId(id));
  };
  const isFull = next.length >= MAX_NEXT_PROGRAMS;
  const hasNone = typeof programs !== 'string' && all.length === 0;

  return (
    <section aria-labelledby={`${id}-next`} className="flex flex-col gap-3">
      <div>
        <h2 id={`${id}-next`} className="text-xl font-extrabold md:text-xl">
          {PROGRAM_WORDS.comesNext}
        </h2>
        <p className="mt-1 text-sm text-muted">{hasNone ? PROGRAM_WORDS.nextNone : PROGRAM_WORDS.nextHelp}</p>
      </div>
      {next.length > 0 && (
        <ol className="flex flex-col gap-3">
          {next.map((row, at) => {
            const name = `Program ${at + 1}`;
            const field = (which: Parameters<typeof nextFieldId>[2]) => nextFieldId(id, row.key, which);
            const offered = [...(row.program ? [row.program] : []), ...free];
            const now = all.find((program) => program.cuid === row.program?.cuid);
            const state = now?.state ?? row.program?.state;
            const error = errors.get(`${row.key}-program`);
            return (
              <li
                key={row.key}
                aria-label={name}
                className="@container flex flex-col gap-3 rounded-xl border border-border bg-surface px-3 pt-2 pb-4 @xl:px-4"
              >
                <div className="flex items-center gap-2">
                  <h3 className="min-w-0 grow text-base font-extrabold md:text-base">{name}</h3>
                  <div className="-mr-1 flex items-center">
                    {([-1, 1] as const).map((by) => (
                      <Button
                        key={by}
                        id={field(by === -1 ? 'up' : 'down')}
                        variant="ghost"
                        iconOnly
                        className="size-11 md:size-9"
                        aria-label={PROGRAM_WORDS.moveProgram(by === -1 ? 'up' : 'down', titleOf(row, at))}
                        aria-disabled={next[at + by] === undefined || undefined}
                        onClick={() => move(at, by)}
                      >
                        {by === -1 ? <FaArrowUp aria-hidden="true" /> : <FaArrowDown aria-hidden="true" />}
                      </Button>
                    ))}
                    <Button
                      variant="ghost"
                      iconOnly
                      className="size-11 md:size-9"
                      aria-label={PROGRAM_WORDS.removeNext(titleOf(row, at))}
                      onClick={() => remove(at)}
                    >
                      <FaTrash aria-hidden="true" />
                    </Button>
                  </div>
                </div>
                <div>
                  <InputLabel htmlFor={field('program')}>Program</InputLabel>
                  <Select
                    id={field('program')}
                    className="mt-1"
                    options={offered.map((program) => ({
                      value: program.cuid,
                      label: program.state === 'draft' ? `${program.title} (${PROGRAM_WORDS.states.draft.toLowerCase()})` : program.title,
                      icon: program.emoji === '' ? undefined : <span>{program.emoji}</span>,
                    }))}
                    value={row.program?.cuid ?? null}
                    placeholder="Choose a program"
                    invalid={error !== undefined}
                    aria-describedby={[...(error === undefined ? [] : [`${field('program')}-error`]), `${field('program')}-note`].join(' ')}
                    onChange={(value) => {
                      const chosen = all.find((program) => program.cuid === value);
                      if (chosen) {
                        change(row, { program: chosen });
                      }
                    }}
                  />
                  <InputError id={`${field('program')}-error`} className="mt-1" message={error} />
                  <p id={`${field('program')}-note`} className="mt-1 flex items-start gap-1.5 text-sm empty:hidden">
                    {state === 'draft' || state === 'archived' ? (
                      <>
                        <FaTriangleExclamation aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-warning" />
                        {state === 'draft' ? PROGRAM_WORDS.nextDraft : PROGRAM_WORDS.nextArchived}
                      </>
                    ) : (
                      now?.door === 'groups' && <span className="text-muted">{PROGRAM_WORDS.nextForGroups}</span>
                    )}
                  </p>
                </div>
                <LineField
                  id={field('forWhom')}
                  label="For whom"
                  help="The words above its title. For example: If you want to publish what you write"
                  value={row.forWhom}
                  max={MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM}
                  error={errors.get(`${row.key}-forWhom`)}
                  className="text-base"
                  onChange={(forWhom) => change(row, { forWhom })}
                />
              </li>
            );
          })}
        </ol>
      )}
      <p role="status" className="sr-only">
        {said}
      </p>
      {programs === 'failed' && (
        <LoadError
          message="The programs did not load."
          retrying={false}
          onRetry={() => {
            setPrograms('loading');
            setTries((count) => count + 1);
          }}
          focusAfterLoad={() => document.getElementById(addNextId(id))}
        />
      )}
      {!hasNone && (
        <div className="flex flex-col items-start gap-1">
          <Button
            id={addNextId(id)}
            variant="secondary"
            className="touch-target"
            leftIcon={<FaPlus aria-hidden="true" />}
            aria-disabled={isFull || undefined}
            aria-describedby={isFull ? `${id}-next-full` : undefined}
            onClick={() => {
              if (!isFull) {
                const row = newNextRow();
                onChange([...next, row]);
                focusOn(nextFieldId(id, row.key, 'program'));
              }
            }}
          >
            Add a program
          </Button>
          {isFull && (
            <p id={`${id}-next-full`} className="text-sm text-muted">
              {PROGRAM_WORDS.nextFull(MAX_NEXT_PROGRAMS)}
            </p>
          )}
        </div>
      )}
    </section>
  );
}
