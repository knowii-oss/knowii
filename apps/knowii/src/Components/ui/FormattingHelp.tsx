import type { ReactNode } from 'react';

interface Mark {
  typed: string;
  read: ReactNode;
  needs?: 'mentions' | 'videos';
}

const MARKS: Mark[] = [
  { typed: '**strong words**', read: <strong>strong words</strong> },
  { typed: '_soft words_', read: <em>soft words</em> },
  { typed: '- milk', read: '• milk' },
  { typed: '[our site](https://…)', read: <span className="underline underline-offset-2">our site</span> },
  { typed: '> what Ada said', read: <span className="border-s-2 border-border-strong ps-2 text-muted italic">what Ada said</span> },
  { typed: '`a command`', read: <code className="rounded-sm bg-overlay/10 px-1 text-sm">a command</code> },
  { typed: '@ada', read: 'a link to Ada', needs: 'mentions' },
  { typed: 'a YouTube or Vimeo address between two empty lines', read: 'the video', needs: 'videos' },
];

export interface FormattingHelpProps {
  /**
   * The text can name a person with "@"
   */
  mentions?: boolean;
  /**
   * The address of a video becomes a player
   */
  videos?: boolean;
  /**
   * The field has no buttons and no preview: the help does not speak of them
   */
  plain?: boolean;
}

/**
 * What a person types, and what the others read (#1581): the help of `MarkdownEditor`, behind its button "Formatting help", and of a
 * plain field whose text has marks too. It is the one place with the marks of a text: no hint and no label shows them.
 *
 * Accessibility: a table with two named columns.
 */
export function FormattingHelp({ mentions = false, videos = false, plain = false }: FormattingHelpProps) {
  const shows = { mentions, videos };
  return (
    <>
      <table aria-label="Formatting help" className="w-full text-sm">
        <thead>
          <tr className="text-start text-muted">
            <th scope="col" className="w-1/2 py-1 pe-3 text-start font-medium">
              You type
            </th>
            <th scope="col" className="py-1 text-start font-medium">
              People read
            </th>
          </tr>
        </thead>
        <tbody>
          {MARKS.filter(({ needs }) => needs === undefined || shows[needs]).map(({ typed, read }) => (
            <tr key={typed} className="border-t border-border">
              <td className="py-1 pe-3 wrap-anywhere">{typed}</td>
              <td className="py-1 wrap-anywhere">{read}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-2 text-xs text-muted">
        The marks do not show in the published text. {!plain && 'Look with Preview. The buttons write them for you. '}An empty line ends a
        list or a quote.
      </p>
    </>
  );
}
