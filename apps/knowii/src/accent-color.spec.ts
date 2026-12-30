import { describe, expect, it } from 'vitest';
import { classTextsOf } from './test-utils/source-texts';

/**
 * Where the accent color stands (#1602): the magenta (`secondary`) and its pink for text (`secondary-text`). It says one of five
 * things: the main action, something new or a count of what waits for you, the current or the chosen item, a link in a text or a
 * mention, the brand. Also the work of the machine and the place in a film. It never stands for a person, the icon of a title, a
 * bar for the look, a kind of thing or a quantity.
 *
 * Each row below is a file, how many of its classes have the color, and what the color says there. A new place needs one of
 * these reasons, or another color.
 */
type Places = Readonly<Record<string, readonly [classes: number, says: string]>>;

// Fills, borders, rings, shadows and gradients
const FILLS: Places = {
  './Components/ui/Button.tsx': [3, 'the main action'],
  './Components/Video/VideoPlayer.tsx': [1, 'the main action: play'],

  './Components/ui/CountBadge.tsx': [2, 'a count of what is new'],
  './Components/ui/NewDot.tsx': [1, 'something new'],
  './Components/Chat/ChatRoom.tsx': [2, 'something new: the line above the new messages'],

  './Components/ui/Checkbox.tsx': [4, 'what is chosen'],
  './Components/ui/LinkTabs.tsx': [1, 'the open view'],
  './Components/ui/MarkdownEditor.tsx': [1, 'the open tab'],
  './Components/ui/Radio.tsx': [2, 'what is chosen'],
  './Components/ui/SegmentedControl.tsx': [1, 'what is chosen'],
  './Components/ui/StepList.tsx': [1, 'the current step'],
  './Components/ui/StepOutline.tsx': [1, 'the current step'],
  './Components/ui/Stepper.tsx': [1, 'the current step'],
  './Components/ui/Switch.tsx': [2, 'it is on'],
  './Components/SpacePages/PageRows.tsx': [1, 'the open lesson'],
  './Components/Comments/CommentItem.tsx': [1, 'the comment that the link names'],
  './Components/Emoji/EmojiPicker.tsx': [1, 'an emoji that you chose'],
  './Components/Reactions/ReactionBar.tsx': [2, 'a reaction that you gave'],

  './Components/ui/SaveStatus.tsx': [1, 'the work of the machine: it saves'],
  './Components/ui/Spinner.tsx': [2, 'the work of the machine: it loads'],
  './Components/Resources/CaptureStatus.tsx': [1, 'the work of the machine: it reads a page'],
  './Components/Video/FilmPlayer.tsx': [2, 'the place in the film, and the main action: play'],

  './Pages/Welcome.tsx': [1, 'the brand: the title of the page `/`'],
};

// Pink text without an underline. A link in a text has the class `underline`
const TEXTS: Places = {
  './Components/Chat/ChatRoom.tsx': [1, 'something new: "New messages"'],
  './Components/ui/Combobox.tsx': [1, 'the check mark of what is chosen'],
  './Components/ui/MarkdownContent.tsx': [1, 'the links of a text: the typography gives them their line'],
  './Components/ui/Select.tsx': [1, 'the check mark of what is chosen'],
};

// These say something else, and get another color, an underline or a label with the next parts of #1602. No new row here
const FILLS_THAT_GO: Places = {
  './Components/Comments/CommentSection.tsx': [1, 'the line of a thread under the pointer'],
  './Components/Communities/PlanLimits.tsx': [1, 'a quantity'],
  './Components/Communities/StorageMeter.tsx': [1, 'a kind of file'],
  './Components/ui/Badge.tsx': [1, 'the label "info"'],
};
const TEXTS_THAT_GO: Places = {
  './Components/Chat/ChatMessageItem.tsx': [1, 'a link without a line'],
  './Components/LessonComments/LessonQuestionLine.tsx': [1, 'a link without a line'],
  './Components/Moderation/ModerationCaseList.tsx': [1, 'a link without a line'],
  './Components/Posts/PostCard.tsx': [1, 'the label "Pinned"'],
  './Components/Programs/PathEditor.tsx': [1, 'a button that is not the main action'],
  './Components/Programs/ProgramCard.tsx': [1, 'an advice'],
  './Components/Programs/StepPicker.tsx': [1, 'a button that is not the main action'],
  './Components/ui/Badge.tsx': [1, 'the label "info"'],
  './Pages/Posts/Show.tsx': [1, 'the label "Pinned"'],
};

// The value itself: a token cannot reach a picture that has its own colors, or the bar of a page that loads
const RAW_VALUE = /#(e5007d|d10070|cc006f|b3005f)|229[ ,]+0[ ,]+125/i;
const RAW_PLACES = ['./Components/ApplicationMark.tsx', './Components/ApplicationName.tsx', './main.tsx'];

// A number in a magenta box is a count of what waits for you. The number of what a list has is plain text
const COUNTS = [
  './Components/Messages/ConversationList.tsx',
  './Components/Notifications/NotificationBell.tsx',
  './Components/Spaces/CommunityShell.tsx',
  './Components/Spaces/SpaceNavigation.tsx',
];

