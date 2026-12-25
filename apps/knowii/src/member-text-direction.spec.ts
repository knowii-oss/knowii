import { readdirSync, readFileSync } from 'node:fs';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

// A text that a member wrote takes its direction from its own letters (`dir="auto"`): an Arabic or a Hebrew title reads from
// the right in an English page, and its punctuation is at the right end. This reads the source of the application and
// finds the elements that show such a text. The element that holds the text has the attribute, or the element around it when
// the text is all that it holds (a heading with a link).

// The title, the words and the description of an item, and the texts that a person writes about themselves; the names that
// the managers of a community give; the names of persons
const ITEM_TEXT =
  /\b(?!group\.title)(post|page|event|previous|next|material|notification|moderationCase|decision|lockScreen|resource|member|community|group|report|line|choice)\??\.(title|excerpt|bio|headline|location|description|content_title|content_copy|body|text|label)$/;
const GIVEN_NAME = /\b(space|community|group|spaceGroup|tag|link)\??\.name$|\bspace\.space_name$/;
const PERSON_NAME = /\b(member|author|curator|block|reporter|user)\??\.name$/;

const isMemberText = (text: string) => [ITEM_TEXT, GIVEN_NAME, PERSON_NAME].some((rule) => rule.test(text));

// The chat and the direct messages: not checked here
const NOT_CHECKED = [/^Components\/Chat\//, /^Components\/Messages\//, /^Pages\/Messages\//, /^Pages\/Spaces\/Show\.tsx$/];

// The texts of members that a variable or a function gives: the rule above cannot know them by their name
const HELD_TEXTS: Record<string, string[]> = {
  'Components/Comments/CommentSection.tsx': ['authorName'],
  'Components/Events/EventMeeting.tsx': ['place'],
  'Components/Moderation/ModerationCaseList.tsx': ['`${moderationCase.content_title}. `'],
  'Components/Notifications/CatchUpCard.tsx': ['catchUpLineHeadline(line, zone)'],
  'Components/Resources/CapturedArticle.tsx': ['excerpt'],
  'Components/Resources/ResourceCard.tsx': ['name', 'description'],
  'Components/Resources/ResourceDetails.tsx': ['name', 'page.name'],
  'Components/Spaces/LockScreen.tsx': ['space.name', 'name', 'text'],
  'Components/ui/Breadcrumb.tsx': ['item.label'],
  'Components/ui/MarkdownEditor.tsx': ['suggestion.name'],
  'Pages/Communities/Public.tsx': ['community.name'],
  'Pages/Posts/Show.tsx': ['postTitle'],
};

// A fragment (`<>...</>`) holds a text too, and has no attribute
type Holder = ts.JsxElement | ts.JsxFragment;

function textOf(expression: ts.Expression): string {
  // `text || 'No text yet'` and `person?.name ?? 'Deleted member'` show the text of the left side
  if (
    ts.isBinaryExpression(expression) &&
    [ts.SyntaxKind.BarBarToken, ts.SyntaxKind.QuestionQuestionToken].includes(expression.operatorToken.kind)
  ) {
    return textOf(expression.left);
  }
  // `person ? person.name : 'Deleted member'`
  if (ts.isConditionalExpression(expression)) {
    return textOf(expression.whenTrue);
  }
  return expression.getText();
}

const isHolder = (node: ts.Node): node is Holder => ts.isJsxElement(node) || ts.isJsxFragment(node);

const hasDirection = (element: Holder) =>
  ts.isJsxElement(element) &&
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
      const text = textOf(node.expression);
      const holder = node.parent;
      const around = holder.parent;
      const isAlone = isHolder(around) && contentOf(holder).length === 1 && contentOf(around).length === 1;
      seen.add(text);
      if ((isMemberText(text) || held.includes(text)) && !hasDirection(holder) && !(isAlone && hasDirection(around))) {
        found.push(`${file.getLineAndCharacterOfPosition(node.getStart()).line + 1}: ${text}`);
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
    ['a text of the application', '<p>{section.title}</p>', []],
    ['a text that a variable holds', '<p>{title}</p>', ['1: title'], ['title']],
    ['a text that is no longer there', '<p>{title}</p>', ['not found: name'], ['name']],
  ])('is checked for %s', (_name, source, found, held: string[] = []) => {
    expect(withoutDirection(`const element = ${source};`, undefined, held)).toEqual(found);
  });
});
