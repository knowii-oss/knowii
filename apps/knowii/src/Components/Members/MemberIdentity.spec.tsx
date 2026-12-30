import { render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Author } from '@knowii/common';
import { MemberIdentity } from './MemberIdentity';

const ada: Author = { cuid: 'u1', name: 'Ada Lind', username: 'ada', avatar_url: 'https://example.com/ada.webp', can_open: true };

const identity = () => document.querySelector('[data-slot="member-identity"]') as HTMLElement;

beforeEach(() => {
  vi.stubGlobal('route', (name: string, params: Record<string, string>) => `/${name}/${params['communitySlug']}/${params['username']}`);
});

afterEach(() => vi.unstubAllGlobals());

describe('MemberIdentity', () => {
  it('shows the avatar, the name, then the facts', () => {
    render(
      <MemberIdentity author={ada} communitySlug="garden">
        2 days ago
        {false}
        <span>edited</span>
      </MemberIdentity>,
    );
    expect(identity()).toHaveTextContent(/^Ada Lind2 days ago · edited$/);
    const picture = identity().querySelector('img') as HTMLElement;
    expect(picture.compareDocumentPosition(screen.getByText('Ada Lind')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('has one link, to the member page, with the name of the person one time as its name', () => {
    render(<MemberIdentity author={ada} communitySlug="garden" />);
    const links = screen.getAllByRole('link');
    expect(links).toHaveLength(1);
    expect(links[0]).toHaveAccessibleName('Ada Lind');
    expect(links[0]).toHaveAttribute('href', '/members.show/garden/ada');
    // The picture is no second name
    expect(screen.queryByRole('img')).toBeNull();
  });

  it('underlines the link on hover and on focus', () => {
    render(<MemberIdentity author={ada} communitySlug="garden" />);
    expect(screen.getByRole('link')).toHaveClass('hover:underline', 'focus-visible:underline');
  });

  // jsdom has no layout: the classes are what a test can see. The link covers the avatar, and the whole block on a phone (44 px)
  it('makes the avatar a part of the link, and the block a target of 44 px on a phone, no wider than its content', () => {
    render(<MemberIdentity author={ada} communitySlug="garden" />);
    expect(identity()).toHaveClass('relative', 'w-fit', 'max-w-full', 'max-md:py-1');
    expect(screen.getByRole('link')).toHaveClass(
      'before:absolute',
      'before:-inset-y-0.5',
      'before:start-0',
      'before:w-full',
      'before:content-[""]',
      'md:before:inset-y-0',
      'md:before:w-10',
    );
  });

  it('gives the name its own direction, and keeps the one of the page on the link: its start is the side of the avatar', () => {
    render(<MemberIdentity author={{ ...ada, name: 'ليلى حداد' }} communitySlug="garden" />);
    expect(screen.getByText('ليلى حداد')).toHaveAttribute('dir', 'auto');
    expect(screen.getByRole('link', { name: 'ليلى حداد' })).not.toHaveAttribute('dir');
  });

  it.each([
    ['left the community', false],
    ['is not known to the reader as a member', undefined],
  ])('shows the name as text when the author %s', (_case, canOpen) => {
    render(<MemberIdentity author={{ ...ada, can_open: canOpen }} communitySlug="garden" />);
    expect(screen.queryByRole('link')).toBeNull();
    expect(screen.getByText('Ada Lind')).toBeInTheDocument();
  });

  it('says "Deleted member" for a deleted account, without a link', () => {
    render(<MemberIdentity author={null} communitySlug="garden" />);
    expect(screen.queryByRole('link')).toBeNull();
    expect(identity()).toHaveTextContent('?Deleted member');
    // The disc of each person without a picture: the words say what happened, not another grey (#1602)
    expect(screen.getByText('?')).toHaveClass('bg-avatar', 'text-avatar-text');
  });
});
