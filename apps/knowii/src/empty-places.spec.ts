import { readdirSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

// An empty place has one form (`documentation/conventions/rules.md`, "Words on the screen", point 4, #1589): `EmptyState`, as a box for
// a page or a list, inline in a card, a dialog or a form. This reads the source for a paragraph that says "No ... yet" by itself. It
// does not see words that come from a module (`WORDS.none`).

const ROOT = `${import.meta.dirname}/`;

// The places that keep a plain sentence, with the reason. A line that matches nothing any more fails
const ALLOWED: Record<string, { texts: string[]; reason: string }> = {
  'Components/Emoji/EmojiPicker.tsx': { texts: ['No emoji found.'], reason: 'a search in a list to choose from' },
  'Components/Programs/StepPicker.tsx': {
    texts: ['This course has no lesson yet.', 'Nothing found', 'There is nothing that you can open yet', 'Nothing chosen yet'],
    reason: 'a list to choose from',
  },
  'Components/Spaces/SpaceDialog.tsx': {
    texts: ['No access group opens it yet.', 'No access group gains or loses this space.'],
    reason: 'what the choices of the form do, not a list that waits for its first item',
  },
  'Components/ui/MarkdownEditor.tsx': { texts: ['Nothing to preview yet.'], reason: 'the preview of the text of the person' },
  'Pages/Communities/About.tsx': { texts: ['No description yet.'], reason: 'a field without a value, not a list' },
};

const SAYS_EMPTY = /^(No|Nothing|Nobody|There (is|are) (no|nothing))\b.|^(This|The|Your|You) .*\b(has|have) no\b.*\byet\b/;
const PLAIN = new Set(['p', 'span', 'div', 'li']);

const nameOf = (tag: ts.JsxTagNameExpression): string => (ts.isIdentifier(tag) ? tag.text : '');

/**
 * The words that stand in an element by themselves: its text, and each text that an expression in it can give
 */
function wordsIn(node: ts.Node): string[] {
  if (ts.isJsxText(node) || ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) {
    return [node.text];
  }
  if (ts.isJsxExpression(node) && node.expression) {
    return wordsIn(node.expression);
  }
  if (ts.isParenthesizedExpression(node)) {
    return wordsIn(node.expression);
  }
  if (ts.isConditionalExpression(node)) {
    return [...wordsIn(node.whenTrue), ...wordsIn(node.whenFalse)];
  }
  if (ts.isBinaryExpression(node)) {
    return [...wordsIn(node.left), ...wordsIn(node.right)];
  }
  return [];
}

function plainEmptyPlaces(source: string): { line: number; text: string }[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: { line: number; text: string }[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isJsxElement(node) && PLAIN.has(nameOf(node.openingElement.tagName))) {
      for (const child of node.children) {
        for (const words of wordsIn(child)) {
          const text = words.replace(/\s+/g, ' ').trim();
          if (SAYS_EMPTY.test(text)) {
            found.push({ line: file.getLineAndCharacterOfPosition(child.getStart()).line + 1, text });
          }
        }
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return found;
}

const FILES = ['Components/', 'Pages/', 'Layouts/'].flatMap((folder) =>
  readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' })
    .map((file) => folder + file.replaceAll('\\', '/'))
    .filter((file) => /\.tsx$/.test(file) && !/\.(spec|stories)\.tsx$/.test(file)),
);

describe('an empty place', () => {
  it('is an EmptyState, never a sentence of its own', () => {
    const used = new Set<string>();
    const found = FILES.flatMap((file) =>
      plainEmptyPlaces(readFileSync(ROOT + file, 'utf8')).flatMap(({ line, text }) => {
        if (ALLOWED[file]?.texts.includes(text)) {
          used.add(`${file}: ${text}`);
          return [];
        }
        return [`${file}:${line} "${text}": use <EmptyState size="inline" title="..." />`];
      }),
    );

    expect(found).toEqual([]);
    expect(
      Object.entries(ALLOWED).flatMap(([file, { texts }]) => texts.map((text) => `${file}: ${text}`).filter((key) => !used.has(key))),
    ).toEqual([]);
    // The walk found the sources
    expect(FILES.length).toBeGreaterThan(300);
  });

  it.each([
    ['const view = <p className="text-sm">No posts yet.</p>;', 'No posts yet.'],
    ["const view = <p>{count === 0 ? 'Nobody is online.' : names}</p>;", 'Nobody is online.'],
    ["const view = <span>{text || 'No comments yet.'}</span>;", 'No comments yet.'],
    ['const view = <p>This community has no\n  access group yet.</p>;', 'This community has no access group yet.'],
    ['const view = <div>Nothing new in what you follow.</div>;', 'Nothing new in what you follow.'],
  ])('is found in the source: %s', (source, text) => {
    expect(plainEmptyPlaces(source).map((item) => item.text)).toEqual([text]);
  });

  it('is not an EmptyState, a button, or a sentence that only holds the word', () => {
    expect(
      plainEmptyPlaces(`
        const view = <><EmptyState title="No posts yet" /><Button>No answer needed</Button><p>Not checked yet.</p><p>Members have a list.</p></>;
      `),
    ).toEqual([]);
  });
});
