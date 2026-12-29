import { readdirSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

// The words that no screen says (`documentation/conventions/rules.md`, "Words on the screen", #1595). This reads every text of the
// source: the strings, the templates and the words between two tags, never the comments. It does not see a text that the server
// sends (`refusals.spec.ts` of the API client holds these), nor one that the code puts together from two strings.

const ROOT = `${import.meta.dirname}/../../../`;
const SOURCES = ['apps/knowii/src/', 'libs/common/src/'];

const RULES: Record<string, { pattern: RegExp; instead: string }> = {
  'Failed to': { pattern: /\b[Ff]ailed to\b/, instead: '"We could not save the post. Try again.": couldNot() of @knowii/common' },
  Please: { pattern: /\b[Pp]lease\b/, instead: 'say what to do: "Wait a minute, then try again."' },
  successfully: { pattern: /\bsuccessfully\b/, instead: 'say what is true now: "Post saved"' },
  'try again later': { pattern: /\b[Tt]ry again later\b/, instead: 'say when, or only "Try again."' },
  'a failure without its cause': {
    pattern: /\b([Ss]omething went wrong|[Aa]n (unexpected )?error (has )?occurred|[Uu]nable to|[Oo]ops)\b/,
    instead: 'say what did not work: "We could not save the post. Try again."',
  },
  'a failure without its action': {
    pattern: /\b(could|did) not do (this|that|it)\b/,
    instead: 'name the action: couldNot("join the room") of @knowii/common',
  },
  // Only with a capital: "success" is a value of the code, such as the severity of a message
  Success: { pattern: /^Success[.!]?$/, instead: 'say what is true now: "Password changed"' },
  // The address and the name of its route stay "dashboard" (#1580)
  dashboard: { pattern: /\bDashboards?\b|\sdashboards?\b|^dashboards?\s/, instead: 'the start page is "Home"' },
  // The marks are in the table of "Formatting help" (FormattingHelp.tsx), and nowhere else (#1581)
  'the name of a format': {
    pattern: /\bMarkdown\b|\smarkdown\b|^markdown\s/,
    instead: 'say "a text", or what the person can do with it',
  },
  'the marks of a text': {
    pattern: /\*\*\w|(?:^|\s)_[a-z ]+_(?=$|[\s.,])|\]\(https?:|(?:^|\s)(?:`[a-z ]+`|[#>-] (?:for |a )*(?:title|heading|quote|list|item)\b)/,
    instead: '"Formatting help" of the editor has them',
  },
};

// The texts that stay, with the reason. A line that matches nothing any more fails, so that this list only gets shorter
const ALLOWED: Record<string, { texts: string[]; reason: string }> = {
  'apps/knowii/src/Components/Errors/error-texts.ts': {
    texts: ['Something went wrong on our side. Try again in a minute.'],
    reason: 'the page of a server failure (500): it does not know what the person did',
  },
  'apps/knowii/src/Components/ui/ErrorBoundary.tsx': {
    texts: ['Something went wrong on this page'],
    reason: 'the page did not render: it does not know what the person did',
  },
  'apps/knowii/src/Components/Notifications/email-status-words.ts': {
    texts: ['You tried this address less than an hour ago. Try again later.'],
    reason: 'the wait is one hour, and the sentence before it says so',
  },
  'apps/knowii/src/Components/ui/FormattingHelp.tsx': {
    texts: ['**strong words**', '_soft words_', '`a command`', '[our site](https://…)'],
    reason: 'the help of the editor: what a person types',
  },
  'apps/knowii/src/Components/SpacePages/QuizEditor.tsx': {
    texts: ['Markdown works. Text only: put images in the text of the lesson.'],
    reason: 'a plain field: it has no toolbar and no help',
  },
  'apps/knowii/src/Components/SpacePages/CourseMaterials.tsx': {
    texts: ['PDF, ZIP, EPUB, Markdown, text, CSV, JSON, Office and OpenDocument files, PNG, JPEG or WebP. Maximum'],
    reason: 'a kind of file',
  },
};

interface Text {
  line: number;
  text: string;
}

/**
 * Every text of a source file: the strings and the templates, and the words between two tags. Not the name of a module, of a type or of
 * a property
 */
function textsOf(source: string): Text[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const texts: Text[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node) || ts.isLiteralTypeNode(node)) {
      return;
    }
    const isText =
      ts.isStringLiteral(node) ||
      ts.isNoSubstitutionTemplateLiteral(node) ||
      ts.isTemplateHead(node) ||
      ts.isTemplateMiddle(node) ||
      ts.isTemplateTail(node) ||
      ts.isJsxText(node);
    if (isText && node.text.trim() !== '') {
      const text = node.text.replace(/\s+/g, ' ').trim();
      texts.push({ line: file.getLineAndCharacterOfPosition(node.getStart()).line + 1, text });
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return texts;
}

// Most files hold none of the words, not even in a comment: only the others are read as code, which takes time
const MAY_BREAK =
  /\b[Ff]ailed\s+to\b|\b[Pp]lease\b|\bsuccessfully\b|\bagain\s+later\b|\bSuccess\b|\bwent\s+wrong\b|\boccurred\b|\b[Uu]nable\s+to\b|\b[Oo]ops\b|\bnot\s+do\b|\b[Dd]ashboards?\b|\b[Mm]arkdown\b|\*\*\w|_[a-z ]+_|`[a-z ]+`|[#>-] (?:for |a )*(?:title|heading|quote|list|item)\b|\]\(https?:/;

const broken = (source: string): (Text & { rule: string })[] =>
  MAY_BREAK.test(source)
    ? textsOf(source).flatMap((found) =>
        Object.keys(RULES).flatMap((rule) => (RULES[rule]?.pattern.test(found.text) ? [{ ...found, rule }] : [])),
      )
    : [];

const FILES = SOURCES.flatMap((folder) =>
  readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' })
    .map((file) => folder + file.replaceAll('\\', '/'))
    .filter((file) => /\.tsx?$/.test(file) && !/\.(spec|stories)\.tsx?$/.test(file)),
);

describe('the words of the screens', () => {
  it('follow the rules of "Words on the screen"', () => {
    const used = new Set<string>();
    const found = FILES.flatMap((file) =>
      broken(readFileSync(ROOT + file, 'utf8')).flatMap(({ line, text, rule }) => {
        const allowed = ALLOWED[file]?.texts.find((item) => text === item);
        if (allowed !== undefined) {
          used.add(`${file}: ${allowed}`);
          return [];
        }
        return [`${file}:${line} "${text}": no "${rule}", ${RULES[rule]?.instead ?? ''}`];
      }),
    );

    expect(found).toEqual([]);
    // Each allowed text is there still
    expect(
      Object.entries(ALLOWED).flatMap(([file, { texts }]) => texts.map((text) => `${file}: ${text}`).filter((key) => !used.has(key))),
    ).toEqual([]);
    // The walk found the sources
    expect(FILES.length).toBeGreaterThan(500);
  });

  it.each([
    ["showToast({ severity: 'error', summary: 'Failed to save the post' });", 'Failed to'],
    ['const text = `Failed to save ${name}.`;', 'Failed to'],
    ['const view = <p>\n  Please write\n  to us.\n</p>;', 'Please'],
    ['const view = <Button label="Saved successfully" />;', 'successfully'],
    ["const text = isOld ? 'Try again later.' : '';", 'try again later'],
    ["showToast({ severity: 'success', summary: 'Success' });", 'Success'],
    ["const text = 'Something went wrong. Try again.';", 'a failure without its cause'],
    ["const text = 'Unable to save the post';", 'a failure without its cause'],
    ["const text = 'An error occurred';", 'a failure without its cause'],
    ["const WORDS = { refused: 'We could not do this. Try again.' };", 'a failure without its action'],
    ['const view = <Link href={route(HOME)}>Dashboard</Link>;', 'dashboard'],
    ["const text = 'Create one from the dashboard.';", 'dashboard'],
    ["const text = 'Back to dashboard';", 'dashboard'],
    ['const view = <p>You can write in Markdown.</p>;', 'the name of a format'],
    ['const view = <p>You can use markdown.</p>;', 'the name of a format'],
    ["const hint = 'Write **bold** words';", 'the marks of a text'],
    ["const hint = 'Write # for a title';", 'the marks of a text'],
    ['const view = <p>Write _italic_ words</p>;', 'the marks of a text'],
    ["const hint = '[link](https://…)';", 'the marks of a text'],
  ])('are read in every place of the source: %s', (source, rule) => {
    expect(broken(source).map((item) => item.rule)).toEqual([rule]);
  });

  it('are not the comments, the values of the code and the names of the modules', () => {
    expect(
      broken(`
        // Failed to load, please try again later
        import { success } from './success';
        showToast({ severity: 'success', summary: 'Post saved' });
        const address = '/dashboard';
        const DASHBOARD_URL = 'dashboard';
        // **Markdown** of the server
        const kind = 'event_reminder_1h';
      `),
    ).toEqual([]);
  });
});
