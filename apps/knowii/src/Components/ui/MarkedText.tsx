export interface MarkedTextProps {
  /**
   * The text in pieces, in order. `match`: the words that answer a question
   */
  parts: readonly { text: string; match: boolean }[];
}

/**
 * A text with the words that answer a question in marks: the title and the extract of a search result. Each piece is plain text, so a text
 * that looks like HTML shows as it was written.
 *
 * Not for a new thing ("New"): use a `Badge`. Not for the words that a person selects.
 *
 * Accessibility: each match is a `mark`, bold and with a thick line under it, in the color of the text around it (#1602): the accent would
 * make it look like a link. No color says it, so it is the same for a color-blind person. In forced colors it also has the mark of the
 * system. The text reads as one sentence. Put it in an element with `dir="auto"`: it is the text of a member.
 */
export function MarkedText({ parts }: MarkedTextProps) {
  return parts.map((part, index) =>
    part.match ? (
      // The browser gives a `mark` a yellow fill and a black text: both go. Forced colors bring the black text back, so the fill of the
      // system comes back with it
      <mark key={index} className="bg-transparent font-bold text-inherit underline decoration-2 underline-offset-2 forced-colors:bg-[Mark]">
        {part.text}
      </mark>
    ) : (
      part.text
    ),
  );
}
