import { readdirSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

// A text that a member wrote takes its direction from its own letters (`dir="auto"`): an Arabic or a Hebrew title reads from
// the right in an English page, and its punctuation is at the right end. This reads the source of the application and
// finds the elements that show such a text. The element that holds the text has the attribute, or the element around it when
// the text is all that it holds (a heading with a link).
//
// It knows a text by its name in the source: `newestPost.title`, `space.name`. It reads both sides of a condition, a template
// string, and a method of the text (`post.title.trim()`). It does not see:
// - a text that has another name (`const title = post.title`): add it to HELD_TEXTS;
// - a text that a function gives (`firstWords(post)`): HELD_TEXTS too;
// - a text in a prop (`<CardHeader title={post.title} />`): give an element with the attribute, or put it in the component.

// The title, the words and the description of an item, and the texts that a person writes about themselves
const ITEM =
  /(post|page|event|previous|next|material|notification|moderationCase|decision|lockScreen|resource|member|community|group|report|line|choice|space|comment|message|item)$/i;
const ITEM_TEXT = /^(title|excerpt|bio|headline|location|description|content_title|content_copy|body|text)$/;
// The names that the managers of a community give, and the names of persons
const NAMED = /(space|community|group|tag|inviteLink|member|author|curator|block|reporter|user|owner|participant)$/i;

function isMemberText(text: string): boolean {
  const [, owner = '', property = ''] = /(\w+)[?!]*\.(\w+)$/.exec(text) ?? [];
  return (ITEM.test(owner) && ITEM_TEXT.test(property)) || (NAMED.test(owner) && property === 'name');
}

// The chat and the direct messages: not checked here
const NOT_CHECKED = [/^Components\/Chat\//, /^Components\/Messages\//, /^Pages\/Messages\//, /^Pages\/Spaces\/Show\.tsx$/];

// The texts of members that the rule cannot know by their name
const HELD_TEXTS: Record<string, string[]> = {
  'Components/Comments/CommentSection.tsx': ['authorName'],
  'Components/Events/EventMeeting.tsx': ['place'],
  'Components/Notifications/CatchUpCard.tsx': ['catchUpLineHeadline(line, zone)'],
  'Components/Resources/CapturedArticle.tsx': ['excerpt'],
  'Components/Resources/ResourceCard.tsx': ['name', 'description'],
  'Components/Resources/ResourceDetails.tsx': ['name', 'page.name'],
  'Components/SpacePages/LessonQuiz.tsx': ['choice.label'],
  'Components/Spaces/LockScreen.tsx': ['name', 'text'],
  'Components/ui/Breadcrumb.tsx': ['item.label'],
  'Components/ui/MarkdownEditor.tsx': ['suggestion.name'],
  'Pages/Posts/Show.tsx': ['postTitle'],
  'Pages/Profile/Partials/SpaceLevelsForm.tsx': ['space.space_name'],
};

// The texts of the application that have such a name
const NOT_OF_A_MEMBER: Record<string, string[]> = {
  'Components/Footer.tsx': ['group.title'],
  'Components/Notifications/NotificationsProvider.tsx': ['message.text'],
};

// The components that give `dir` to their element. Another component can drop it, so it does not count there
const GIVES_DIRECTION = ['Link', 'Title', 'SectionTitle'];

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

const hasDirection = (element: Holder) =>
  ts.isJsxElement(element) &&
  (/^[a-z]/.test(element.openingElement.tagName.getText()) || GIVES_DIRECTION.includes(element.openingElement.tagName.getText())) &&
  element.openingElement.attributes.properties.some(
    (attribute) =>
      ts.isJsxAttribute(attribute) &&
      attribute.name.getText() === 'dir' &&
      attribute.initializer !== undefined &&
      ts.isStringLiteral(attribute.initializer) &&
      attribute.initializer.text === 'auto',
  );

const contentOf = (element: Holder) => element.children.filter((child) => !(ts.isJsxText(child) && child.containsOnlyTriviaWhiteSpaces));

/**
 * The texts of members without a direction in a source file, as "line: expression"
 */
function withoutDirection(source: string, name = 'Component.tsx', held: readonly string[] = []): string[] {
  const file = ts.createSourceFile(name, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const found: string[] = [];
  const seen = new Set<string>();
  const visit = (node: ts.Node) => {
    if (ts.isJsxExpression(node) && node.expression && isHolder(node.parent)) {
      const holder = node.parent;
      const around = holder.parent;
      const isAlone = isHolder(around) && contentOf(holder).length === 1 && contentOf(around).length === 1;
      const isMarked = hasDirection(holder) || (isAlone && hasDirection(around));
      for (const text of textsOf(node.expression)) {
        seen.add(text);
        if (!isMarked && (held.includes(text) || (isMemberText(text) && !NOT_OF_A_MEMBER[name]?.includes(text)))) {
          found.push(`${file.getLineAndCharacterOfPosition(node.getStart()).line + 1}: ${text}`);
        }
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  // A text that got another name in the source must get it here too
  return [...found, ...held.filter((text) => !seen.has(text)).map((text) => `not found: ${text}`)];
}

const files = readdirSync(import.meta.dirname, { recursive: true, encoding: 'utf8' })
  .map((path) => path.replaceAll('\\', '/'))
  .filter((path) => path.endsWith('.tsx') && !/\.(spec|stories)\.tsx$/.test(path) && !NOT_CHECKED.some((place) => place.test(path)));

describe('The direction of the texts of members', () => {
  it('is the one of the text, on every screen', () => {
    const found = files.flatMap((path) =>
      withoutDirection(readFileSync(`${import.meta.dirname}/${path}`, 'utf8'), path, HELD_TEXTS[path]).map((place) => `${path}:${place}`),
    );

    expect(files.length).toBeGreaterThan(100);
    expect(files).toEqual(expect.arrayContaining(Object.keys(HELD_TEXTS)));
    expect(found).toEqual([]);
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
    ['a text that a variable holds', '<p>{title}</p>', ['1: title'], ['title']],
    ['a text that is no longer there', '<p>{title}</p>', ['not found: name'], ['name']],
  ])('is checked for %s', (_name, source, found, held: string[] = []) => {
    expect(withoutDirection(`const element = ${source};`, undefined, held)).toEqual(found);
  });
});
