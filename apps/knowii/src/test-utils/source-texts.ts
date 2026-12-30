import ts from 'typescript';

export interface SourceText {
  line: number;
  text: string;
}

/**
 * Every text of a source file: the strings and the templates, and the words between two tags. Not the name of a module, of a type or of
 * a property
 */
export function textsOf(source: string): SourceText[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const texts: SourceText[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node) || ts.isLiteralTypeNode(node)) {
      return;
    }
    const isText =
      ts.isStringLiteral(node) ||
      ts.isNoSubstitutionTemplateLiteral(node) ||
      ts.isTemplateHead(node) ||
      ts.isTemplateMiddle(node) ||
      ts.isTemplateTail(node) ||
      ts.isJsxText(node);
    if (isText && node.text.trim() !== '') {
      const text = node.text.replace(/\s+/g, ' ').trim();
      texts.push({ line: file.getLineAndCharacterOfPosition(node.getStart()).line + 1, text });
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return texts;
}

/**
 * The values of the attributes of a source file that `wanted` takes, by the name of the tag and of the attribute, in their order: a
 * text without its quotes, a template without its marks, another value as the code writes it
 */
export function attributesOf(source: string, wanted: (tag: string, name: string) => boolean): string[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const values: string[] = [];
  const visit = (node: ts.Node): void => {
    if (ts.isJsxAttribute(node) && node.initializer && wanted(node.parent.parent.tagName.getText(), node.name.getText())) {
      const value = ts.isJsxExpression(node.initializer) ? node.initializer.expression : node.initializer;
      if (value) {
        values.push(ts.isStringLiteral(value) ? value.text : value.getText().replace(/^`([^]*)`$/, '$1'));
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return values;
}
