import { cn } from './cn';

/**
 * The share of the limit from which a screen reader hears the count while the person types: before it, typing does not
 * speak at each key
 */
export const CHARACTER_COUNT_ANNOUNCE_FROM = 0.9;

export interface CharacterCountProps {
  /**
   * The id of the count: give it to the field in `aria-describedby`, so that a screen reader reads the count with it
   */
  id: string;
  /**
   * The number of characters of the field now
   */
  length: number;
  /**
   * The limit of the field (a constant of the server)
   */
  max: number;
  className?: string | undefined;
}

/**
 * The count of the characters of a field and its limit, under the field: "12 / 100". It describes the field
 * (`aria-describedby`): a screen reader reads "12 of 100 characters" with the field. From 90 % of the limit, the number
 * of characters left is also said as the person types (a polite live text). Over the limit, the count says it in words
 * and in the color of a problem, never by the color alone.
 *
 * ```tsx
 * <TextInput id="title" maxLength={100} aria-describedby="title-count" {...field} />
 * <CharacterCount id="title-count" length={field.value.length} max={100} />
 * ```
 */
export function CharacterCount({ id, length, max, className }: CharacterCountProps) {
  const left = max - length;
  const near = length >= Math.ceil(max * CHARACTER_COUNT_ANNOUNCE_FROM);
  const over = left < 0;

  return (
    <p id={id} className={cn('text-xs tabular-nums', over ? 'font-bold text-danger-text' : 'text-muted', className)}>
      <span aria-hidden="true">
        {length} / {max}
        {over && ' (too long)'}
      </span>
      <span className="sr-only">{`${length} of ${max} characters.`}</span>
      {/* A space between the two texts: a screen reader reads two sentences, not "characters5" */}{' '}
      {/* Present from the start, so that a screen reader hears each change of its text */}
      <span className="sr-only" aria-live="polite">
        {near ? (over ? `${-left} characters too many` : `${left} characters left`) : ''}
      </span>
    </p>
  );
}
