import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { activeEntryClasses } from './Components/ui/active-entry';
import { BADGE_COLORS } from './Components/ui/Badge';
import { NEW_DOT_FILL_TOKEN } from './Components/ui/NewDot';

// Read from the disk: Vitest gives an empty string for a CSS import, also with ?raw
const styles = readFileSync(`${import.meta.dirname}/styles.css`, 'utf8');
const commentItem = readFileSync(`${import.meta.dirname}/Components/Comments/CommentItem.tsx`, 'utf8');
const conversationList = readFileSync(`${import.meta.dirname}/Components/Messages/ConversationList.tsx`, 'utf8');

// The contrast of the color tokens (#1562, #1568, #1613): each text token on each surface where the application uses it,
// read from styles.css for both themes. WCAG 2 (1.4.3 and 1.4.11): 4.5:1 for text, 3:1 for large text and for the
// borders of controls. A token with an alpha (white at 70 %) is blended on the surface first. When a check fails,
// change the token, not the minimum.

const TEXT = 4.5;
const LARGE_TEXT = 3;
const CONTROL_BORDER = 3;
const GRAPHIC = 3;

type Theme = 'dark' | 'light';
type Rgb = readonly [number, number, number];

interface Color {
  rgb: Rgb;
  alpha: number;
}

interface Pair {
  token: string;
  surfaces: readonly string[];
  min: number;
  usedBy: string;
}

const ALL_SURFACES = ['background', 'surface', 'surface-elevated', 'well'] as const;

// The palette of the member tags (#1389, ADR 0060): the border and the mark of a Badge, never text (WCAG 1.4.11)
const TAG_PAIRS: readonly Pair[] = BADGE_COLORS.map((color) => ({
  token: `tag-${color}`,
  surfaces: ALL_SURFACES,
  min: CONTROL_BORDER,
  usedBy: 'the border and the mark of a member tag (#1389)',
}));

const PAIRS: Record<Theme, readonly Pair[]> = {
  dark: [
    { token: 'primary', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'all text' },
    { token: 'muted', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'secondary text, the lines of the bell panel (#1568)' },
    { token: 'secondary-text', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'links, mentions, the chat (#1562)' },
    { token: 'danger-text', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'error messages, the alerts of raised panels (#1648)' },
    { token: 'success', surfaces: ['background', 'surface', 'well'], min: TEXT, usedBy: 'status messages, quiz results' },
    { token: 'warning', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'the word and the icon of a draft, a warning (#1602)' },
    {
      token: 'border-strong',
      surfaces: ['surface', 'well'],
      min: CONTROL_BORDER,
      usedBy: 'fields, check boxes, the stepper, dashed boxes (#1648)',
    },
    ...TAG_PAIRS,
  ],
  light: [
    { token: 'primary', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'all text' },
    { token: 'muted', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'secondary text' },
    { token: 'secondary-text', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'links, mentions, the chat' },
    { token: 'danger-text', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'error messages' },
    { token: 'success', surfaces: ALL_SURFACES, min: TEXT, usedBy: 'status messages, quiz results on the well (#1648)' },
    {
      token: 'warning',
      surfaces: ['background', 'surface', 'surface-elevated'],
      min: TEXT,
      usedBy: 'the word and the icon of a draft (#1602)',
    },
    { token: 'warning', surfaces: ['well'], min: GRAPHIC, usedBy: 'an icon beside a text in the text color (#1602)' },
    { token: 'border-strong', surfaces: ['well'], min: CONTROL_BORDER, usedBy: 'fields, check boxes, radio buttons' },
    ...TAG_PAIRS,
  ],
};

// The disc of a person without a picture (#1602). In the live room and beside "Here now" the two letters are all that says
// who it is: they are text. The disc is a help for the eye, and WCAG asks no number for it. This one is ours.
const AVATAR_DISC = 1.25;

