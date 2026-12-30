import { describe, expect, it } from 'vitest';
import { attributesOf, classTextsOf } from './test-utils/source-texts';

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

const RAISED = 'bg-surface-elevated';
const has = (classes: readonly string[], wanted: RegExp) => classes.some((one) => wanted.test(one));

interface Rule {
  says: string;
  /**
   * The classes of one element break the rule
   */
  isBroken: (classes: readonly string[]) => boolean;
  /**
   * The files where one element does, and why
   */
  except: Readonly<Record<string, string>>;
}

const RULES: Record<string, Rule> = {
  raised: {
    says: 'a raised surface has a border and a shadow',
    isBroken: (classes) => classes.includes(RAISED) && !(has(classes, /^border(-[xytrbl])?(-2)?$/) && has(classes, /^shadow-(lg|xl|2xl)$/)),
    except: { './Components/Emoji/EmojiPicker.tsx': 'the title of a section, inside the raised panel: the emoji scroll under it' },
  },
  hover: {
    says: 'nothing changes its level under the pointer or with the focus',
    isBroken: (classes) => has(classes, new RegExp(`:${RAISED}$`)),
    except: {},
  },
  shadow: {
    says: 'a deep shadow is for a raised surface',
    isBroken: (classes) => has(classes, /(^|:)shadow-(lg|xl|2xl)$/) && !classes.includes(RAISED),
    except: {
      './Components/ui/Card.tsx': 'a card under the pointer: it lifts a little',
      './Components/ui/Dialog.tsx': 'a dark layer is behind it: a dialog is a card',
      './Components/ui/Drawer.tsx': 'a dark layer is behind it: a drawer is a card',
      './Components/Video/FilmPlayer.tsx': 'the controls over a film: the picture behind them has any color',
    },
  },
  layer: {
    // `hover:bg-overlay/5` takes the place of `bg-surface`: in the dark theme, the card gets darker than it was
    says: 'a card with its own color takes `hover-layer` under the pointer, not the overlay as its color',
    isBroken: (classes) => has(classes, /^bg-(surface|well|background)(-elevated)?$/) && has(classes, /^(group-)?hover:bg-overlay\//),
    except: {},
  },
  bar: {
    says: 'a bar that stays in view while the page scrolls is raised',
    isBroken: (classes) => has(classes, /(^|:)sticky$/) && has(classes, /(^|:)bg-/) && !classes.includes(RAISED),
    except: {
      './Components/ui/Dialog.tsx': 'the actions of a dialog, on the color of the dialog',
      './Components/Programs/StepPicker.tsx': 'the title of a section in a list of a dialog, on the color of the dialog',
      './Components/Programs/ProgramCheck.tsx': 'a column beside the program: nothing goes under it',
      './Components/Rooms/Door.tsx': 'the button of the door on a phone: it has the color of the page, over the whole width',
    },
  },
  active: {
    // The fill is 1.22:1 in the light theme and 1.30:1 in the dark one. WCAG 1.4.11 asks 3:1 for a state
    says: 'the active entry of a list has an outline, not only a fill (`activeEntryClasses`)',
    isBroken: (classes) => has(classes, /^data-focus:bg-overlay\//) && !has(classes, /^data-focus:outline-2$/),
    except: { './Components/ui/NavItem.tsx': 'a stronger fill for the open page: in a menu, `dropdownMenuItemClasses` gives the outline' },
  },
};

const elements = Object.entries(sources).flatMap(([path, source]) =>
  classTextsOf(source).map(({ line, text }) => ({ path, line, classes: text.split(' ') })),
);

describe('the levels of the page', () => {
  it('reads the class texts of the application', () => {
    expect(elements.filter(({ classes }) => classes.includes(RAISED)).length).toBeGreaterThan(10);
  });

  it.each(Object.values(RULES))('holds: $says', ({ isBroken, except }) => {
    const broken = elements.filter(({ classes }) => isBroken(classes));
    expect(broken.filter(({ path }) => !(path in except)).map(({ path, line }) => `${path}:${line}`)).toEqual([]);
    // An exception that nobody needs any more goes: one element for each row
    expect(broken.filter(({ path }) => path in except).map(({ path }) => path)).toEqual(Object.keys(except).sort());
  });

  it('gives each list of choices the one look of its active entry', () => {
    const OPTION = /^(Headless)?(Listbox|Combobox)Option$/;
    const options = Object.entries(sources).flatMap(([path, source]) =>
      // An option without a `className` has an empty look: the tags are counted, not the attributes
      Array.from(source.matchAll(/<(?:Headless)?(?:Listbox|Combobox)Option\b(?!s)/g), (_, index) => ({
        path,
        look: attributesOf(source, (tag, name) => OPTION.test(tag) && name === 'className')[index] ?? '',
      })),
    );
    expect(options.length).toBeGreaterThan(3);
    expect(options.filter(({ look }) => !look.includes('activeEntryClasses')).map(({ path }) => path)).toEqual([]);
  });

  it('gives an entry of a menu that removes something a red icon, and its word the text color', () => {
    // On the active entry, the danger color is too weak for a text: 3.69 in the dark theme, and a text needs 4.5
    const entries = Object.entries(sources).flatMap(([path, source]) =>
      Array.from(source.matchAll(/<DropdownMenuItem\b[^]*?<\/DropdownMenuItem>/g), ([entry]) => ({ path, entry })),
    );
    const icons = entries.flatMap(({ path, entry }) =>
      (entry.match(/<Fa(Trash|UserMinus)\b[^>]*>/g) ?? []).map((icon) => ({ path, icon })),
    );
    expect(icons.length).toBeGreaterThan(2);
    expect(icons.filter(({ icon }) => !icon.includes('text-danger-text')).map(({ path }) => path)).toEqual([]);

    const redWords = entries.filter(({ entry }) => entry.replace(/<Fa\w+\b[^>]*>/g, '').includes('text-danger-text'));
    expect(redWords.map(({ path }) => path)).toEqual([]);
    const redClasses = Object.entries(sources).filter(([, source]) => /dropdownMenuItemClasses,[^)]*text-danger-text/.test(source));
    expect(redClasses.map(([path]) => path)).toEqual([]);
  });
});
