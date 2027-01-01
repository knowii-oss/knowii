import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, posix } from 'node:path';
import { describe, expect, it } from 'vitest';

// A link of the page ("Home", a space, "Log out") never loses the words of a person in silence (`documentation/design/shell-and-writing/design.md`,
// rule 7, #1580): the page asks first, or the words are there when the person comes back, or no link can be pressed while the form is
// open. This reads the source for each field with room for more than a line. A new one needs a row here.

const ROOT = `${import.meta.dirname}/`;

/**
 * How the words stay, with what the source of the form holds for it
 */
const WAYS = {
  // The question "Discard your changes?"
  asks: /<LeaveGuard\b/,
  // In the browser, for the account (#1622), or in the memory of the tab (#1589)
  stays: /\b(useKeptText|typedText)\(/,
  // A dialog covers the links of the page
  dialog: /<Dialog\b/,
  // A copy to read of words that stay
  copy: /<Textarea\b[^>]*\breadOnly\b/,
  // A field of another form, which has a row
  partOf: /./,
} as const;

const FORMS: Record<string, { way: keyof typeof WAYS } | { way: 'partOf'; forms: string[] }> = {
  'Components/Chat/ChatComposer.tsx': { way: 'stays' },
  'Components/Chat/UnsentWords.tsx': { way: 'copy' },
  'Components/Comments/CommentForm.tsx': { way: 'stays' },
  'Components/Communities/AccessGroupsManager.tsx': { way: 'dialog' },
  'Components/Communities/CreateCommunityDialog.tsx': { way: 'dialog' },
  'Components/Communities/UpdateCommunityForm.tsx': { way: 'asks' },
  'Components/Events/DidNotAgree.tsx': { way: 'dialog' },
  'Components/Events/EventForm.tsx': { way: 'asks' },
  'Components/Events/ReplayRequests.tsx': { way: 'dialog' },
  'Components/Messages/NewConversationDialog.tsx': { way: 'dialog' },
  'Components/Moderation/ModerationDecisionForm.tsx': { way: 'asks' },
  'Components/Moderation/RemovalRuleFields.tsx': {
    way: 'partOf',
    forms: [
      'Components/Moderation/ModerationDecisionForm.tsx',
      'Components/Moderation/DeleteContentDialog.tsx',
      'Components/Communities/RemoveMemberDialog.tsx',
    ],
  },
  'Components/Moderation/DeleteContentDialog.tsx': { way: 'dialog' },
  'Components/Communities/RemoveMemberDialog.tsx': { way: 'dialog' },
  'Components/Posts/PostComposer.tsx': { way: 'stays' },
  'Components/Programs/LineField.tsx': { way: 'partOf', forms: ['Components/Programs/ProgramEditor.tsx'] },
  'Components/Programs/ProgramEditor.tsx': { way: 'asks' },
  'Components/Programs/ProgramWordsFields.tsx': { way: 'partOf', forms: ['Components/Programs/ProgramEditor.tsx'] },
  'Components/Programs/StageText.tsx': { way: 'partOf', forms: ['Components/Programs/ProgramEditor.tsx'] },
  'Components/Reports/ReportDialog.tsx': { way: 'dialog' },
  'Components/Resources/CreateResourceDialog.tsx': { way: 'dialog' },
  'Components/SpacePages/PageEditor.tsx': { way: 'stays' },
  'Components/SpacePages/QuizEditor.tsx': { way: 'dialog' },
  'Components/Spaces/LockScreenForm.tsx': { way: 'asks' },
  'Components/Spaces/SpaceDialog.tsx': { way: 'asks' },
  'Pages/Profile/Partials/UpdateProfileInformationForm.tsx': { way: 'asks' },
};

const source = (file: string) => readFileSync(join(ROOT, file), 'utf8');

/**
 * Whether a component renders another one, itself or through the components that it imports
 */
function renders(from: string, component: string, seen = new Set<string>()): boolean {
  if (from === component) {
    return true;
  }
  seen.add(from);
  return [...source(from).matchAll(/from '((?:@|\.{1,2})\/[^']+)'/g)]
    .map(([, path = '']) => `${path.startsWith('@/') ? path.slice(2) : posix.join(posix.dirname(from), path)}.tsx`)
    .some((file) => !seen.has(file) && existsSync(join(ROOT, file)) && renders(file, component, seen));
}

const WITH_WORDS = ['Components/', 'Layouts/', 'Pages/']
  .flatMap((folder) => readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' }).map((file) => folder + file.replaceAll('\\', '/')))
  .filter(
    (file) => file.endsWith('.tsx') && !/\.(spec|stories)\.tsx$/.test(file) && /<(MarkdownEditor|Textarea|textarea)\b/.test(source(file)),
  )
  .filter((file) => !file.startsWith('Components/ui/'))
  .sort();

describe('the words of a form when a link of the page is pressed', () => {
  it('have a way to stay in each form with room for a text', () => {
    expect(WITH_WORDS.filter((file) => !(file in FORMS))).toEqual([]);
  });

  it('are typed in one of three fields: a new field of the toolkit with room for a text needs its name above', () => {
    const fields = readdirSync(`${ROOT}Components/ui/`).filter(
      (file) =>
        file.endsWith('.tsx') &&
        !/\.(spec|stories)\.tsx$/.test(file) &&
        /<(MarkdownEditor|Textarea|textarea)\b/.test(source(`Components/ui/${file}`)),
    );
    expect(fields.sort()).toEqual(['MarkdownEditor.tsx', 'Textarea.tsx']);
  });

  it.each(Object.entries(FORMS).flatMap(([file, form]) => ('forms' in form ? [[file, form.forms] as const] : [])))(
    'reach no page outside a form with a row: %s',
    (part, forms) => {
      const pages = ['Layouts/', 'Pages/']
        .flatMap((folder) =>
          readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' }).map((file) => folder + file.replaceAll('\\', '/')),
        )
        .filter((file) => file.endsWith('.tsx') && !/\.(spec|stories)\.tsx$/.test(file));
      // The way through a form with a row is closed: no other way is left
      expect(pages.filter((page) => renders(page, part, new Set(forms)))).toEqual([]);
    },
  );

  it.each(Object.entries(FORMS))('stay in %s', (file, form) => {
    expect(source(file)).toMatch(WAYS[form.way]);
    for (const parent of 'forms' in form ? form.forms : []) {
      expect(FORMS).toHaveProperty([parent]);
      expect(renders(parent, file)).toBe(true);
    }
  });
});

describe('a page with a form that asks', () => {
  it('names the props when it loads itself again: a load of the whole page would ask to discard the words', () => {
    const asking = Object.entries(FORMS).flatMap(([file, form]) => (form.way === 'asks' ? [file] : []));
    const whole = readdirSync(`${ROOT}Pages/`, { recursive: true, encoding: 'utf8' })
      .map((file) => `Pages/${file.replaceAll('\\', '/')}`)
      .filter((file) => file.endsWith('.tsx') && !file.endsWith('.spec.tsx'))
      .filter((file) => /\brouter\.reload\((?!\{\s*only\b)/.test(source(file)));

    // The page of an event loads itself whole: it has no such form
    expect(whole).toContain('Pages/Events/Show.tsx');
    expect(whole.filter((file) => asking.some((form) => renders(file, form)))).toEqual([]);
  });

  it('has no part beside the form that loads the whole page again: "Saved" would come with a question about the words', () => {
    const files = ['Components/', 'Layouts/', 'Pages/']
      .flatMap((folder) =>
        readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' }).map((file) => folder + file.replaceAll('\\', '/')),
      )
      .filter((file) => file.endsWith('.tsx') && !/\.(spec|stories)\.tsx$/.test(file));
    const asking = Object.entries(FORMS).flatMap(([file, form]) => (form.way === 'asks' ? [file] : []));
    const pages = files.filter((file) => file.startsWith('Pages/') && asking.some((form) => renders(file, form)));
    const whole = files.filter((file) => /\brouter\.reload\((?!\{\s*only\b)/.test(source(file)));

    expect(pages).toContain('Pages/Profile/Show.tsx');
    expect(pages.flatMap((page) => whole.filter((part) => renders(page, part)).map((part) => `${page}: ${part}`))).toEqual([]);
  });
});