const FILL =
  /^(\S+:)?!?(bg|border(-[lrtbxyse])?|(inset-)?ring(-offset)?|outline|fill|stroke|from|via|to|decoration|accent|caret|(inset-|drop-|text-)?shadow|divide|placeholder)-secondary(-hover|-text)?(\/\S+)?!?$|(^|:)(shadow-glow|text-gradient-brand)$|--color-secondary/;
const TEXT = /^(\S+:)?!?text-secondary-text(\/\S+)?!?$/;

type CountOf = (classes: readonly string[]) => number;
const fillsOf: CountOf = (classes) => classes.filter((one) => FILL.test(one)).length;
const textsOf: CountOf = (classes) => (classes.includes('underline') ? 0 : classes.filter((one) => TEXT.test(one)).length);

const elementsOf = (files: Readonly<Record<string, string>>) =>
  Object.entries(files).flatMap(([path, source]) =>
    classTextsOf(source).map(({ line, text }) => ({ path, line, text, classes: text.split(' ') })),
  );

/** How many classes of each source file have the color */
function countsOf(all: ReturnType<typeof elementsOf>, countOf: CountOf): Record<string, number> {
  const counts: Record<string, number> = {};
  for (const { path, classes } of all.filter((one) => countOf(one.classes) > 0)) {
    counts[path] = (counts[path] ?? 0) + countOf(classes);
  }
  return counts;
}

function expectOnly(all: ReturnType<typeof elementsOf>, countOf: CountOf, ...lists: Places[]) {
  const wanted = Object.fromEntries(lists.flatMap((list) => Object.entries(list).map(([path, [count]]) => [path, count])));
  const counts = countsOf(all, countOf);
  const others = all.filter(({ path, classes }) => countOf(classes) > 0 && counts[path] !== wanted[path]);
  const help = `The accent color says one of five things (the first comment of this file). Does this place say one of them? Then it gets a row, or
the row of its file another number. If not, it takes the text color, \`text-muted\` or the color of a state. A row without a place goes.
${others.map(({ path, line }) => `${path}:${line}`).join('\n')}`;
  expect(counts, help).toEqual(wanted);
}

const sources = import.meta.glob<string>(
  [
    './**/*.{ts,tsx}',
    '../../../libs/common/src/**/*.{ts,tsx}',
    '!./**/*.{spec,stories}.{ts,tsx}',
    '!./test-utils/**',
    '!../../../libs/**/*.spec.ts',
  ],
  { query: '?raw', import: 'default', eager: true },
);

// Read one time: it takes some seconds
const elements = elementsOf(sources);

describe('the accent color', () => {
  it('reads the application, its building blocks and the shared library', () => {
    expect(Object.keys(sources)).toEqual(
      expect.arrayContaining([
        './Layouts/AppLayout.tsx',
        './Components/ui/Button.tsx',
        '../../../libs/common/src/lib/types/community.schema.ts',
      ]),
    );
  });

  it('sees a class in a constant, in a `cn()` over several lines and with a state before it, and not in a comment', () => {
    const files = {
      constant: `const bar = 'h-1 bg-secondary';`,
      state: `const a = <i className={cn('p-1', isOpen && 'hover:border-l-secondary-text/50')} />;`,
      value: `const a = <i className="[color:var(--color-secondary)]" />;`,
      forms: `const a = <i className="bg-secondary! md:!bg-secondary/7.5 bg-secondary/[8%] inset-ring-secondary hover:drop-shadow-secondary/50" />;`,
      nothing: `// bg-secondary\nconst a = <Button variant="secondary" className="text-primary" />;`,
    };
    expect(countsOf(elementsOf(files), fillsOf)).toEqual({ constant: 1, state: 1, value: 1, forms: 5 });

    const links = {
      right: `const a = <a className={cn(\n'font-bold text-secondary-text',\n'underline')} />;`,
      late: `const a = <a className="text-secondary-text underline-offset-2 hover:underline" />;`,
    };
    expect(countsOf(elementsOf(links), textsOf)).toEqual({ late: 1 });
  });

  it('is a fill, a border or a shadow only where it says one of its five things', () => {
    expectOnly(elements, fillsOf, FILLS, FILLS_THAT_GO);
  });

  it('is a text only for a link with a line under it, for what is new and for what is chosen', () => {
    expectOnly(elements, textsOf, TEXTS, TEXTS_THAT_GO);
  });

  it('is a raw value only in the logo, in the name and in the bar of a page that loads', () => {
    const files = new Set(elements.filter(({ text }) => RAW_VALUE.test(text)).map(({ path }) => path));
    expect([...files].sort(), 'Take a token (`secondary`, `secondary-text`), not its value').toEqual(RAW_PLACES);
  });

  it('has the box of a count only for what waits for you', () => {
    const files = Object.keys(sources).filter((path) => /<CountBadge\b(?!P)/.test(sources[path] ?? ''));
    expect(files.sort(), 'The number of what a list has is plain text: `text-muted`').toEqual(COUNTS);
  });
});
