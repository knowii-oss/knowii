import { createRef } from 'react';
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { PageHeading } from './PageHeading';

describe('PageHeading (#1598)', () => {
  it('is the h1 of the page, on the screen, in the one style', () => {
    render(<PageHeading>Settings</PageHeading>);

    const title = screen.getByRole('heading', { level: 1, name: 'Settings' });
    expect(title).toHaveClass('text-2xl', 'leading-7', 'sm:text-3xl', 'font-extrabold', 'tracking-tight', 'wrap-anywhere');
  });

  it('is one small line under md on a page that fills a phone, and the title of every page from md', () => {
    render(<PageHeading dense>Messages</PageHeading>);

    const title = screen.getByRole('heading', { level: 1 });
    expect(title).toHaveClass('text-base', 'leading-5', 'md:text-3xl');
    expect(title).not.toHaveClass('text-2xl');
  });

  it('takes the focus, the direction and the classes that a page gives', () => {
    const ref = createRef<HTMLHeadingElement>();
    render(
      <PageHeading ref={ref} id="title" dir="auto" tabIndex={-1} className="mb-6">
        A name
      </PageHeading>,
    );

    ref.current?.focus();

    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    expect(ref.current).toHaveAttribute('id', 'title');
    expect(ref.current).toHaveAttribute('dir', 'auto');
    expect(ref.current).toHaveClass('mb-6', 'text-2xl');
  });
});
