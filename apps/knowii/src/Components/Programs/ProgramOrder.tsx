import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, Program } from '@knowii/common';
import { knowiiApiClient, useAppData } from '@knowii/common';
import { FaArrowDown, FaArrowUp } from 'react-icons/fa6';
import { Badge, Button, useFocusAfterRender } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

export interface ProgramOrderProps {
  community: Pick<Community, 'cuid'>;
  /**
   * The programs as the page shows them, in groups. Without a name, there is one group
   */
  groups: { name: string; programs: Program[] }[];
  onOrder: (cuids: string[]) => void;
}

/**
 * The order of the catalog (#1868, design 6.1), for the people who write the programs. Each move is saved at once
 */
export function ProgramOrder({ community, groups, onOrder }: ProgramOrderProps) {
  const { showToast } = useAppData();
  const [said, setSaid] = useState('');
  const focusAfterRender = useFocusAfterRender();
  const wantedRef = useRef<string[] | null>(null);
  const savingRef = useRef(false);
  const move = async (programs: Program[], at: number, by: -1 | 1) => {
    const [program, other] = [programs[at], programs[at + by]];
    if (!program || !other) {
      return;
    }
    const swap = (one: string) => (one === program.cuid ? other.cuid : one === other.cuid ? program.cuid : one);
    const before = groups.flatMap((group) => group.programs.map(({ cuid }) => cuid));
    const wanted = before.map(swap);
    onOrder(wanted);
    setSaid(PROGRAM_WORDS.isNow(program.title, at + 1 + by, programs.length));
    // The row moves in the page, and its button can lose the focus
    const control = document.activeElement;
    focusAfterRender(() => (control instanceof HTMLElement && control !== document.activeElement ? control : null));
    // One save at a time, and the last order wins: an older one never arrives after it
    wantedRef.current = wanted;
    if (savingRef.current) {
      return;
    }
    savingRef.current = true;
    let saved = before;
    while (wantedRef.current !== null) {
      const sent: string[] = wantedRef.current;
      wantedRef.current = null;
      const result = await knowiiApiClient.communities.programs.reorder(community.cuid, sent);
      if (!result.ok) {
        wantedRef.current = null;
        onOrder(saved);
        setSaid('');
        showToast({ severity: 'error', summary: PROGRAM_WORDS.notMoved });
        // Another manager made or archived a program: the next move needs the list of now
        if (result.status !== 0) {
          router.reload({ only: ['programs', 'canManage'] });
        }
      } else {
        saved = sent;
      }
    }
    savingRef.current = false;
  };
  return (
    <div className="flex flex-col gap-6">
      {groups.map(({ name, programs }) => (
        <section key={name} aria-label={name} className="flex flex-col gap-3">
          {groups.length > 1 && <h2 className="text-xl font-extrabold md:text-xl">{name}</h2>}
          <ol aria-label={name} className="overflow-hidden rounded-xl border border-border bg-surface">
            {programs.map((program, at) => (
              <li key={program.cuid} className="flex items-center gap-3 border-b border-border py-2 pr-2 pl-4 last:border-b-0">
                {program.emoji !== '' && (
                  <span aria-hidden="true" className="text-xl">
                    {program.emoji}
                  </span>
                )}
                <span className="flex min-w-0 grow flex-wrap items-center gap-x-3 gap-y-1 font-bold">
                  <span dir="auto" className="min-w-0 wrap-break-word">
                    {program.title}
                  </span>
                  {program.state === 'draft' && <Badge variant="warning">{PROGRAM_WORDS.states.draft}</Badge>}
                </span>
                <span className="flex shrink-0">
                  {([-1, 1] as const).map((by) => (
                    <Button
                      key={by}
                      variant="ghost"
                      iconOnly
                      className="size-11"
                      aria-label={PROGRAM_WORDS.moveProgram(by === -1 ? 'up' : 'down', program.title)}
                      aria-disabled={programs[at + by] === undefined || undefined}
                      onClick={() => void move(programs, at, by)}
                    >
                      {by === -1 ? <FaArrowUp aria-hidden="true" /> : <FaArrowDown aria-hidden="true" />}
                    </Button>
                  ))}
                </span>
              </li>
            ))}
          </ol>
        </section>
      ))}
      <p role="status" className="sr-only">
        {said}
      </p>
    </div>
  );
}
