import type { Community } from '@knowii/common';
import { isolate, SPACE_URL } from '@knowii/common';
import { FaCheck, FaCircleExclamation } from 'react-icons/fa6';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { Badge, sentence, Switch } from '@/Components/ui';
import type { EditStep } from './path-editor';
import { nameOf } from './path-editor';
import type { FreePreviews } from './use-free-previews';
import { canChange, kindOf } from './use-free-previews';

interface FreePreviewFieldProps {
  id: string;
  community: Pick<Community, 'slug' | 'name'>;
  step: EditStep;
  free: FreePreviews;
  isDraft: boolean;
}

const box = 'rounded-lg border border-border bg-well p-3';

/**
 * The free preview of an open step of the editor (#1881, free-preview.md, 9.1): a switch that acts at once, or why there is none
 */
export function FreePreviewField({ id, community, step, free, isDraft }: FreePreviewFieldProps) {
  const access = free.accessOf(step);
  const kind = kindOf(step);
  if (step.gone || access === undefined) {
    return null;
  }
  if (step.type === 'course') {
    return access.access === 'members' ? null : (
      <p className={`${box} text-sm`}>
        Free preview is for a lesson or a page. Add the lessons of this course as steps to make some of them free.
      </p>
    );
  }
  if (kind === null) {
    return null;
  }
  if (access.access === 'members') {
    return <p className={`${box} text-sm`}>Every member can open this {kind} already.</p>;
  }
  if (!canChange(step, access)) {
    return access.access === 'free' ? (
      <div className={`${box} flex flex-col items-start gap-1.5 text-sm`}>
        <Badge variant="success">{FREE_PREVIEW_WORDS.label}</Badge>
        <p>
          Every member can open this {kind}. You cannot change this: the {kind} is in a space that you cannot open.
        </p>
      </div>
    ) : null;
  }
  const cuid = step.page?.cuid ?? '';
  const note = free.notes.get(cuid);
  const space = access.space_name ?? '';
  return (
    <div className={box}>
      <Switch
        id={id}
        checked={access.access === 'free'}
        busy={free.busy === cuid}
        onChange={(wanted) => void free.set(step, wanted)}
        label={
          <>
            {FREE_PREVIEW_WORDS.label}
            <span className="sr-only">: {nameOf(step)}</span>
          </>
        }
        description={
          <>
            {kind === 'lesson'
              ? sentence`Every member of ${community.name} can open this lesson, also in its course and in other programs. They see the name of its space: ${space}.`
              : sentence`Every member of ${community.name} can open this page, also in other programs. They see the name of its space: ${space}.`}{' '}
            {isDraft
              ? `It works at once, also while the program is a draft.`
              : step.cuid === undefined
                ? 'It works at once, also before you save the program.'
                : 'It works at once, without "Save".'}
          </>
        }
        status={
          <div className={note === undefined ? 'sr-only' : 'mt-2 flex flex-wrap items-center gap-x-4 text-sm'}>
            <p role="status" className={note?.isError ? 'flex items-start gap-2 text-danger-text' : 'flex items-start gap-2 font-bold'}>
              {note && (
                <>
                  {note.isError ? (
                    <FaCircleExclamation aria-hidden="true" className="mt-1 size-3.5 shrink-0" />
                  ) : (
                    <FaCheck aria-hidden="true" className="mt-1 size-3.5 shrink-0 text-success" />
                  )}
                  <span>{note.text}</span>
                </>
              )}
            </p>
            {note?.isLimit && step.page && (
              <a
                href={route(SPACE_URL, { communitySlug: community.slug, spaceSlug: step.page.space.slug })}
                target="_blank"
                rel="noopener noreferrer"
                className="touch-target text-secondary-text underline underline-offset-2"
              >
                See the free ones in {isolate(space)} <span className="sr-only">(opens in a new tab)</span>
              </a>
            )}
          </div>
        }
      />
    </div>
  );
}
