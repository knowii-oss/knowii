import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

/*
 * A message about a failure stays until the person closes it or the same action works, so it must know its action. The provider of
 * the messages finds it from the words of the answer of the API client. A message with other words names it: `failedAction`.
 */

// The words of an answer, as the source names them
const WORDS_OF_AN_ANSWER = [
  /^(result|refusal)\.message$/,
  /^result\.errors\[.+ \?\? result\.message$/,
  /^(refusal\.)?beside$/,
  /^(refusal|error|message|unsaid\.current)$/,
];

const files = readdirSync(__dirname, { recursive: true, encoding: 'utf8' }).filter(
  (name) => /\.tsx?$/.test(name) && !/\.(spec|stories)\.tsx?$/.test(name),
);

/** The summaries of the messages about a failure that do not name their action */
function withoutAction(source: string): string[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: string[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isObjectLiteralExpression(node)) {
      const valueOf = (key: string): string | undefined => {
        const property = node.properties.find((item) => item.name?.getText() === key);
        return property && ts.isPropertyAssignment(property) ? property.initializer.getText() : property?.name?.getText();
      };
      const summary = valueOf('summary') ?? '';
      const isFailure = /^['"]error['"]/.test(valueOf('severity') ?? '');
      if (isFailure && valueOf('failedAction') === undefined && !WORDS_OF_AN_ANSWER.some((words) => words.test(summary))) {
        found.push(summary);
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return found;
}

describe('a message about a failure', () => {
  it('has the words of an answer, or names its action', () => {
    const found = files.flatMap((name) =>
      withoutAction(readFileSync(join(__dirname, name), 'utf8')).map((summary) => `${name}: ${summary}`),
    );

    expect(files.length).toBeGreaterThan(100);
    expect(found).toEqual([]);
    // It reads every source file: slow on a busy computer
  }, 60_000);

  it.each([
    ["showToast({ severity: 'error', summary: 'Could not copy the link' });", 1],
    ["showToast({ severity: 'error', summary: wordsOf(reason) });", 1],
    ["const toast = { severity: 'error', summary } as const;", 1],
    ["showToast({ severity: 'error', summary: 'Could not copy the link', failedAction: 'copy' });", 0],
    ["showToast({ severity: 'error', summary: result.message });", 0],
    ["showToast({ severity: 'success', summary: 'Link copied' });", 0],
  ])('the guard reads %s', (source, count) => {
    expect(withoutAction(source)).toHaveLength(count);
  });
});
