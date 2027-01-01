import { readdirSync, readFileSync } from 'node:fs';
import { expect, it } from 'vitest';

/*
 * A person knows who reads a text before they write it (`documentation/conventions/rules.md`, "Words on the screen", #1581). Each file
 * with room for more than a line has `AudienceNotice` at its field, or a row here with the reason. A new form fails until it has one.
 */

const ROOT = `${import.meta.dirname}/`;

// The fields of the file. A second one needs its own words: the notes of an event say "Everyone who can read the event reads the notes."
const FIELDS: Record<string, number> = {
  'Components/Chat/ChatComposer.tsx': 1,
  'Components/Comments/CommentForm.tsx': 1,
  'Components/Events/EventForm.tsx': 2,
  'Components/Posts/PostComposer.tsx': 1,
  'Components/Resources/CreateResourceDialog.tsx': 1,
  'Components/SpacePages/PageEditor.tsx': 1,
};
const WITH_THE_SENTENCE = Object.keys(FIELDS);

// `says`: the words on the readers that the file has itself
const WITHOUT: Record<string, { reason: string; says?: RegExp }> = {
  'Components/Chat/UnsentWords.tsx': { reason: 'a copy to read of words that cannot go out any more: nobody reads them' },
  'Components/Events/DidNotAgree.tsx': { reason: 'the description of the dialog says it', says: /WORDS\.reads/ },
  'Components/Events/ReplayRequests.tsx': { reason: 'the label of the field says it', says: /WORDS\.why/ },
  'Components/Messages/NewConversationDialog.tsx': { reason: 'the description of the dialog says it', says: /WHO_READS_MESSAGES/ },
  'Components/Spaces/LockScreenForm.tsx': { reason: 'the form says it at its start', says: /LOCK_SCREEN_WORDS\.readers/ },
  'Components/Spaces/SpaceDialog.tsx': {
    reason: 'the same form chooses who reads the space, and warns for "Public"',
    says: /Who can read/,
  },
  'Components/Reports/ReportDialog.tsx': { reason: 'the description of the dialog says it', says: /description=\{whoSees\(/ },
  'Components/Moderation/RemovalRuleFields.tsx': { reason: 'the label of the field says it', says: /RULE_WORDS|noteLabel|note\(/ },
  'Components/Moderation/ModerationDecisionForm.tsx': { reason: 'its field is the one of `RemovalRuleFields`' },
  'Components/Moderation/DeleteContentDialog.tsx': { reason: 'its field is the one of `RemovalRuleFields`' },
  'Components/Communities/RemoveMemberDialog.tsx': { reason: 'its field is the one of `RemovalRuleFields`' },
  'Components/Communities/AccessGroupsManager.tsx': { reason: 'codes for the server: nobody reads them' },
  'Components/Communities/CreateCommunityDialog.tsx': { reason: 'the same form chooses who sees the community' },
  'Components/Communities/UpdateCommunityForm.tsx': { reason: 'the same form chooses who sees the community' },
  'Components/Programs/LineField.tsx': { reason: 'a program has no space: the editor shows whether it is a draft' },
  'Components/Programs/ProgramWordsFields.tsx': { reason: 'a program has no space: the editor shows whether it is a draft' },
  'Components/Programs/StageText.tsx': { reason: 'a program has no space: the editor shows whether it is a draft' },
  'Components/SpacePages/QuizEditor.tsx': {
    reason: 'the dialog says who sees the questions and who answers them',
    says: /People with an account who read the lesson see the questions\. Members answer them/,
  },
  'Pages/Profile/Partials/UpdateProfileInformationForm.tsx': { reason: 'each part of a profile has its own switch' },
};

// The fields themselves: each form that shows one has its own row
const PARTS = ['Components/ui/FormField.tsx', 'Components/ui/MarkdownEditor.tsx', 'Components/ui/Textarea.tsx'];

const files = readdirSync(ROOT, { recursive: true, encoding: 'utf8' })
  .map((file) => file.replaceAll('\\', '/'))
  .filter((file) => file.endsWith('.tsx') && !/^test-utils\/|\.(spec|stories)\.tsx$/.test(file) && !PARTS.includes(file));
const source = (file: string) => readFileSync(ROOT + file, 'utf8');
const FIELD = /<(MarkdownEditor|Textarea|textarea)\b/;
// Under another name, a field is still a field
const hasField = (file: string) => FIELD.test(source(file)) || /\b(MarkdownEditor|Textarea) as \w/.test(source(file));

it('is known at each field for a text, or a row says why not', () => {
  const rows = [...WITH_THE_SENTENCE, ...Object.keys(WITHOUT)];
  expect(files.filter((file) => hasField(file) && !rows.includes(file))).toEqual([]);
  expect(WITH_THE_SENTENCE.filter((file) => !hasField(file))).toEqual([]);
  // A row for a file without such a field, or for one that is gone
  expect(
    Object.keys(WITHOUT).filter((file) => !files.includes(file) || (!hasField(file) && !source(file).includes('RemovalRuleFields'))),
  ).toEqual([]);
});

it.each(WITH_THE_SENTENCE)('is said at the field, for a screen reader too: %s', (file) => {
  const text = source(file);
  expect(text.match(/<(MarkdownEditor|Textarea|textarea)\b/g)).toHaveLength(FIELDS[file] ?? 0);
  const id = /<AudienceNotice\s+id=(?:"([^"]+)"|\{`([^`]+)`\})/.exec(text);
  const name = id?.[1] ?? id?.[2] ?? 'none';
  // The line, and the description of the field
  expect(text.split(name)).toHaveLength(3);
  // After the label of its field, and before the field
  const [before = '', after = ''] = text.split('<AudienceNotice');
  expect(before).toMatch(/<(InputLabel|label)\b/);
  expect(before).not.toMatch(FIELD);
  expect(after.slice(0, after.search(FIELD))).not.toMatch(/<(InputLabel|label)\b/);
});

it('is said by the words that a row names', () => {
  expect(source('Components/Events/EventForm.tsx')).toMatch(/id="event-notes-who"[^<]*>\s*\{EVENT_WORDS\.notesWho\}/);
  for (const [file, { says }] of Object.entries(WITHOUT)) {
    expect(says === undefined || says.test(source(file)), file).toBe(true);
  }
});
