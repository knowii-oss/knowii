import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import { classTextsOf, linesOf } from './test-utils/source-texts';

/**
 * The levels of the page (#1602). What stands on the page is a `surface`. What floats over it without a dark layer behind it is
 * `surface-elevated`, with a border and a shadow: a menu, a list of choices, the bell, a message, a bar that stays in view while
 * the page scrolls. Under the pointer, a layer of the overlay comes over the color of the thing, never another level.
 */
const sources = import.meta.glob<string>(['./**/*.{ts,tsx}', '!./**/*.{spec,stories}.{ts,tsx}', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

type Classes = readonly string[];

// A class for an element under the pointer, with the focus or pressed. A width (`md:`) is not a state
const STATE = /(^|:)(hover|focus|focus-within|focus-visible|active|(group|peer)-(hover|focus)(\/\w+)?):/;
const LEVEL = /(?:^|:)bg-(surface-elevated|surface|well|background)(?:\/\S+)?$/;

const has = (classes: Classes, wanted: RegExp) => classes.some((one) => wanted.test(one));
const levelOf = (one: string) => LEVEL.exec(one)?.[1];
const atRest = (classes: Classes) => classes.filter((one) => !STATE.test(one));
const inState = (classes: Classes) => classes.filter((one) => STATE.test(one));
const isRaised = (classes: Classes) => atRest(classes).some((one) => levelOf(one) === 'surface-elevated');
const staysInView = (classes: Classes) => has(classes, /(^|:)sticky$/) || (has(classes, /(^|:)fixed$/) && !classes.includes('inset-0'));

interface Rule {
  says: string;
  /**
   * The classes of one element break the rule. All the branches of one `cn()` count together: for two modes, take two elements
   */
  isBroken: (classes: Classes) => boolean;
  /**
   * The files where one element does, and why
   */
  except: Readonly<Record<string, string>>;
}

const RULES: Record<string, Rule> = {
  raised: {
    says: 'A raised surface has a border (`border`) and a shadow (`shadow-lg` or more, `shadow-up` for a bar at the bottom)',
    isBroken: (classes) =>
      isRaised(classes) && !(has(classes, /(^|:)border(-[xytrblse])?(-2)?$/) && has(classes, /(^|:)shadow-(lg|xl|2xl|up)$/)),
    except: { './Components/Emoji/EmojiPicker.tsx': 'the title of a section, inside the raised panel: the emoji scroll under it' },
  },
  state: {
    says: 'Nothing changes its level under the pointer or with the focus: a row takes `hover:bg-overlay/5`, a card `hover-layer`',
    isBroken: (classes) => {
      const levels = atRest(classes).map(levelOf);
      return inState(classes).some((one) => levelOf(one) !== undefined && !levels.includes(levelOf(one)));
    },
    except: {},
  },
  layer: {
    // `hover:bg-overlay/5` takes the place of `bg-surface`: in the dark theme, the card gets darker than it was
    says: 'A thing with its own color takes `hover-layer` under the pointer, not the overlay as its color',
    isBroken: (classes) => atRest(classes).some((one) => levelOf(one)) && has(inState(classes), /:bg-(overlay|white|black|primary)\//),
    except: {},
  },
  shadow: {
    says: 'A deep shadow (`shadow-lg` or more) is for a raised surface: `bg-surface-elevated`',
    isBroken: (classes) => has(classes, /(^|:)shadow-(lg|xl|2xl|up)$/) && !isRaised(classes),
    except: {
      './Components/ui/Card.tsx': 'a card under the pointer: it lifts a little',
      './Components/ui/Dialog.tsx': 'a dark layer is behind it: a dialog is a card',
      './Components/ui/Drawer.tsx': 'a dark layer is behind it: a drawer is a card',
      './Components/Video/FilmPlayer.tsx': 'the controls over a film: the picture behind them has any color',
    },
  },
  bar: {
    says: 'A bar that stays in view while the page scrolls is raised: `bg-surface-elevated`, a border and a shadow',
    isBroken: (classes) => staysInView(classes) && has(classes, /(^|:)bg-/) && !isRaised(classes),
    except: {
      './Components/ui/Dialog.tsx': 'the actions of a dialog, on the color of the dialog',
      './Components/Programs/StepPicker.tsx': 'the title of a section in a list of a dialog, on the color of the dialog',
      './Components/Programs/ProgramCheck.tsx': 'a column beside the program: nothing goes under it',
      './Components/Rooms/Door.tsx': 'the button of the door on a phone: it has the color of the page, over the whole width',
      './Components/Rooms/Room.tsx':
        'the bar of the room, as at the door: something goes under it only when the room is taller than the window',
    },
  },
  bottom: {
    // The other shadows fall down, out of the window: at the edge where the page goes under the bar, nothing shows
    says: 'A raised bar at the bottom of the window has the shadow that goes up: `shadow-up`',
    isBroken: (classes) => isRaised(classes) && staysInView(classes) && has(classes, /(^|:)bottom-0$/) && !classes.includes('shadow-up'),
    except: {},
  },
  floats: {
    says:
      'What floats over the page (`z-30` or more) is raised: `bg-surface-elevated`, a border and a shadow. ' +
      'A cover over one part of the page is not: give it a lower `z-`, or a row in `except` with its reason',
    // A view that fills the window hides the page: it is a page itself
    isBroken: (classes) =>
      has(classes, /(^|:)z-([3-9]\d|\d{3,})$/) &&
      atRest(classes).some((one) => levelOf(one)) &&
      !isRaised(classes) &&
      !(classes.includes('fixed') && classes.includes('inset-0')),
    except: {},
  },
  active: {
    // The fill is 1.22:1 in the light theme and 1.30:1 in the dark one. WCAG 1.4.11 asks 3:1 for a state
    says: 'The active entry of a list has an outline, not only a fill: `activeEntryClasses`',
    isBroken: (classes) => has(classes, /^data-(\[?focus\]?|\[?active\]?):bg-/) && !has(classes, /^data-focus:outline-2$/),
    except: { './Components/ui/NavItem.tsx': 'a stronger fill for the open page: in a menu, `dropdownMenuItemClasses` gives the outline' },
  },
};

// Read one time: it takes some seconds
const elements = Object.entries(sources).flatMap(([path, source]) =>
  classTextsOf(source).map(({ line, text }) => ({ path, line, classes: text.split(' ') })),
);

/** `path:line` of each node that `isWanted` takes, in the files that `inFiles` finds */
const placesOf = (inFiles: RegExp, isWanted: (node: ts.Node) => boolean) =>
  Object.entries(sources)
    .filter(([, source]) => inFiles.test(source))
    .flatMap(([path, source]) => linesOf(source, isWanted).map((line) => `${path}:${line}`));

const isInside = (node: ts.Node, tag: string): boolean =>
  (ts.isJsxElement(node) && node.openingElement.tagName.getText() === tag) || (node.parent !== undefined && isInside(node.parent, tag));

describe('the levels of the page', () => {
  it('reads the class texts of the application', () => {
    expect(elements.filter(({ classes }) => isRaised(classes)).length).toBeGreaterThan(10);
  });

  it.each(Object.entries(RULES))('holds the rule "%s"', (_, { says, isBroken, except }) => {
    const broken = elements.filter(({ classes }) => isBroken(classes));
    expect(
      broken.filter(({ path }) => !(path in except)).map(({ path, line }) => `${path}:${line}`),
      says,
    ).toEqual([]);
    // An exception that nobody needs any more goes: one element for each row
    expect(broken.filter(({ path }) => path in except).map(({ path }) => path)).toEqual(Object.keys(except).sort());
  });

  // Right looks that a rule would be wrong to refuse
  it.each([
    ['a search that fills a phone, and is raised from md', 'bg-surface md:border md:bg-surface-elevated md:shadow-xl'],
    ['a raised bar that lets a little of the page through', 'sticky top-0 border bg-surface-elevated/95 shadow-lg'],
    ['a bar of a card that keeps its color', 'bg-surface hover:bg-surface'],
    ['a dark layer over the whole page', 'fixed inset-0 z-50 bg-black/60'],
    ['a view that fills the window', 'fixed inset-0 z-50 bg-background text-primary'],
  ])('lets %s pass', (_, text) => {
    const refusedBy = Object.entries(RULES).filter(([, { isBroken }]) => isBroken(text.split(' ')));
    expect(refusedBy.map(([name]) => name)).toEqual([]);
  });

  it('gives each entry of a list of choices the look of the active entry', () => {
    const isOption = (node: ts.Node): node is ts.JsxOpeningLikeElement =>
      ts.isJsxOpeningLikeElement(node) &&
      (/^(Headless)?(Listbox|Combobox)Option$/.test(node.tagName.getText()) || /\brole="option"/.test(node.attributes.getText()));
    const files = /(Listbox|Combobox)Option\b|role="option"/;
    expect(placesOf(files, isOption).length).toBeGreaterThan(4);

    const without = placesOf(files, (node) => {
      const look = isOption(node) ? node.attributes.getText() : '';
      return isOption(node) && (!/\bactiveEntryClasses\b|\boutline-2\b/.test(look) || /outline-none/.test(look));
    });
    expect(without, 'An entry of a list has `activeEntryClasses`, so that a person sees which one Enter takes').toEqual([]);
  });

  it('gives the icon of an entry of a menu that removes something the danger color, and its word the text color', () => {
    // On the active entry, the danger color is too weak for a text: 3.69 in the dark theme, and a text needs 4.5
    const isIcon = (node: ts.Node, name: RegExp) => ts.isJsxOpeningLikeElement(node) && name.test(node.tagName.getText());
    const isRed = (node: ts.Node) => /text-danger-text/.test(node.getText());
    const isOfMenu = (node: ts.Node, name: RegExp) => isIcon(node, name) && isInside(node, 'DropdownMenuItem');

    expect(placesOf(/DropdownMenuItem/, (node) => isOfMenu(node, /^Fa(Trash|UserMinus)$/)).length).toBeGreaterThan(2);
    const grey = placesOf(/DropdownMenuItem/, (node) => isOfMenu(node, /^Fa(Trash|UserMinus)$/) && !isRed(node));
    expect(grey, 'The icon of "Delete" is red: `text-danger-text`').toEqual([]);

    const redWords = placesOf(/DropdownMenuItem|dropdownMenuItemClasses/, (node) => {
      // The classes of an entry in a constant: `const item = cn(dropdownMenuItemClasses, …)`
      const isEntryClasses =
        ts.isCallExpression(node) && node.expression.getText() === 'cn' && /dropdownMenuItemClasses/.test(node.getText());
      const isWord = ts.isJsxAttribute(node) && !isIcon(node.parent.parent, /^Fa[A-Z]/) && isInside(node, 'DropdownMenuItem');
      return (isEntryClasses || isWord) && /text-danger-text/.test(node.getText());
    });
    expect(redWords, 'The word of an entry of a menu has the text color, only its icon is red').toEqual([]);
  });
});
