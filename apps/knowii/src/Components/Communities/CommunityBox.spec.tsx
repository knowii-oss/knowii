import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community } from '@knowii/common';
import CommunityBox, { NewCommunityBox } from './CommunityBox';

vi.mock('@inertiajs/react', () => ({
  Link: ({
    children,
    href,
    preserveState: _preserveState,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveState?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

const community = (values: Partial<Community> = {}): Community =>
  ({ cuid: 'c1', name: 'Garden Club', slug: 'garden', description: 'We swap seeds.', visibility: 'public', ...values }) as Community;

const show = (values: Partial<Community> = {}, isDescribed = false) => {
  render(<CommunityBox community={community(values)} link="/communities/garden" isDescribed={isDescribed} />);
  return screen.getByRole('link');
};

/**
 * The style sheet is not loaded here: under md, `max-md:hidden` takes an element away, from md on `md:hidden` does
 */
const inRow = (text: string) => !screen.getByText(text).classList.contains('max-md:hidden');
const inCard = (text: string) => !screen.getByText(text).classList.contains('md:hidden');

describe('A community of the start page (#1580)', () => {
  it('is one link: a row of 56 px on a phone, a card of about 110 px on a wide screen, and higher when its name needs it', () => {
    const link = show();

    expect(link).toHaveAttribute('href', '/communities/garden');
    expect(within(link).getByRole('heading', { level: 3, name: 'Garden Club' })).toBeInTheDocument();
    expect(link).toHaveClass('min-h-14', 'md:min-h-27');
    expect(link.className).not.toMatch(/(^| |:)h-(?!full)/);
    expect(screen.getByText('Garden Club')).toHaveClass('line-clamp-2', 'wrap-anywhere');
    // The card clips what goes over its edge: the ring of the focus is inside
    expect(link).toHaveClass('focus-visible:outline-2', 'focus-visible:-outline-offset-2');
  });

  it('has the description and the visibility in the card, and only the name in the row', () => {
    show();

    for (const text of ['We swap seeds.', 'Public']) {
      expect(inCard(text)).toBe(true);
      expect(inRow(text)).toBe(false);
    }
    expect(screen.getByText('We swap seeds.')).toHaveClass('line-clamp-2');
    expect(screen.queryByText('Only you')).toBeNull();
    // The color of the icon is not the only sign of it: in the row the icons have one color
    expect(screen.getByRole('heading', { level: 3 }).querySelector('svg')?.parentElement).toHaveClass('max-md:[&_svg]:text-muted');
  });

  it('says in the row who sees the personal community', () => {
    show({ visibility: 'personal' });

    expect(inRow('Only you')).toBe(true);
    // The card has the word "Personal"
    expect(inCard('Only you')).toBe(false);
    // With large text it goes under the name, which keeps its room
    expect(screen.getByText('Only you').parentElement).toHaveClass('max-md:flex-wrap');
    expect(screen.getByRole('heading', { level: 3 })).toHaveClass('max-md:basis-40');
    expect(inCard('Personal')).toBe(true);
  });

  it('says in the row what the personal community is for, to a person who has no other one (#1575)', () => {
    show({ visibility: 'personal', description: '' }, true);

    expect(inRow('Only you. A place for your own notes and resources.')).toBe(true);
    // Never the same words twice
    expect(screen.queryByText('Only you')).toBeNull();
  });

  it('says it beside the description that the person wrote', () => {
    show({ visibility: 'personal', description: 'My reading notes' }, true);

    expect(inRow('My reading notes')).toBe(true);
    expect(inRow('Only you')).toBe(true);
  });

  it('leaves no empty line for a community without a description', () => {
    expect(show({ description: '' }).querySelector('p')).toBeNull();
  });
});

describe('The place of a new community', () => {
  it('is a button of the same height', async () => {
    const onClick = vi.fn();
    render(<NewCommunityBox onClick={onClick} />);

    const button = screen.getByRole('button', { name: 'New community' });
    expect(button).toHaveClass('min-h-14', 'md:min-h-27');
    await userEvent.click(button);
    expect(onClick).toHaveBeenCalledOnce();
  });
});
