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
 * Accessibility: each match is a `mark`, bold and underlined, so its color says nothing alone. The text reads as one sentence. Put it in an
 * element with `dir="auto"`: it is the text of a member.
 */
export function MarkedText({ parts }: MarkedTextProps) {
  return parts.map((part, index) =>
    part.match ? (
      <mark
        key={index}
        className="rounded-xs bg-secondary/20 font-bold text-primary underline decoration-secondary-text decoration-2 underline-offset-2"
      >
        {part.text}
      </mark>
    ) : (
      part.text
    ),
  );
}