const OPEN_CONVERSATION = Number(/active && 'bg-overlay\/(\d+)/.exec(conversationList)?.[1]);

// Where an avatar stands: on each surface, and on its rows under the pointer, with the focus or current (the overlay in %)
const AVATAR_ROWS: Readonly<Record<(typeof ALL_SURFACES)[number], readonly number[]>> = {
  background: [0, 5, 10, OPEN_CONVERSATION],
  surface: [0, 5, 10],
  'surface-elevated': [0, 5, 10],
  well: [0, 5, 10],
};

/** The text between `start` and the first line that closes a block at the top level after it */
function block(start: string): string {
  const from = styles.indexOf(start);
  expect(from, start).toBeGreaterThanOrEqual(0);
  const to = styles.indexOf('\n}', from);
  return styles.slice(from, to);
}

function declarations(source: string): Map<string, string> {
  return new Map([...source.matchAll(/--color-([\w-]+):\s*([^;]+);/g)].map(([, name = '', value = '']) => [name, value.trim()]));
}

// The light theme sets only what changes: the other tokens come from @theme
const darkTokens = declarations(block('@theme {'));
const tokens: Record<Theme, Map<string, string>> = {
  dark: darkTokens,
  light: new Map([...darkTokens, ...declarations(block("[data-theme='light'] {"))]),
};

function parseColor(value: string): Color {
  const hex = /^#([\da-f]{2})([\da-f]{2})([\da-f]{2})$/i.exec(value);
  if (hex) {
    const [, r = '', g = '', b = ''] = hex;
    return { rgb: [parseInt(r, 16), parseInt(g, 16), parseInt(b, 16)], alpha: 1 };
  }
  const rgb = /^rgb\((\d+) (\d+) (\d+) \/ ([\d.]+)\)$/.exec(value);
  if (rgb) {
    const [, r = '', g = '', b = '', alpha = ''] = rgb;
    return { rgb: [Number(r), Number(g), Number(b)], alpha: Number(alpha) };
  }
  throw new Error(`Unknown color value: ${value}`);
}

function token(theme: Theme, name: string): Color {
  const value = tokens[theme].get(name);
  if (value === undefined) {
    throw new Error(`No token --color-${name} in the ${theme} theme`);
  }
  return parseColor(value);
}

function luminance([r, g, b]: Rgb): number {
  const channel = (value: number) => {
    const c = value / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
}

/** A color with an alpha, blended on an opaque surface */
function blendOn(color: Color, surface: Color): Rgb {
  const [r = 0, g = 0, b = 0] = color.rgb.map((value, i) => value * color.alpha + (surface.rgb[i] ?? 0) * (1 - color.alpha));
  return [r, g, b];
}

/** A surface with the overlay on it: a row under the pointer, with the focus, or the current one */
function rowOn(theme: Theme, surface: string, percent: number): Color {
  return { rgb: blendOn({ rgb: token(theme, 'overlay').rgb, alpha: percent / 100 }, token(theme, surface)), alpha: 1 };
}

/** WCAG 2 contrast of a color (blended on the surface when it has an alpha) on an opaque surface */
function contrast(color: Color, surface: Color): number {
  const a = luminance(blendOn(color, surface));
  const s = luminance(surface.rgb);
  return (Math.max(a, s) + 0.05) / (Math.min(a, s) + 0.05);
}

// The stops of the gradient word of the home headline (text-gradient-brand): the base is the light theme, the
// `@variant dark` block the dark theme
function gradientStops(theme: Theme): Color[] {
  const utility = block('@utility text-gradient-brand {');
  const darkAt = utility.indexOf('@variant dark {');
  const source = theme === 'dark' ? utility.slice(darkAt) : utility.slice(0, darkAt);
  const gradient = /linear-gradient\(90deg, ([^)]+)\)/.exec(source)?.[1] ?? '';
  return gradient.split(',').map((stop) => parseColor(stop.trim()));
}

it('finds the fill of the open conversation in ConversationList.tsx', () => {
  expect(
    OPEN_CONVERSATION,
    "Written in another way there? Change the pattern of OPEN_CONVERSATION: `active && 'bg-overlay/…'`",
  ).toBeGreaterThan(0);
});

describe.each<Theme>(['dark', 'light'])('the contrast of the %s theme', (theme) => {
  it('reads the tokens from styles.css', () => {
    expect(tokens[theme].size).toBeGreaterThan(10);
    // The light theme sets its own palette of tags: none comes from the dark one
    BADGE_COLORS.forEach((color) =>
      expect(declarations(block(theme === 'dark' ? '@theme {' : "[data-theme='light'] {")).has(`tag-${color}`), color).toBe(true),
    );
    ALL_SURFACES.forEach((surface) => expect(token(theme, surface).alpha, surface).toBe(1));
  });

  describe.each(PAIRS[theme])('$token ($usedBy)', ({ token: name, surfaces, min }) => {
    it.each(surfaces)(`reaches ${min}:1 on %s`, (surface) => {
      expect(contrast(token(theme, name), token(theme, surface))).toBeGreaterThanOrEqual(min);
    });
  });

  it(`gives the letters of a person without a picture ${TEXT}:1 on their disc`, () => {
    expect(contrast(token(theme, 'avatar-text'), token(theme, 'avatar'))).toBeGreaterThanOrEqual(TEXT);
  });

  it.each(ALL_SURFACES)(`shows the disc of a person without a picture (${AVATAR_DISC}:1) on %s and on its rows`, (surface) => {
    const disc = token(theme, 'avatar');
    AVATAR_ROWS[surface].forEach((percent) =>
      expect(contrast(disc, rowOn(theme, surface, percent)), `${surface} with the overlay at ${percent} %`).toBeGreaterThanOrEqual(
        AVATAR_DISC,
      ),
    );
  });

  // The active entry of a list (activeEntryClasses): its fill alone is too weak for a state, its outline is not
  it(`gives the outline of the active entry ${GRAPHIC}:1 on its own fill and on surface-elevated`, () => {
    [0, 10].forEach((percent) =>
      expect(contrast(token(theme, 'primary'), rowOn(theme, 'surface-elevated', percent))).toBeGreaterThanOrEqual(GRAPHIC),
    );
  });

  // A white card in the bell, a row in a menu: the two levels are not the same color
  it('has another color for what floats over the page than for a card', () => {
    expect(token(theme, 'surface-elevated').rgb).not.toEqual(token(theme, 'surface').rgb);
  });

  // The icons of a state in a menu and in the bell. On the active entry a text in these colors would be too weak: its words
  // have the text color
  it.each(['success', 'warning', 'danger-text'])(`gives an icon in %s ${GRAPHIC}:1 on each row of surface-elevated`, (name) => {
    [0, 5, 10].forEach((percent) =>
      expect(contrast(token(theme, name), rowOn(theme, 'surface-elevated', percent)), `the overlay at ${percent} %`).toBeGreaterThanOrEqual(
        GRAPHIC,
      ),
    );
  });

  // A card under the pointer (`hover-layer`): its links and its states keep their contrast
  it.each(['primary', 'muted', 'secondary-text', 'success', 'warning'])(`gives %s ${TEXT}:1 on a card under the pointer`, (name) => {
    const percent = Number(/var\(--color-overlay\) (\d+)%/.exec(block('@utility hover-layer {'))?.[1]);
    expect(contrast(token(theme, name), rowOn(theme, 'surface', percent))).toBeGreaterThanOrEqual(TEXT);
  });

  // A row of a raised panel under the pointer or with the focus (the lines of the bell panel, the entries of a menu):
  // the overlay at 5 % or 10 % on surface-elevated (#1648)
  it.each([5, 10])(`gives muted text ${TEXT}:1 on a row of surface-elevated with the overlay at %i %%`, (percent) => {
    expect(contrast(token(theme, 'muted'), rowOn(theme, 'surface-elevated', percent))).toBeGreaterThanOrEqual(TEXT);
  });

  // Where a name has a second, grey text: the members to mention and the ones of a new conversation, and the options with a description
  it(`gives muted text ${TEXT}:1 on the active entry of a list to choose from`, () => {
    const percent = Number(/data-focus:bg-overlay\/(\d+)/.exec(activeEntryClasses)?.[1]);
    expect(contrast(token(theme, 'muted'), rowOn(theme, 'surface-elevated', percent))).toBeGreaterThanOrEqual(TEXT);
  });

  // The entry of the open page in a menu (NavItem, #1579): the overlay at 15 %, and at 20 % under the cursor of the menu
  it.each([15, 20])(`gives primary text ${TEXT}:1 on the open entry of a menu, with the overlay at %i %%`, (percent) => {
    expect(contrast(token(theme, 'primary'), rowOn(theme, 'surface-elevated', percent))).toBeGreaterThanOrEqual(TEXT);
  });

  // The comment that a link names is marked for a moment (CommentItem): the brand fill at 10 % behind its links and mentions
  it.each(['background', 'surface'])(`gives a link ${TEXT}:1 in a marked comment on %s`, (surface) => {
    const percent = Number(/data-\[highlighted=true\]:bg-secondary\/(\d+)/.exec(commentItem)?.[1]);
    const fill: Color = { rgb: blendOn({ rgb: token(theme, 'secondary').rgb, alpha: percent / 100 }, token(theme, surface)), alpha: 1 };
    expect(contrast(token(theme, 'secondary-text'), fill)).toBeGreaterThanOrEqual(TEXT);
  });

  // The label of something new and the count (Badge, CountBadge): white words on the magenta
  it(`gives the words of a new thing ${TEXT}:1 on their fill`, () => {
    expect(contrast({ rgb: [255, 255, 255], alpha: 1 }, token(theme, 'secondary'))).toBeGreaterThanOrEqual(TEXT);
  });

  // The bars of the plan and of the storage (#1602), on a card: each part against the empty rest of its bar
  it.each([
    ['PlanLimits', ['primary', 'warning']],
    ['StorageMeter', ['tag-purple', 'tag-orange', 'tag-gray', 'tag-green']],
  ])(`gives each color of the bar of %s ${GRAPHIC}:1 on its place`, (file, names) => {
    const source = readFileSync(`${import.meta.dirname}/Components/Communities/${file}.tsx`, 'utf8');
    const percent = Number(/-bar[^>]*?overflow-hidden rounded-full bg-overlay\/(\d+)/.exec(source)?.[1]);
    names.forEach((name) => {
      expect(source).toContain(`bg-${name}`);
      expect(contrast(token(theme, name), rowOn(theme, 'surface', percent)), name).toBeGreaterThanOrEqual(GRAPHIC);
    });
  });

  // The fill of the new content dot (NewDot, #1579), a graphical object: on every surface, and on a row of the navigation
  // under the pointer (the overlay at 10 %) or current (15 %)
  it.each(ALL_SURFACES)(`gives the fill of the new content dot ${GRAPHIC}:1 on %s and on its rows`, (surface) => {
    const fill = token(theme, NEW_DOT_FILL_TOKEN);
    [0, 10, 15].forEach((percent) =>
      expect(contrast(fill, rowOn(theme, surface, percent)), `${surface} with the overlay at ${percent} %`).toBeGreaterThanOrEqual(GRAPHIC),
    );
  });

  it(`gives the gradient word of the home headline ${LARGE_TEXT}:1 on the background at each stop`, () => {
    const stops = gradientStops(theme);
    expect(stops).toHaveLength(3);
    stops.forEach((stop) => expect(contrast(stop, token(theme, 'background'))).toBeGreaterThanOrEqual(LARGE_TEXT));
  });
});
