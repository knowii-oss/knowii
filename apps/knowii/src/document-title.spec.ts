import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { HOME_TITLE } from '@/Components/Home/home-texts';
import { documentTitle } from './document-title';

describe('The title of the tab (#1580)', () => {
  it('has the name of the page, then the name of the site', () => {
    expect(documentTitle('Your programs', 'Knowii')).toBe('Your programs - Knowii');
  });

  it('is the name of the site alone on the home page of the site', () => {
    expect(documentTitle(HOME_TITLE, 'Knowii')).toBe('Knowii');
  });

  it('is the one of the application', () => {
    expect(readFileSync(`${import.meta.dirname}/main.tsx`, 'utf8')).toContain('title: (title) => documentTitle(title, appName),');
  });
});
