import { describe, expect, it } from 'vitest';
import { classTextsOf } from './source-texts';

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

  it('says the line where the element has its class', () => {
    expect(classTextsOf("\n\nconst row = 'flex';")).toEqual([{ line: 3, text: 'flex' }]);
  });
});
