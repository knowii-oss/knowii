import { readdirSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

// A text that a member wrote takes its direction from its own letters (`dir="auto"`): an Arabic or a Hebrew title reads from
// the right in an English page, and its punctuation is at the right end. This reads the source of the application and
// finds the elements that show such a text. The element that holds the text has the attribute, or the element around it when
// the text is all that it holds (a heading with a link).
//
// A text in the middle of the words of the application, in the title of a dialog, a toast or a button, goes in a sentence of
// the toolkit (`sentence`), which gives the attribute to the text only. A field where a person types has the attribute too.
//
// It knows a text by its name in the source: `newestPost.title`, `space.name`. It reads both sides of a condition, a template
// string, and a method of the text (`post.title.trim()`). It does not see:
// - a text that has another name (`const title = post.title`): add it to HELD_TEXTS;
// - a text that a function gives (`firstWords(post)`): HELD_TEXTS too;
// - a text in a prop (`<CardHeader title={post.title} />`), but for the titles of TITLED: give an element with the attribute,
//   or put it in the component.

// The title, the words and the description of an item, and the texts that a person writes about themselves
const ITEM =
  /(post|page|event|previous|next|material|notification|moderationCase|decision|lockScreen|resource|member|community|program|step|group|report|line|choice|space|comment|message|item)$/i;
const ITEM_TEXT = /^(title|outcome|excerpt|bio|headline|location|description|content_title|content_copy|body|text)$/;
// The names that the managers of a community give, and the names of persons
const NAMED = /(space|community|group|tag|inviteLink|member|author|curator|block|reporter|user|owner|participant)$/i;

function isMemberText(text: string): boolean {
  const [, owner = '', property = ''] = /(\w+)[?!]*\.(\w+)$/.exec(text) ?? [];
  return (ITEM.test(owner) && ITEM_TEXT.test(property)) || (NAMED.test(owner) && property === 'name');
}

// The title of these components, and the words of a toast, are texts of the application: any name or title in them is the one
// of an item
const TITLED = ['Dialog', 'ConfirmDialog', 'DeleteContentDialog', 'Drawer', 'ActionSection', 'FormSection'];
const TOAST_WORDS = ['summary', 'detail'];
const NAME_OR_TITLE = /^(?![A-Z_]+\.).*(\bname|Name|\.title|\.label)$/;

// The parameters and the properties that hold a name in a file of words
const NAME_OF = /(^|\.)(name|community|space|spaceGroup|group|title|author|owner|\w+Name)$/;

// The texts of members that the rule cannot know by their name
const HELD_TEXTS: Record<string, string[]> = {
  'Components/Communities/InviteLinksManager.tsx': ['link.name'],
  'Components/Events/EventMeeting.tsx': ['place'],
  'Components/Members/MemberIdentity.tsx': ['name'],
  'Components/Messages/ConversationList.tsx': ['title'],
  'Components/Messages/ConversationView.tsx': ['title'],
  'Components/Notifications/CatchUpCard.tsx': ['catchUpLineHeadline(line, zone)'],
  'Components/Programs/ConflictDialog.tsx': ['item.before'],
  'Components/Programs/StepEditor.tsx': ['title', 'step.onlyIf'],
  'Components/Programs/StepPicker.tsx': ['target.title', 'name', 'replacing'],
  'Components/Resources/CapturedArticle.tsx': ['excerpt'],
  'Components/Resources/ResourceCard.tsx': ['name', 'description'],
  'Components/Resources/ResourceDetails.tsx': ['name', 'page.name'],
  'Components/SpacePages/LessonQuiz.tsx': ['choice.label'],
  'Components/Spaces/LockScreen.tsx': ['name', 'text'],
  'Components/ui/Breadcrumb.tsx': ['item.label'],
  'Components/ui/Combobox.tsx': ['option.label', 'option.description'],
  'Components/ui/MarkdownEditor.tsx': ['suggestion.name'],
  'Components/ui/StepList.tsx': ['title', 'note', 'wayIn.of'],
  'Components/ui/Select.tsx': ['selected.label', 'option.label'],
  'Pages/Posts/Show.tsx': ['postTitle'],
  'Pages/Profile/Partials/SpaceLevelsForm.tsx': ['space.space_name'],
};

// The texts of the application that have such a name
const NOT_OF_A_MEMBER: Record<string, string[]> = {
  // The question of the replay, in the words of the event page
  'Components/Events/EventReplay.tsx': ['question?.title'],
  'Components/Footer.tsx': ['group.title'],
  'Components/Notifications/NotificationsProvider.tsx': ['message.text'],
  'Components/Programs/ProgramCheck.tsx': ['line.text'],
  'Components/Programs/SaveBar.tsx': ['line.text'],
  // A sentence of the words of the room, which isolates the name in it
  'Components/Rooms/Recording.tsx': ['words?.title'],
  'Pages/Profile/Partials/ConnectedAccountsForm.tsx': ['account.label'],
};

// The components that give `dir` to their element. Another component can drop it, so it does not count there
const GIVES_DIRECTION = ['Link', 'PageHeading', 'Title', 'SectionTitle'];

// A fragment (`<>...</>`) holds a text too, and has no attribute
type Holder = ts.JsxElement | ts.JsxFragment;

/**
 * The texts that an expression can show, as they are in the source
 */
function textsOf(node: ts.Expression): string[] {
  if (ts.isParenthesizedExpression(node) || ts.isNonNullExpression(node)) {
    return textsOf(node.expression);
  }
  // `text || 'No text yet'` and `isDeleted && text`: a condition on the left side is no text that shows
  if (ts.isBinaryExpression(node)) {
    return node.operatorToken.kind === ts.SyntaxKind.AmpersandAmpersandToken
      ? textsOf(node.right)
      : [...textsOf(node.left), ...textsOf(node.right)];
  }
  if (ts.isConditionalExpression(node)) {
    return [...textsOf(node.whenTrue), ...textsOf(node.whenFalse)];
  }
  if (ts.isTemplateExpression(node)) {
    return node.templateSpans.flatMap((span) => textsOf(span.expression));
  }
  if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression)) {
    return textsOf(node.expression.expression);
  }
  return [node.getText()];
}

