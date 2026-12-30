import { describe, expect, it } from 'vitest';
import ts from 'typescript';
import { classTextsOf, linesOf } from './source-texts';

const textsOf = (source: string) => classTextsOf(source).map(({ text }) => text);

describe('the class texts of a source file (#1602)', () => {
  it('takes all the strings of one element together, over several lines and with their conditions', () => {
    const source = `const a = (
      <p
        className={cn(
          'font-bold text-secondary-text',
          isLink ? 'underline' : \`no-\${kind}-underline\`,
          { hidden: !isShown },
        )}
      >
        <b className="text-muted">words</b>
      </p>
    );`;
    expect(textsOf(source)).toEqual(['font-bold text-secondary-text underline no- -underline', 'text-muted']);
  });

  it('takes a class of a constant, a `cn()` outside an attribute, and the class of a trigger', () => {
    const source = `
      import { x } from 'a-module';
      // a comment with bg-secondary
      const row = 'flex gap-2';
      const item = cn('p-1', wide && 'w-full');
      const LOOKS = { one: 'border' };
      const b = <Menu triggerClassName="size-11" label="More" />;
    `;
    expect(textsOf(source)).toEqual(['flex gap-2', 'p-1 w-full', 'border', 'size-11', 'More']);
  });

  it('takes a constant of the file as a part of each element that names it, and not alone', () => {
    const source = `
      const row = 'flex';
      const wide = cn(row, 'w-full');
      const a = <p className={cn(wide, 'p-1')} />;
      const b = <p className={row} />;
      const c = one.row;
    `;
    expect(textsOf(source)).toEqual(['flex w-full p-1', 'flex']);
  });

  it('says the line where the element has its class', () => {
    expect(classTextsOf("\n\nconst row = 'flex';")).toEqual([{ line: 3, text: 'flex' }]);
  });
});

describe('the lines of a source file with a node (#1602)', () => {
  it('finds the node, and not the same words in a comment', () => {
    const source = '// FaBell\nconst a = 1;\nconst b = <FaBell />;';
    expect(linesOf(source, (node) => ts.isIdentifier(node) && node.text === 'FaBell')).toEqual([3]);
  });
});
