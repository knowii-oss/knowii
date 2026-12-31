import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import type { BadgeProps } from './Components/ui';
import { classTextsOf, linesOf } from './test-utils/source-texts';

/**
 * One label (#1602): the `Badge`. A state in the life of a thing ("Draft") and a mark that only some items have ("New") are a
 * badge. A fact that each item has is plain text, and several facts are one `MetaLine`. A role is always a badge.
 */
const sources = import.meta.glob<string>(['./**/*.{ts,tsx}', '!./**/*.{spec,stories}.{ts,tsx}', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

// Small boxes with round corners that are no label: how many the file has, and what they are
const OTHER_BOXES: Readonly<Record<string, readonly [boxes: number, is: string]>> = {
  './Components/Rooms/Door.tsx': [1, 'a caption on a picture'],
  './Components/Rooms/PersonPicture.tsx': [1, 'a caption on a picture'],
  './Components/Rooms/SharedScreen.tsx': [1, 'a caption on a picture'],
  './Components/Video/FilmPlayer.tsx': [2, 'the captions on a film'],
  './Components/ui/Badge.tsx': [1, 'the label itself'],
  './Components/ui/CountBadge.tsx': [2, 'a count of what is new'],
  './Pages/Profile/Partials/EntitlementsCard.tsx': [1, 'code: the key of a right'],
};

// The filled label says "new for you" or "the next one", and nothing else. A role or a plan in this color looks like a main action
const FILLED = ['./Components/Notifications/NotificationLine.tsx', './Components/ui/StepList.tsx'];

// A color of the tags has no meaning: it stands on a tag that people name, and on the parts of the storage bar
const TAG_COLORS = ['./Components/Communities/StorageMeter.tsx', './Components/ui/Badge.tsx'];

// The full color of a state: how many the file has, and what says the same without a color
const STATE_FILLS: Readonly<Record<string, readonly [fills: number, says: string]>> = {
  './Components/Communities/PlanLimits.tsx': [1, 'a bar: the label "Almost full", and a sentence at the limit'],
  './Components/Programs/ProgramProgressBar.tsx': [1, 'a bar: "2 of 4 steps done"'],
  './Components/Rooms/DeviceControls.tsx': [1, 'a bar: how loud the microphone hears you, as it moves'],
  './Components/ui/Dot.tsx': [1, 'the dot of a person who is here: its name says so'],
  './Components/ui/PasswordInput.tsx': [3, 'a bar: a word says how strong the password is'],
  './Components/ui/Toaster.tsx': [3, 'the edge of a message: its words and its icon'],
};

const has = (classes: readonly string[], wanted: RegExp) => classes.some((one) => wanted.test(one));
// What a person can reach is a control, and what only a screen reader has no look. `hover:` alone makes no control
const isControl = (classes: readonly string[]) => has(classes, /^(focus(-visible)?:|cursor-pointer$|touch-target$|sr-only$)/);
/** Round corners, a small space at the sides, and the height of one line or its small text: the shape of a label */
const looksLikeLabel = (classes: readonly string[]) =>
  has(classes, /^rounded(-(sm|md|lg|xl|full))?$/) &&
  has(classes, /^p[xse]?-(1|1\.5|2|2\.5|3|\[\d+px\])$/) &&
  has(classes, /^(py-(px|0\.5|1)|h-(4|5|6)|leading-(4|5|6)|text-xs)$/) &&
  !isControl(classes);

// The current item that has another sign than `currentItemClasses`
const OTHER_SIGNS: Readonly<Record<string, string>> = {
  './Layouts/AppLayout.tsx': 'none: on the page of the search, its title has the name of the button',
  './Components/PageHeader.tsx': 'the last part of a path: it is no link',
  './Components/ui/Breadcrumb.tsx': 'the last part of a path: it is no link',
  './Components/ui/LinkTabs.tsx': 'a line under the open view',
  './Components/ui/NavItem.tsx': 'a line under its words',
  './Components/ui/Stepper.tsx': 'the number of the step, with a thick border in a contrast theme',
};

// A full fill, not a thin one (`bg-success/10`), which stands behind words
const STATE_FILL = /^(\S+:)?bg-(success|warning|danger-text)$/;
const stateMaps = import.meta.glob<Readonly<Record<string, Readonly<Record<string, BadgeProps>>>>>('./**/*-state-badges.tsx', {
  eager: true,
});
// The words with a color: written into a plain label, they have no color and no icon. A fact ("Full") looks the same in both
const COLORED_WORDS = new Set(
  Object.values(stateMaps)
    .flatMap((file) => Object.values(file))
    .flatMap((map) => Object.values(map))
    .filter(({ variant }) => variant !== undefined && variant !== 'neutral')
    .map(({ children }) => children),
);
// The same words, read from the list of the words of a thing
const STATE_WORD =
  /\.states\b|_WORDS\.(status|replayBadges|youSaid)\b|\.(draft|published|unpublished|archived|cancelled|failed|happeningNow)\b/;

const isAttribute = (node: ts.Node, name: string): node is ts.JsxAttribute =>
  ts.isJsxAttribute(node) && node.name.getText() === name && node.parent.parent.tagName.getText() === 'Badge';

/** `PROGRAM_STATE_BADGES.draft` or `PROGRAM_STATE_BADGES[state]`, or a choice between such rows */
const isRowOfMap = (node: ts.Expression): boolean => {
  if (ts.isParenthesizedExpression(node)) {
    return isRowOfMap(node.expression);
  }
  if (ts.isConditionalExpression(node)) {
    return isRowOfMap(node.whenTrue) && isRowOfMap(node.whenFalse);
  }
  return (ts.isPropertyAccessExpression(node) || ts.isElementAccessExpression(node)) && /^[A-Z_]+_BADGES$/.test(node.expression.getText());
};

/** A word with a color, in the text of a label or in a choice in it */
const saysState = (node: ts.Node): boolean =>
  ((ts.isJsxText(node) || ts.isStringLiteralLike(node)) && COLORED_WORDS.has(node.text.trim())) ||
  (ts.isPropertyAccessExpression(node) && STATE_WORD.test(node.getText())) ||
  (ts.forEachChild(node, saysState) ?? false);

/** The lines of the labels that say a state in a way of their own */
const wrongLabelsOf = (source: string) =>
  linesOf(source, (node) => {
    if (!(ts.isJsxOpeningElement(node) || ts.isJsxSelfClosingElement(node)) || node.tagName.getText() !== 'Badge') {
      return false;
    }
    const { properties } = node.attributes;
    const words = ts.isJsxOpeningElement(node) ? [...node.parent.children] : [];
    const others = properties.filter((one) => !(ts.isJsxAttribute(one) && one.name.getText() === 'key'));
    const spread = properties.find(ts.isJsxSpreadAttribute);
    if (spread) {
      return others.length > 1 || words.some((child) => child.getText().trim() !== '') || !isRowOfMap(spread.expression);
    }
    return (
      words.some(saysState) ||
      properties.some(
        (one) =>
          (isAttribute(one, 'variant') && one.initializer?.getText() !== '"accent"') ||
          (isAttribute(one, 'color') && one.initializer !== undefined && ts.isStringLiteral(one.initializer)),
      )
    );
  });

const boxesOf = (source: string) => classTextsOf(source).filter(({ text }) => looksLikeLabel(text.split(' ')));

// Before the tests: to read every file takes seconds, more than one test has on a busy machine
const boxes = Object.entries(sources).flatMap(([path, source]) => boxesOf(source).map(({ line, text }) => ({ path, line, text })));

describe('one label', () => {
  it('knows the shape of a label, and not the one of a control, a card or a line of text', () => {
    const found = boxesOf(`
      const chip = 'rounded-full border border-border px-2 py-0.5';
      const a = <i className={cn('rounded-lg bg-overlay/10', isSmall && 'px-3 py-1')} />;
      const b = <i className="inline-block h-5 rounded px-1.5 text-xs" />;
      const c = <button className="cursor-pointer rounded-full px-2 py-1 hover:bg-overlay/10" />;
      const d = <div className="rounded-xl border p-4" />;
      const e = <p className="px-2 py-1" />;
      const f = <i className="rounded bg-overlay/10 px-1.5 text-xs hover:bg-overlay/15" />;
      const g = <i className="rounded-md p-1 text-xs" />;
      const h = <ul className="rounded-lg border p-1 shadow-lg" />;
      const i = <i className="rounded border px-2 text-sm leading-5" />;
      const j = <i className="rounded border py-1 ps-2 pe-2" />;
    `);
    expect(found.map(({ line }) => line)).toEqual([2, 3, 4, 8, 9, 11, 12]);
  });

  it('is not made by hand', () => {
    const counts: Record<string, number> = {};
    boxes.forEach(({ path }) => (counts[path] = (counts[path] ?? 0) + 1));
    const others = boxes.filter(({ path }) => counts[path] !== OTHER_BOXES[path]?.[0]);
    const help = `A label is a \`Badge\`, and a fact that each item has is plain text (\`MetaLine\`). Something else gets a row in this file, with
what it is, or the row of its file another number. A row without a box goes.
${others.map(({ path, line, text }) => `${path}:${line} ${text}`).join('\n')}`;
    expect(counts, help).toEqual(Object.fromEntries(Object.entries(OTHER_BOXES).map(([path, [count]]) => [path, count])));
  });

  it('takes the look of a state from the map of its thing, never from the place that shows it', () => {
    const files = Object.fromEntries(
      Object.entries(sources)
        .map(([path, source]) => [path, wrongLabelsOf(source)] as const)
        .filter(([, lines]) => lines.length > 0),
    );
    expect(
      files,
      `Write \`<Badge {...PROGRAM_STATE_BADGES.draft} />\`: the word, the variant and the icon of a state are in one map, and nothing is
beside them. A fact has no variant. A color is the one that somebody gave to a tag`,
    ).toEqual({});
  });

  it('sees a state that has no look, a look of its own, or another word', () => {
    const label = (code: string) => wrongLabelsOf(`const a = ${code};`);
    for (const wrong of [
      '<Badge variant="warning" icon={<FaClock />}>Late</Badge>',
      '<Badge variant={isLate ? "warning" : "neutral"}>Late</Badge>',
      '<Badge color="orange">Draft</Badge>',
      '<Badge>Draft</Badge>',
      '<Badge>{PROGRAM_WORDS.states.draft}</Badge>',
      '<Badge>{EVENT_WORDS.cancelled}</Badge>',
      '<Badge {...look}>Draft</Badge>',
      '<Badge {...look} />',
      '<Badge {...{ children: "Draft" }} />',
      '<Badge {...PROGRAM_STATE_BADGES.draft}>Hidden</Badge>',
      '<Badge {...PROGRAM_STATE_BADGES.draft} icon={<></>} />',
      '<Badge {...(isDraft ? PROGRAM_STATE_BADGES.draft : look)} />',
      '<Badge>Almost full</Badge>',
      '<Badge>{"Active"}</Badge>',
      '<Badge>{isDraft ? "Draft" : "Late"}</Badge>',
      '<Badge>{INVITE_LINK_WORDS.status[link.status]}</Badge>',
      '<Badge>{EVENT_WORDS.youSaid("yes")}</Badge>',
    ]) {
      expect(label(wrong), wrong).toEqual([1]);
    }
    for (const right of [
      '<Badge {...PROGRAM_STATE_BADGES.draft} />',
      '<Badge {...(isRight ? QUIZ_RESULT_BADGES.correct : QUIZ_RESULT_BADGES.notCorrect)} />',
      '<Badge key={state} {...PROGRAM_STATE_BADGES[state]} />',
      '<Badge {...PROGRAM_STATE_BADGES[isDraft ? "draft" : "published"]} />',
      '<Badge {...(isLive ? EVENT_STATE_BADGES.happeningNow : isOff ? EVENT_STATE_BADGES.cancelled : EVENT_STATE_BADGES.draft)} />',
      '<Badge {...(\n  isRight\n    ? QUIZ_RESULT_BADGES.correct\n    : QUIZ_RESULT_BADGES.notCorrect\n)} />',
      '<Badge>Full</Badge>',
      '<Badge>Free preview</Badge>',
      '<Badge icon={<FaThumbtack />}>Pinned</Badge>',
      '<Badge variant="accent">New</Badge>',
      '<Badge color={tag.color}>{tag.name}</Badge>',
    ]) {
      expect(label(right), right).toEqual([]);
    }
  });

  it('keeps each map of states in a file of its own', () => {
    const files = Object.keys(sources).filter((path) => /\bBadgeProps\b/.test(sources[path] ?? '') && !path.endsWith('-state-badges.tsx'));
    expect(files.sort(), 'A map goes in a file `…-state-badges.tsx`: `state-badges.spec.tsx` compares them all').toEqual([
      './Components/ui/Badge.tsx',
    ]);
  });

  it('is filled only for something new and for the next one', () => {
    const files = Object.keys(sources).filter(
      (path) => linesOf(sources[path] ?? '', (node) => isAttribute(node, 'variant') && /['"]accent['"]/.test(node.getText())).length > 0,
    );
    expect(files.sort(), 'The filled label says "New" or "Next". Another mark is a `<Badge>` without a variant').toEqual(FILLED);
  });
});

describe('a color of a state', () => {
  it('never stands alone: something says the same in words or with a sign', () => {
    const counts: Record<string, number> = {};
    for (const [path, source] of Object.entries(sources)) {
      const fills = classTextsOf(source).flatMap(({ text }) => text.split(' ').filter((one) => STATE_FILL.test(one)));
      if (fills.length > 0) {
        counts[path] = fills.length;
      }
    }
    expect(counts, 'A person who sees no red and green reads what? Write it in the row of the file. A dot alone is not enough').toEqual(
      Object.fromEntries(Object.entries(STATE_FILLS).map(([path, [count]]) => [path, count])),
    );
  });

  it('is never a color of the tags', () => {
    const files = Object.keys(sources).filter((path) => /\b(bg|text|border|fill|stroke|outline|ring)-tag-/.test(sources[path] ?? ''));
    expect(files.sort(), 'A state takes `success`, `warning` or `danger-text`').toEqual(TAG_COLORS);
  });
});

describe('the current item of a list', () => {
  it('has a sign beside its fill, in each file that marks one', () => {
    const files = Object.keys(sources).filter((path) => {
      const marks = (node: ts.Node) =>
        (ts.isJsxAttribute(node) || ts.isPropertyAssignment(node)) && /^'?aria-current'?$/.test(node.name.getText());
      return linesOf(sources[path] ?? '', marks).length > 0;
    });
    const without = files.filter((path) => !(sources[path] ?? '').includes('currentItemClasses'));
    expect(without.sort(), 'A fill alone is less than 1.6:1. Take `currentItemClasses`, or write here what the sign is').toEqual(
      Object.keys(OTHER_SIGNS).sort(),
    );
  });
});
