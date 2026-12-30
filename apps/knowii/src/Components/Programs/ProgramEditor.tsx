import { useEffect, useId, useRef, useState } from 'react';
import type { Community, CourseForProgram, Program, ProgramCheckLine } from '@knowii/common';
import { MAX_STEPS_PER_PROGRAM, PROGRAM_URL } from '@knowii/common';
import { FaEllipsis } from 'react-icons/fa6';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import {
  Badge,
  Button,
  buttonClasses,
  Callout,
  cn,
  ConfirmDialog,
  DropdownMenu,
  DropdownMenuItem,
  dropdownMenuItemClasses,
  SegmentedControl,
  useFocusAfterRender,
} from '@/Components/ui';
import { ConflictDialog } from './ConflictDialog';
import { DeleteStageDialog } from './DeleteStageDialog';
import { DoorFields } from './DoorFields';
import { NextFields } from './NextFields';
import { HaveCourse } from './HaveCourse';
import { FoldedNextPrograms } from './NextPrograms';
import { nextShown } from './program-next';
import { FreeLine, freeLineId } from './FreeLine';
import { FreeStepsDialog } from './FreeStepsDialog';
import type { CommunityTarget, EditStage, EditStep, PickedTarget } from './path-editor';
import {
  isStageField,
  isWord,
  newStage,
  newStep,
  outsideOf,
  previewOf,
  stageBeside,
  stageCounts,
  stageFieldId,
  stageOfAddSteps,
  stepsIn,
  titleOf,
} from './path-editor';
import { addStageId, addStepsId, PathEditor } from './PathEditor';
import { CheckBox, PublishAnyway, useProgramCheck } from './ProgramCheck';
import { isDoorField } from './program-door';
import { ProgramStages } from './ProgramStages';
import { hasStages, isOverFor } from './program-steps';
import { stageMoveId } from './StageEditor';
import { PROGRAM_WORDS } from './program-words';
import { ProgramHeader } from './ProgramHeader';
import { ProgramSteps } from './ProgramSteps';
import type { OptionalWord } from './ProgramWordsFields';
import { isOptionalWord, ProgramWordsFields } from './ProgramWordsFields';
import { SaveBar } from './SaveBar';
import { stepFieldId, stepStageId, stepMoveId, stepTitleId } from './StepEditor';
import { StepPicker } from './StepPicker';
import type { EditorPlace } from './use-program-draft';
import { useProgramDraft } from './use-program-draft';
import { firstToFree, kindOf, staysFreeText, useFreePreviews } from './use-free-previews';
import { WithoutAccess } from './WithoutAccess';

const menuItem = cn(dropdownMenuItemClasses, 'touch-target');

export interface ProgramEditorProps {
  /**
   * The cuid of the person who writes
   */
  account: string;
  community: Community;
  /**
   * With its path, as this person gets it. Null: a new program
   */
  program: Program | null;
  /**
   * A course that a new program can start from
   */
  course?: CourseForProgram | null | undefined;
  /**
   * False: the plan of the community has no programs, so a program that is not published stays so (#1910)
   */
  canPublishAgain?: boolean;
  /**
   * The person threw away what the tab kept
   */
  onThrownAway?: (() => void) | undefined;
}

/**
 * The editor of a program (#1863, design 6.5): the page that the members see, with its words and its steps in place. One save
 * for everything, and "Undo" in the place of questions.
 */
