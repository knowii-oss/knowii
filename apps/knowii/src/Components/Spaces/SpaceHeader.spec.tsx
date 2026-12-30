import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, Space } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { SpaceHeader } from './SpaceHeader';

vi.mock('@/Components/Footer', () => ({ default: () => <p>The legal links</p> }));
vi.mock('@/Components/Communities/JoinCommunity', () => ({
  JoinCommunity: (props: { community: Community }) => <p>{props.community.is_full ? 'No free place' : 'The way to join'}</p>,
}));
vi.mock('@/Components/Notifications/SpaceLevelControl', () => ({ SpaceLevelControl: () => <p>The notifications</p> }));

const community = { cuid: 'c1', name: 'Tests', slug: 'tests', is_member: false } as Community;
const space = { cuid: 's1', name: 'General', slug: 'general', type: 'chat', visibility: 'members', posting_policy: 'members' } as Space;

function title(folds: boolean | 'low') {
  const { unmount } = render(
    <AppDataProvider>
      <SpaceHeader community={community} space={space} folds={folds} />
    </AppDataProvider>,
  );
  return { unmount, heading: screen.getByRole('heading', { level: 1, name: /General/ }) };
}

describe('the title of a space', () => {
  // jsdom has no layout: the classes are what a test can see
  it('is one small line on the phone for a chat, which fills the screen (#1879)', () => {
    expect(title(true).heading).toHaveClass('text-base', 'leading-5', 'md:text-3xl');
  });

  it('has the size of every page for the other spaces (#1598)', () => {
    expect(title(false).heading).toHaveClass('text-2xl', 'sm:text-3xl');
  });
});

describe('the fold of the header of a chat', () => {
  const LOW = 'low-chat:hidden';
  const parts = () => {
    const button = screen.getByRole('button', { name: 'About this space' });
    return { button, details: document.getElementById(button.getAttribute('aria-controls') ?? '') as HTMLElement };
  };

  it('is for a phone only without a program', () => {
    title(true);
    expect(parts().button).toHaveClass('md:hidden');
    expect(parts().details).toHaveClass('max-md:hidden');
    expect(parts().details).not.toHaveClass(LOW);
  });

  it('is for a chat with little room under the bar of a program, and the button is there with it (#1865)', async () => {
    title('low');
    const { button, details } = parts();
    expect(button).toHaveClass('md:hidden', 'low-chat:inline-flex');
    expect(details).toHaveClass('max-md:hidden', LOW);
    expect(button.closest('header')).toHaveClass('low-chat:mb-2', 'low-chat:pb-1');
    await userEvent.click(button);
    expect(details).not.toHaveClass('max-md:hidden');
    expect(details).not.toHaveClass(LOW);
  });

  it('cuts a long name there only, until the person opens the header', async () => {
    const name = () => screen.getByText('General');
    const { unmount } = title(true);
    expect(name().className).not.toContain('line-clamp');
    unmount();
    title('low');
    expect(name()).toHaveClass('low-chat:line-clamp-2', 'md:low-chat:line-clamp-1');
    await userEvent.click(parts().button);
    expect(name().className).not.toContain('line-clamp');
  });

  it.each([true, 'low'] as const)('keeps everything behind its button, and never folds the way to join (%s)', async (folds) => {
    render(
      <AppDataProvider>
        <SpaceHeader
          community={{ ...community, is_member: true } as Community}
          space={{ ...space, description: 'Say hello here' }}
          folds={folds}
        />
      </AppDataProvider>,
    );
    const button = screen.getByRole('button', { name: 'About this space' });
    const controlled = (button.getAttribute('aria-controls') ?? '').split(' ').map((id) => document.getElementById(id));
    expect(controlled[0]).toHaveTextContent('Say hello here');
    expect(controlled[1]).toHaveTextContent('The notifications');
    expect(screen.getByText('The way to join').closest('[class*="hidden"]')).toBeNull();
    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-expanded', 'true');
    // A phone has no footer under a chat
    expect(controlled[1]).toHaveTextContent('The legal links');
  });
});

it('gives the way to join whether the community has a free place (#1910)', () => {
  render(
    <AppDataProvider>
      <SpaceHeader community={{ ...community, join_policy: 'open', is_full: true }} space={space} folds={false} />
    </AppDataProvider>,
  );
  expect(screen.getByText('No free place')).toBeInTheDocument();
});

describe('who reads a space', () => {
  const renderIn = (visibility: Community['visibility'], reads: Space['visibility'], posts: Space['posting_policy'] = 'members') =>
    render(
      <AppDataProvider>
        <SpaceHeader community={{ ...community, visibility }} space={{ ...space, visibility: reads, posting_policy: posts }} />
      </AppDataProvider>,
    );

  it('is only you in a personal community: it has no other member (#1575)', () => {
    renderIn('personal', 'members');
    expect(screen.getByText('Only you')).toBeInTheDocument();
    expect(screen.queryByText('Members only')).toBeNull();
  });

  it('says who posts in a shared community only', () => {
    const words = 'Only the team can post (owner, admins, moderators)';
    const { container, unmount } = renderIn('private', 'members', 'moderators');
    expect(screen.getByText(words)).toBeInTheDocument();
    // Three facts on one line, without a box
    const line = container.querySelector('[data-slot="meta-line"]');
    expect(line).toHaveTextContent(`Members only · ${words}`);
    expect(line?.querySelector('[class*="border"]')).toBeNull();
    unmount();

    renderIn('personal', 'members', 'moderators');
    expect(screen.queryByText(words)).toBeNull();
  });

  it.each([
    ['members', 'Members only'],
    ['groups', 'Access groups only'],
    ['public', 'Public'],
  ] as const)('names the readers of a space for %s in a shared community', (reads, words) => {
    renderIn('private', reads);
    expect(screen.getByText(words)).toBeInTheDocument();
  });
});