const isHolder = (node: ts.Node): node is Holder => ts.isJsxElement(node) || ts.isJsxFragment(node);

/**
 * The value of an attribute that is a string literal, "" for another value, null without the attribute
 */
function attributeOf(element: ts.JsxOpeningLikeElement, name: string): string | null {
  const attribute = element.attributes.properties.find((property) => ts.isJsxAttribute(property) && property.name.getText() === name);
  if (attribute === undefined || !ts.isJsxAttribute(attribute)) {
    return null;
  }
  return attribute.initializer && ts.isStringLiteral(attribute.initializer) ? attribute.initializer.text : '';
}

const hasDirection = (element: Holder) =>
  ts.isJsxElement(element) &&
  (/^[a-z]/.test(element.openingElement.tagName.getText()) || GIVES_DIRECTION.includes(element.openingElement.tagName.getText())) &&
  attributeOf(element.openingElement, 'dir') === 'auto';

/**
 * A field where a person types a text. Not one out of the reach of a person, and not a Headless UI field that renders another
 * component (`as`): that component has the attribute
 */
function isTypingField(element: ts.JsxOpeningLikeElement): boolean {
  const type = attributeOf(element, 'type');
  return (
    ['input', 'textarea', 'ComboboxInput'].includes(element.tagName.getText()) &&
    (type === null || ['', 'text', 'search'].includes(type)) &&
    ['hidden', 'tabIndex', 'as'].every((name) => attributeOf(element, name) === null)
  );
}

/**
 * The words of a title or of a toast that this node gives, null for another node
 */
function wordsOfTheApplication(node: ts.Node): ts.Expression | null {
  if (ts.isJsxAttribute(node) && node.name.getText() === 'title' && TITLED.includes(node.parent.parent.tagName.getText())) {
    return node.initializer && ts.isJsxExpression(node.initializer) ? (node.initializer.expression ?? null) : null;
  }
  // `const title = ...` and `{ title: ... }`: the title of a dialog that a function builds
  if ((ts.isPropertyAssignment(node) || ts.isVariableDeclaration(node)) && node.name.getText() === 'title') {
    return node.initializer && ts.isTemplateExpression(node.initializer) ? node.initializer : null;
  }
  return ts.isPropertyAssignment(node) && TOAST_WORDS.includes(node.name.getText()) ? node.initializer : null;
}