export function ProgramEditor({ account, community, program, course, canPublishAgain = true, onThrownAway }: ProgramEditorProps) {
  const id = useId();
  const [view, setView] = useState<'edit' | 'member' | 'outside'>('edit');
  // The page that made it says so one time: the address loses it at the first save
  // What was made, in the words of that moment: a stage that comes later was not a section
  const [madeFromCourse] = useState(() =>
    new URLSearchParams(window.location.search).get('made') !== 'from-course'
      ? null
      : (program?.stages?.length ?? 0) > 1
        ? PROGRAM_WORDS.madeWithStages
        : PROGRAM_WORDS.madeWithoutStages,
  );
  const [openStep, setOpenStep] = useState<string | null>(null);
  const [picker, setPicker] = useState<{ replacing?: string; stage?: string } | null>(null);
  const [deletingStage, setDeletingStage] = useState<EditStage | null>(null);
  const [chosen, setChosen] = useState<CommunityTarget[]>([]);
  // The optional fields show when they have words, or when the person asked for them
  const [added, setAdded] = useState<OptionalWord[]>([]);
  const [deleting, setDeleting] = useState(false);
  const [unpublishing, setUnpublishing] = useState(false);
  const wentToDraft = useRef(false);
  const [archiving, setArchiving] = useState(false);
  const wasArchived = useRef(false);
  const focusAfterRender = useFocusAfterRender();
  const firstStage = useRef('');
  // The picker is a window: what gets the focus after it waits until it is closed
  const afterPicker = useRef<string | null>(null);

  const focusOn = (elementId: string) => {
    focusAfterRender(() => {
      const element = document.getElementById(elementId);
      // The bar gets its new height after this render, and can then cover the element
      requestAnimationFrame(() => requestAnimationFrame(() => element?.scrollIntoView({ block: 'nearest' })));
      return element;
    });
  };

  // The last step opens under the save bar: the person must see that something opened
  const openAt = (key: string | null) => {
    setOpenStep(key);
    if (key !== null) {
      requestAnimationFrame(() => document.getElementById(stepTitleId({ key }))?.closest('li')?.scrollIntoView({ block: 'nearest' }));
    }
  };

  const goTo = (place: EditorPlace) => {
    if (typeof place === 'object' && 'next' in place) {
      setView('edit');
      focusOn(`${id}-next-${place.next}`);
      return;
    }
    if (typeof place === 'object') {
      setView('edit');
      setOpenStep(place.step);
      focusOn(stepFieldId({ key: place.step }, place.field));
      return;
    }
    if (place === 'save') {
      focusOn(`${id}-save`);
      return;
    }
    setView('edit');
    if (isOptionalWord(place)) {
      setAdded((all) => [...all, place]);
    }
    if (isWord(place) || isDoorField(place)) {
      focusOn(`${id}-${place}`);
    } else {
      const stage = place === 'steps' ? firstStage.current : stageOfAddSteps(place);
      focusOn(stage === undefined ? (isStageField(place) ? place : stepTitleId({ key: place })) : addStepsId(id, stage));
    }
  };

  const check = useProgramCheck(community);
  const editor = useProgramDraft({ account, community, program, goTo, mayPublish: check.mayPublish, hasNotice: !canPublishAgain });
  const { draft, path, state, isPublic, asked, missing, conflict, kept } = editor;
  const { stages, steps } = draft;
  useEffect(() => {
    firstStage.current = stages[0]?.key ?? '';
  });
  const stored = editor.base.program;
  // The marks act at once: they are not a part of the draft, of its version or of "Save" (#1881)
  const free = useFreePreviews({ community, program, steps });
  // Again after each save and each mark, by any person
  const { follow } = check;
  useEffect(() => {
    if (stored !== null) {
      follow(stored, free.changes);
    }
  }, [follow, stored, free.changes]);
  const repair = (line: ProgramCheckLine) => {
    const step = steps.find((one) => one.cuid !== undefined && one.cuid === line.step);
    if (line.code === 'no_group') {
      goTo('groups');
    } else if (line.code === 'nothing_to_try') {
      setView('edit');
      setChoosing('first');
    } else if (step === undefined) {
      // The person took it out since the save
      goTo('steps');
    } else if (line.code === 'closed_start') {
      goTo({ step: step.key, field: 'free' });
    } else {
      goTo(line.code === 'no_minutes' ? { step: step.key, field: 'minutes' } : step.key);
    }
  };
  const missingAt = (place: string) =>
    editor.stageErrors.get(place) ?? (asked ? missing.find((line) => line.at === place)?.text : undefined);
  const preview = previewOf(draft, stored);
  const [choosing, setChoosing] = useState<'first' | 'all' | null>(null);
  const afterChoosing = useRef<string | null>(null);
  const freeText = staysFreeText(steps, free.accessOf);
  const withFree = (text: string) => (freeText === null ? text : `${text} ${freeText}`);

  // The rest of the page waits for the answer, so the question has the focus. The region, not a button: no key answers by accident
  const question = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const element = question.current;
    if (!element) {
      return;
    }
    element.focus();
    if (typeof IntersectionObserver === 'undefined') {
      return;
    }
    // The browser goes back to the scroll position of before the reload, at a time of its own. The question is sticky, so it is
    // in view all along the editor, and not at the end of the page. Until the person does something, it comes back into view
    const observer = new IntersectionObserver(
      ([entry]) => {
        if (entry && entry.intersectionRatio < 1) {
          element.scrollIntoView({ block: 'nearest' });
        }
      },
      { threshold: [0, 1] },
    );
    observer.observe(element);
    const stop = () => observer.disconnect();
    const moves = ['wheel', 'touchstart', 'pointerdown', 'keydown'];
    moves.forEach((move) => window.addEventListener(move, stop, { once: true, passive: true }));
    return () => {
      stop();
      moves.forEach((move) => window.removeEventListener(move, stop));
    };
  }, []);
  const answerKept = (takesBack: boolean) => {
    kept.answer(takesBack);
    if (takesBack) {
      // The tab kept the steps that are not saved with the marks of that moment
      void free.refresh();
    } else if (onThrownAway) {
      onThrownAway();
      return;
    }
    if (view === 'edit') {
      focusOn(`${id}-title`);
    }
  };

  // Below the stages, where the next one is added. A program without a step has no such button yet
  const afterStagesId = (left: EditStage[], leftSteps: EditStep[]) =>
    leftSteps.length > 0 || left.length > 1 ? addStageId(id) : addStepsId(id, left[0]?.key ?? '');

  const undo = () => {
    const last = path.history.at(-1);
    if (!last) {
      return;
    }
    const now = new Set(steps.map((step) => step.key));
    const back = last.steps.find((step) => !now.has(step.key));
    const stageBack = last.stages.length > 1 ? last.stages.find((stage) => !stages.some(({ key }) => key === stage.key)) : undefined;
    // The stage or the step that comes back, else where the person is, else the button below the list
    if (stageBack) {
      focusOn(stageFieldId(stageBack, 'title'));
    } else if (back) {
      focusOn(stepTitleId(back));
    } else if (last.stages.length < stages.length) {
      focusOn(afterStagesId(last.stages, last.steps));
    } else if (path.history.length === 1 || last.steps.length < steps.length) {
      const added = steps.find((step) => !last.steps.some(({ key }) => key === step.key));
      focusOn(addStepsId(id, added?.stage ?? last.stages.at(-1)?.key ?? ''));
    }
    editor.changePath({ do: 'undo' });
  };

  // The keys that people press by habit. In a field, the browser takes back the words, as everywhere
  const keys = useRef<{ save: () => void; undo: () => void } | null>(null);
  useEffect(() => {
    // The older changes wait for an answer: nothing is saved before it
    keys.current = kept.isThere ? { save: () => undefined, undo: () => undefined } : { save: () => void editor.save(false), undo };
  });
  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      const key = event.key.toLowerCase();
      if (!(event.ctrlKey || event.metaKey) || event.shiftKey || event.altKey || (key !== 's' && key !== 'z')) {
        return;
      }
      if (document.querySelector('[role=dialog]')) {
        // A window is open: the page of the browser is not saved either
        if (key === 's') {
          event.preventDefault();
        }
        return;
      }
      if (key === 's') {
        event.preventDefault();
        keys.current?.save();
      } else if (!(event.target instanceof Element && event.target.matches('input:not([type=checkbox], [type=radio]), textarea'))) {
        event.preventDefault();
        keys.current?.undo();
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  const move = (step: EditStep, by: 'up' | 'down') => {
    focusOn(stepMoveId(step, by));
    editor.changePath({ do: 'move', key: step.key, by });
  };
  const place = (step: EditStep, stage: string, at: number, from: 'stage' | 'place') => {
    focusOn(from === 'stage' ? stepStageId(step) : stepTitleId(step));
    editor.changePath({ do: 'place', key: step.key, stage, at });
  };
  // A new stage begins with its title
  const split = (step: EditStep) => {
    const stage = newStage();
    setOpenStep(null);
    focusOn(stageFieldId(stage, 'title'));
    editor.changePath({ do: 'split', key: step.key, stage });
  };
  const addStage = () => {
    const stage = newStage();
    focusOn(stageFieldId(stage, 'title'));
    editor.changePath({ do: 'add stage', stage });
  };
  const moveStage = (stage: EditStage, by: 'up' | 'down') => {
    focusOn(stageMoveId(stage, by));
    editor.changePath({ do: 'move stage', stage: stage.key, by });
  };
  const afterDelete = useRef<string | null>(null);
  const removeStage = (stage: EditStage, keeps: boolean) => {
    const beside = stageBeside(stages, stage.key);
    if (beside) {
      const goesTo =
        stages.length === 2 ? afterStagesId([beside], keeps ? steps : stepsIn(steps, beside.key)) : stageFieldId(beside, 'title');
      if (deletingStage === null) {
        focusOn(goesTo);
      } else {
        // The window gives the focus back first
        afterDelete.current = goesTo;
      }
    }
    editor.changePath({ do: 'remove stage', stage: stage.key, keeps });
  };

  const remove = (step: EditStep, index: number) => {
    const next = steps[index + 1] ?? steps[index - 1];
    setOpenStep(null);
    focusOn(next ? stepTitleId(next) : addStepsId(id, step.stage));
    const kind = kindOf(step);
    editor.changePath({
      do: 'remove',
      key: step.key,
      staysFree: kind !== null && free.accessOf(step)?.access === 'free' ? kind : undefined,
    });
  };

  const replaced = steps.find((step) => step.key === picker?.replacing);
  // The step that gets another target is in nobody's way: its course can take the place of its lesson
  const others = steps.filter((step) => step !== replaced);
  const add = (targets: PickedTarget[]) => {
    const [target] = targets;
    if (replaced && target) {
      // The words that say what the step is for stay. The title goes: it named the other target
      const step = newStep(target, { required: replaced.required, onlyIf: replaced.onlyIf });
      editor.changePath({ do: 'replace', key: replaced.key, step });
      afterPicker.current = stepTitleId(step);
    } else {
      const stage = picker?.stage ?? stages.at(-1)?.key ?? '';
      editor.changePath({ do: 'add', steps: targets.map((one) => newStep(one)), stage });
      setChosen([]);
      // "Add steps", below the new steps: the next Tab is "Undo", then the save
      afterPicker.current = addStepsId(id, stage);
    }
    setPicker(null);
  };

  return (
    <div className="@container">
      <div className="grid grid-cols-1 gap-x-8 gap-y-6 @4xl:grid-cols-[minmax(0,48rem)_18rem]">
        <LeaveGuard when={editor.dirty} onDiscard={kept.forget} />
        {kept.isThere && (
          <div
            ref={question}
            role="region"
            tabIndex={-1}
            aria-labelledby={`${id}-kept`}
            className="readable-width sticky top-0 z-30 col-start-1 flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border border-border bg-surface-elevated p-3 shadow-lg"
          >
            <p id={`${id}-kept`} className="min-w-0 grow font-bold">
              You have changes that are not saved.
            </p>
            <div className="flex flex-wrap gap-2">
              <Button className="touch-target" onClick={() => answerKept(true)}>
                Take them back
              </Button>
              <Button variant="secondary" className="touch-target" onClick={() => answerKept(false)}>
                Throw them away
              </Button>
            </div>
          </div>
        )}
        <div className="readable-width col-start-1 flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-3 max-sm:gap-x-2">
          <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 max-sm:flex-1">
            <h1 className="text-xl font-extrabold tracking-normal md:text-xl lg:text-xl">
              {state === null ? 'New program' : 'Edit the program'}
            </h1>
            <p className="flex items-center gap-2 text-sm">
              <Badge variant={state === 'archived' ? 'neutral' : isPublic ? 'success' : 'warning'}>
                {PROGRAM_WORDS.states[state ?? 'draft']}
              </Badge>
              <span className="max-sm:sr-only">
                {state === 'archived'
                  ? PROGRAM_WORDS.archivedTeamNote
                  : isPublic
                    ? 'Members see each change that you save.'
                    : PROGRAM_WORDS.draftNote}
              </span>
            </p>
          </div>
          {/* One version of the changes at a time: the page waits for the answer about the older ones */}
          {/* On a phone, the menu is beside the title and the three views have the whole width */}
          <div inert={kept.isThere} className="flex items-center gap-2 inert:opacity-50 max-sm:contents">
            {(steps.length > 0 || state !== null) && (
              <SegmentedControl
                className="max-sm:order-1 max-sm:in-[[inert]]:opacity-50 max-sm:w-full max-sm:flex-nowrap max-sm:justify-between max-sm:gap-0 max-sm:[&>label]:px-2.5 max-[21rem]:flex-wrap"
                aria-label="Show the program"
                options={[
                  { value: 'edit', label: 'Edit' },
                  { value: 'member', label: 'As a member' },
                  { value: 'outside', label: 'Without access' },
                ]}
                value={view}
                onChange={setView}
              />
            )}
            {state !== null && (
              <DropdownMenu
                label="More for this program"
                trigger={<FaEllipsis aria-hidden="true" />}
                triggerClassName={cn(
                  buttonClasses({ variant: 'ghost', iconOnly: true }),
                  'size-11 rounded-lg max-sm:in-[[inert]]:opacity-50 md:size-10',
                )}
              >
                {state === 'published' && (
                  <DropdownMenuItem>
                    <button type="button" className={menuItem} onClick={() => setArchiving(true)}>
                      {PROGRAM_WORDS.archive}
                    </button>
                  </DropdownMenuItem>
                )}
                {state === 'published' && (
                  <DropdownMenuItem>
                    <button type="button" className={menuItem} onClick={() => setUnpublishing(true)}>
                      {PROGRAM_WORDS.backToDraft}
                    </button>
                  </DropdownMenuItem>
                )}
                <DropdownMenuItem>
                  <button type="button" className={menuItem} onClick={() => setDeleting(true)}>
                    Delete the program
                  </button>
                </DropdownMenuItem>
              </DropdownMenu>
            )}
          </div>
        </div>

        {state === null && steps.length === 0 && !kept.isThere && (
          <HaveCourse community={community} course={course} className="readable-width col-start-1 min-w-0" />
        )}
        {madeFromCourse && state === 'draft' && view === 'edit' && (
          <Callout className="readable-width col-start-1 min-w-0" title={PROGRAM_WORDS.madeFromCourse}>
            {madeFromCourse}
          </Callout>
        )}

        {view === 'edit' ? (
          <>
            <div inert={kept.isThere} className="readable-width col-start-1 min-w-0 inert:opacity-50">
              <ProgramWordsFields
                id={id}
                words={draft.words}
                errors={{
                  title: editor.wordErrors.title?.message ?? missingAt('title'),
                  emoji: editor.wordErrors.emoji?.message,
                  outcome: editor.wordErrors.outcome?.message ?? missingAt('outcome'),
                  description: editor.wordErrors.description?.message,
                  start_here_for: editor.wordErrors.start_here_for?.message,
                }}
                isNew={program === null}
                added={added}
                canStartHere={state !== 'archived'}
                onAdd={goTo}
                onChange={editor.write}
              />
            </div>
            {stored !== null && steps.length > 0 && (
              <CheckBox result={check.result} dirty={editor.dirty} onGo={repair} onRetry={() => void check.load(stored)} />
            )}
            <div inert={kept.isThere} className="readable-width col-start-1 mt-4 flex min-w-0 flex-col gap-10 inert:opacity-50">
              <PathEditor
                id={id}
                community={community}
                free={free}
                isDraft={!isPublic}
                freeLine={
                  <FreeLine id={id} steps={steps} free={free} onFirst={() => setChoosing('first')} onChoose={() => setChoosing('all')} />
                }
                stages={stages}
                steps={steps}
                factsOf={(stage) => {
                  const counts = stageCounts(steps, stage);
                  return counts.steps > 0
                    ? PROGRAM_WORDS.stageFacts(counts)
                    : stepsIn(steps, stage).length > 0
                      ? 'No required step yet'
                      : 'No step yet';
                }}
                missingAt={missingAt}
                facts={
                  steps.length > 0 && preview.counts.steps === 0
                    ? 'No required step yet'
                    : PROGRAM_WORDS.facts({ ...preview.counts, stages: stages.length })
                }
                openStep={openStep}
                errors={editor.stepErrors}
                missing={missingAt('steps')}
                onOpenStep={openAt}
                onEdit={(step, changes) => editor.changePath({ do: 'edit', key: step.key, changes })}
                onMove={move}
                onPlace={place}
                onSplit={split}
                onAddStage={addStage}
                onEditStage={(stage, changes) => editor.changePath({ do: 'edit stage', stage: stage.key, changes })}
                onMoveStage={moveStage}
                // An empty stage goes at once: "Undo" brings it back
                onDeleteStage={(stage) => (stepsIn(steps, stage.key).length > 0 ? setDeletingStage(stage) : removeStage(stage, false))}
                onRemove={remove}
                onReplace={(step) => setPicker({ replacing: step.key })}
                onAdd={(stage) => setPicker({ stage })}
                onUntimed={(step) => goTo({ step: step.key, field: 'minutes' })}
              />
              <DoorFields
                id={id}
                community={community}
                door={draft.door}
                errors={{ ...editor.doorErrors, groups: editor.doorErrors.groups ?? missingAt('groups') }}
                onChange={editor.changeDoor}
              />
              <NextFields
                id={id}
                community={community}
                cuid={stored?.cuid}
                next={draft.next}
                errors={editor.nextErrors}
                onChange={editor.changeNext}
              />
            </div>
          </>
        ) : view === 'outside' ? (
          <WithoutAccess id={id} community={community} program={outsideOf(draft, stored, free.accessOf)} steps={steps} />
        ) : (
          <article aria-labelledby={`${id}-preview`} className="readable-width col-start-1 flex min-w-0 flex-col gap-10">
            <ProgramHeader community={community} program={preview} titleId={`${id}-preview`} titleAs="h2" />
            {hasStages(preview) ? (
              <ProgramStages community={community} program={preview} />
            ) : (
              preview.stages?.[0] && <ProgramSteps community={community} stage={preview.stages[0]} program={preview} />
            )}
            {!isOverFor(preview) && <FoldedNextPrograms community={community} programs={nextShown(draft.next)} />}
          </article>
        )}

        <SaveBar
          inert={kept.isThere}
          programHref={
            stored !== null && isPublic ? route(PROGRAM_URL, { communitySlug: community.slug, programSlug: stored.slug }) : undefined
          }
          onSaveAsNew={editor.saveAsNew === undefined ? undefined : () => void editor.saveAsNew?.()}
          isPublic={isPublic}
          isArchived={state === 'archived'}
          isNew={state === null}
          dirty={editor.dirty}
          hasSteps={steps.length > 0}
          busy={editor.busy}
          note={editor.note}
          message={{ text: path.message, turn: path.turn }}
          missing={asked && !isPublic ? missing : []}
          undoText={path.history.at(-1)?.text}
          saveId={`${id}-save`}
          onUndo={undo}
          onRepair={(line) => goTo(line.at)}
          onSave={() => void editor.save(false)}
          onPublish={() => void editor.save(true)}
          onShowConflict={conflict.theirs !== null ? conflict.show : undefined}
        />

        <PublishAnyway
          asked={check.asked}
          onAnswer={(yes) => {
            const line = check.asked;
            check.answer(yes);
            if (!yes && line !== null) {
              repair(line);
            }
          }}
        />

        <FreeStepsDialog
          community={community}
          open={choosing !== null}
          steps={steps}
          stages={stages}
          free={free}
          first={choosing === 'first' ? firstToFree(steps, free.accessOf) : []}
          onClose={() => setChoosing(null)}
          onSaved={() => {
            afterChoosing.current = freeLineId(id);
            setChoosing(null);
          }}
          onAfterClose={() => {
            const wanted = afterChoosing.current;
            afterChoosing.current = null;
            if (wanted !== null) {
              window.setTimeout(() => focusOn(wanted), 0);
            }
          }}
        />

        <DeleteStageDialog
          stage={deletingStage}
          stages={stages}
          steps={deletingStage ? stepsIn(steps, deletingStage.key).length : 0}
          // A draft that was published once has members who started it
          hasMarks={deletingStage?.cuid !== undefined && (isPublic || Boolean(stored?.published_at))}
          onClose={() => setDeletingStage(null)}
          onAfterClose={() => {
            const wanted = afterDelete.current;
            afterDelete.current = null;
            if (wanted !== null) {
              // The window gives the focus back in this turn
              window.setTimeout(() => focusOn(wanted), 0);
            }
          }}
          onDelete={(keeps) => deletingStage && removeStage(deletingStage, keeps)}
        />

        <StepPicker
          community={community}
          open={picker !== null}
          replacing={replaced ? titleOf(replaced) : undefined}
          used={new Set(others.flatMap((step) => step.page?.cuid ?? step.target?.cuid ?? []))}
          lessonsUsedOf={new Set(others.flatMap((step) => (step.type === 'lesson' && step.page?.space.cuid ? [step.page.space.cuid] : [])))}
          stageNumber={stages.length > 1 && picker?.stage ? stages.findIndex((stage) => stage.key === picker.stage) + 1 : undefined}
          room={MAX_STEPS_PER_PROGRAM - steps.length}
          chosen={chosen}
          onChoose={setChosen}
          onAdd={add}
          onClose={() => setPicker(null)}
          onAfterClose={() => {
            const wanted = afterPicker.current;
            afterPicker.current = null;
            if (wanted !== null) {
              // The window gives the focus back in this turn. The first "Add steps" is gone then, with the empty list
              window.setTimeout(() => focusOn(wanted), 0);
            }
          }}
        />

        {stored !== null && conflict.theirs !== null && (
          <ConflictDialog
            community={community}
            program={stored}
            open={conflict.open}
            saved={editor.base.draft}
            mine={draft}
            theirs={conflict.theirs}
            stateText={conflict.stateText}
            onClose={conflict.close}
            onResolve={(replaces) => void conflict.resolve(replaces)}
          />
        )}

        <ConfirmDialog
          // Another manager can take it back meanwhile
          open={unpublishing && state === 'published'}
          onClose={() => setUnpublishing(false)}
          onAfterClose={() => {
            if (wentToDraft.current) {
              wentToDraft.current = false;
              // The window gives the page back in this turn, and a screen reader hears nothing of a page behind a window
              window.setTimeout(editor.sayBackToDraft, 0);
            }
          }}
          title={PROGRAM_WORDS.backToDraftTitle}
          description={withFree(canPublishAgain ? PROGRAM_WORDS.backToDraftText : PROGRAM_WORDS.backToDraftForNow)}
          confirmLabel={PROGRAM_WORDS.backToDraft}
          confirmVariant="primary"
          onConfirm={async () => {
            const error = await editor.unpublish();
            if (error === undefined) {
              wentToDraft.current = true;
              setUnpublishing(false);
            }
            return error;
          }}
        />

        <ConfirmDialog
          open={archiving && state === 'published'}
          onClose={() => setArchiving(false)}
          onAfterClose={() => {
            if (wasArchived.current) {
              wasArchived.current = false;
              window.setTimeout(editor.sayArchived, 0);
            }
          }}
          title={PROGRAM_WORDS.archiveTitle}
          description={withFree(PROGRAM_WORDS.archiveText((stored?.start_here_for ?? null) !== null, canPublishAgain))}
          confirmLabel={PROGRAM_WORDS.archive}
          confirmVariant="primary"
          onConfirm={async () => {
            const error = await editor.archive();
            if (error === undefined) {
              wasArchived.current = true;
              setArchiving(false);
            }
            return error;
          }}
        />

        <ConfirmDialog
          open={deleting}
          onClose={() => setDeleting(false)}
          title="Delete this program?"
          description={withFree(PROGRAM_WORDS.deleteText)}
          cannotBeUndone
          confirmLabel="Delete the program"
          onConfirm={editor.remove}
        />
      </div>
    </div>
  );
}
