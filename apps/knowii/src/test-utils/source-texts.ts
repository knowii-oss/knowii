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
    // `{ 'Home': 1 }`: a name of the code, not a text of a screen
    const isKey = ts.isPropertyAssignment(node.parent ?? node) && (node.parent as ts.PropertyAssignment).name === node;
    if (isText && !isKey && node.text.trim() !== '') {
      const text = node.text.replace(/\s+/g, ' ').trim();
      texts.push({ line: file.getLineAndCharacterOfPosition(node.getStart()).line + 1, text });
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return texts;
}

/**
 * The class texts of a source file: what one element gets, as one text. All the strings of one class attribute (`className`,
 * `triggerClassName`) together, also those of a `cn()` over several lines, of its conditions, and of a constant of the file that it
 * names; the same for a `cn()` outside an attribute; and each other string alone. The strings of an element inside another one are
 * not mixed
 */
export function classTextsOf(source: string): SourceText[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const texts: SourceText[] = [];
  const add = (node: ts.Node, text: string) => {
    if (text.trim() !== '') {
      texts.push({ line: file.getLineAndCharacterOfPosition(node.getStart()).line + 1, text: text.replace(/\s+/g, ' ').trim() });
    }
  };
  const stringOf = (node: ts.Node): string | undefined =>
    ts.isStringLiteral(node) ||
    ts.isNoSubstitutionTemplateLiteral(node) ||
    ts.isTemplateHead(node) ||
    ts.isTemplateMiddleOrTemplateTail(node)
      ? node.text
      : undefined;
  const isCn = (node: ts.Node) => ts.isCallExpression(node) && node.expression.getText() === 'cn';
  // `const row = 'flex gap-2'` and `const item = cn(…)`: a part of each element that names it, and alone when none does
  const constants = new Map<string, ts.Expression>();
  for (const { name, initializer } of file.statements.filter(ts.isVariableStatement).flatMap((one) => one.declarationList.declarations)) {
    if (ts.isIdentifier(name) && initializer && (stringOf(initializer) !== undefined || isCn(initializer))) {
      constants.set(name.text, initializer);
    }
  }
  const used = new Set<string>();
  const allIn = (node: ts.Node): string[] => {
    const constant = ts.isIdentifier(node) ? constants.get(node.text) : undefined;
    if (constant) {
      used.add(node.getText());
      return allIn(constant);
    }
    const own = stringOf(node);
    const inside: string[] = own === undefined ? [] : [own];
    ts.forEachChild(node, (child) => {
      inside.push(...allIn(child));
    });
    return inside;
  };
  const visit = (node: ts.Node): void => {
    if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node) || ts.isLiteralTypeNode(node)) {
      return;
    }
    if (isCn(node) || (ts.isJsxAttribute(node) && /class(Name)?$/i.test(node.name.getText()))) {
      add(node, allIn(node).join(' '));
      return;
    }
    if (ts.isVariableDeclaration(node) && node.initializer && constants.get(node.name.getText()) === node.initializer) {
      return;
    }
    add(node, stringOf(node) ?? '');
    ts.forEachChild(node, visit);
  };
  visit(file);
  constants.forEach((value, name) => {
    if (!used.has(name)) {
      add(value, allIn(value).join(' '));
    }
  });
  return texts.sort((one, other) => one.line - other.line);
}

/**
 * The lines of a source file with a node that `isWanted` takes, for a rule on the code itself. A comment is not a node
 */
export function linesOf(source: string, isWanted: (node: ts.Node) => boolean): number[] {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const lines: number[] = [];
  const visit = (node: ts.Node): void => {
    if (isWanted(node)) {
      lines.push(file.getLineAndCharacterOfPosition(node.getStart()).line + 1);
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return lines;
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

/**
 * The links of a source file to one of `routes` (names of constants), in their order: the constant in the call of `route()`, and what
 * stands between the two tags as the code writes it
 */
export function linksOf(source: string, routes: readonly string[]): Array<{ route: string; said: string }> {
  const file = ts.createSourceFile('source.tsx', source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
  const links: Array<{ route: string; said: string }> = [];
  const visit = (node: ts.Node): void => {
    if (ts.isJsxElement(node)) {
      const href = node.openingElement.attributes.properties.find((one) => ts.isJsxAttribute(one) && one.name.getText() === 'href');
      const route = /\broute\((\w+)/.exec(href?.getText() ?? '')?.[1];
      if (route !== undefined && routes.includes(route)) {
        const said = node.children.map((child) => child.getText()).join('');
        links.push({ route, said: said.replace(/\s+/g, ' ').trim() });
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  return links;
}