const contentOf = (element: Holder) => element.children.filter((child) => !(ts.isJsxText(child) && child.containsOnlyTriviaWhiteSpaces));

/**
 * The texts of members without a direction in a source file, as "line: expression"
 */
function withoutDirection(source: string, name = 'Component.tsx', held: readonly string[] = []): string[] {
  const file = ts.createSourceFile(name, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: string[] = [];
  const seen = new Set<string>();
  const report = (node: ts.Node, text: string) => found.push(`${file.getLineAndCharacterOfPosition(node.getStart()).line + 1}: ${text}`);
  const visit = (node: ts.Node) => {
    if ((ts.isJsxSelfClosingElement(node) || ts.isJsxOpeningElement(node)) && isTypingField(node) && attributeOf(node, 'dir') !== 'auto') {
      report(node, `<${node.tagName.getText()}>`);
    }
    const words = wordsOfTheApplication(node);
    if (words !== null) {
      textsOf(words)
        .filter((text) => NAME_OR_TITLE.test(text) && !NOT_OF_A_MEMBER[name]?.includes(text))
        .forEach((text) => report(node, text));
    }
    if (ts.isJsxExpression(node) && node.expression && isHolder(node.parent)) {
      const holder = node.parent;
      const around = holder.parent;
      const isAlone = isHolder(around) && contentOf(holder).length === 1 && contentOf(around).length === 1;
      const isMarked = hasDirection(holder) || (isAlone && hasDirection(around));
      for (const text of textsOf(node.expression)) {
        seen.add(text);
        if (!isMarked && (held.includes(text) || (isMemberText(text) && !NOT_OF_A_MEMBER[name]?.includes(text)))) {
          report(node, text);
        }
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  // A text that got another name in the source must get it here too
  return [...found, ...held.filter((text) => !seen.has(text)).map((text) => `not found: ${text}`)];
}

const paths = readdirSync(import.meta.dirname, { recursive: true, encoding: 'utf8' }).map((path) => path.replaceAll('\\', '/'));
const files = paths.filter((path) => path.endsWith('.tsx') && !/\.(spec|stories)\.tsx$/.test(path));

// The files of words (`invite-link-words.ts`) build their sentences in functions: the ones with the name of a member, a
// community or an item use `sentence`, or `isolate(name)` in a plain string (an accessible name, the title of the browser).
// The name of a scope of the list of events is a word of the application.
const PLAIN_SENTENCES: Record<string, string[]> = { 'Components/Events/event-words.ts': ['scopeOpened'] };

/**
 * The functions and the entries of a file of words that put a name in a plain template string
 */
function plainSentences(source: string): string[] {
  const file = ts.createSourceFile('words.ts', source, ts.ScriptTarget.Latest, true);
  const found: string[] = [];
  const visit = (node: ts.Node, owner: string) => {
    const isNamed = ts.isPropertyAssignment(node) || ts.isFunctionDeclaration(node) || (ts.isVariableDeclaration(node) && node.initializer);
    const name = isNamed && node.name ? node.name.getText() : owner;
    if (ts.isTemplateExpression(node) && !ts.isTaggedTemplateExpression(node.parent) && textsOf(node).some((text) => NAME_OF.test(text))) {
      found.push(name);
    }
    ts.forEachChild(node, (child) => visit(child, name));
  };
  visit(file, '');
  return [...new Set(found)];
}

const wordFiles = paths.filter((path) => /-(words|texts)\.ts$/.test(path));

describe('The direction of the texts of members', () => {
  it('is the one of the text, in the files of words too', () => {
    const found = wordFiles
      .map((path) => [path, plainSentences(readFileSync(`${import.meta.dirname}/${path}`, 'utf8'))] as const)
      .filter(([, sentences]) => sentences.length > 0);

    expect(Object.fromEntries(found)).toEqual(PLAIN_SENTENCES);
  });

  it.each([
    ['a name', 'const saved = (name: string) => `"${name}" saved`;', ['saved']],
    ['the name of an item', 'function line(event: E) { return { text: `By ${event.host?.name ?? "someone"}` }; }', ['text']],
    ['a community', 'const W = { joined: (community: string) => `You joined ${community}` };', ['joined']],
    ['a sentence of the toolkit', 'const saved = (name: string) => sentence`"${name}" saved`;', []],
    ['an isolated name', 'const saved = (name: string) => `"${isolate(name)}" saved`;', []],
    ['a number', 'const left = (count: number) => `${count} left`;', []],
  ])('is checked in a file of words for %s', (_name, source, found) => {
    expect(plainSentences(source)).toEqual(found);
  });

  it('is checked on every screen', () => {
    expect(files.length).toBeGreaterThan(100);
    expect(files).toEqual(expect.arrayContaining(Object.keys(HELD_TEXTS)));
  });

  // One test for each file: to read them all takes seconds, more than one test has on a busy machine
  it.each(files)('is the one of the text in %s', (path) => {
    expect(withoutDirection(readFileSync(`${import.meta.dirname}/${path}`, 'utf8'), path, HELD_TEXTS[path])).toEqual([]);
  });

  it.each([
    ['a title alone', '<h1>{post.title}</h1>', ['1: post.title']],
    [
      'a name with a text next to it',
      '<p dir="auto"><b>{post.author ? post.author.name : "Deleted"}</b> wrote</p>',
      ['1: post.author.name'],
    ],
    ['another direction', '<p dir="ltr">{member?.bio ?? ""}</p>', ['1: member?.bio']],
    ['the element that holds it', '<p dir="auto">{props.community.description || "None"}</p>', []],
    ['a heading with a link', '<h2 dir="auto">\n<a href="/">{event.title}</a>\n</h2>', []],
    ['a fragment', '<p dir="auto"><>{space.name}</> and more</p>', ['1: space.name']],
    ['both sides of a condition', '<p>{isDeleted ? "Deleted" : post.title}</p>', ['1: post.title']],
    ['a text after a condition', '<p>{isOpen && space.description}</p>', ['1: space.description']],
    ['a method of the text', '<p>{comment.body.trim()}</p>', ['1: comment.body']],
    ['a value that is never null', '<p>{post!.title!}</p>', ['1: post!.title']],
    ['a template string', '<p>{`${owner.name}: ${newestPost.title}`}</p>', ['1: owner.name', '1: newestPost.title']],
    ['an item and a participant', '<><b>{item.title}</b><i>{participant.name}</i></>', ['1: item.title', '1: participant.name']],
    ['a component that can drop the attribute', '<Badge dir="auto">{tag.name}</Badge>', ['1: tag.name']],
    ['a component that gives it to its element', '<Link dir="auto">{post.title}</Link>', []],
    ['a text of the application', '<p>{section.title}</p>', []],
    ['the title of a dialog', '<ConfirmDialog title={`Delete ${deleting?.name ?? ""}?`} />', ['1: deleting?.name']],
    ['the title of a section', '<ActionSection title={isOne ? "It" : `In ${communityName}`} />', ['1: communityName']],
    ['a title that a function builds', '() => { const title = `Delete ${group.name}?`; return { title }; }', ['1: group.name']],
    ['a title that a function gives', '() => ({ title: `Delete ${name}?` })', ['1: name']],
    ['a title with the text in a sentence', '<ConfirmDialog title={sentence`Delete ${space.name}?`} />', []],
    ['a title of the application', '<Dialog title={TAG_WORDS.title} />', []],
    ['the title of another component', '<iframe title={video.title} />', []],
    ['a toast', '{ summary: "Saved", detail: `Rules of ${group.name}` }', ['1: group.name']],
    ['a toast with a sentence', '{ summary: sentence`${member.name} was removed` }', []],
    [
      'a typing field',
      '<><input type="search" /><textarea /><input type={type} dir="ltr" /></>',
      ['1: <input>', '1: <textarea>', '1: <input>'],
    ],
    ['a typing field with a direction', '<><input dir="auto" /><textarea dir="auto" {...props} /></>', []],
    ['a field without typing', '<><input type="file" /><input type="text" hidden /><ComboboxInput as={Field} /></>', []],
    ['a text that a variable holds', '<p>{title}</p>', ['1: title'], ['title']],
    ['a text that is no longer there', '<p>{title}</p>', ['not found: name'], ['name']],
  ])('is checked for %s', (_name, source, found, held: string[] = []) => {
    expect(withoutDirection(`const element = ${source};`, undefined, held)).toEqual(found);
  });
});
