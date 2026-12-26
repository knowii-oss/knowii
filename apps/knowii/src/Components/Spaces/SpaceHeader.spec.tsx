import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type { Community, Space } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { SpaceHeader } from './SpaceHeader';

vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@/Components/Communities/JoinCommunity', () => ({ JoinCommunity: () => null }));

const community = { cuid: 'c1', name: 'Tests', slug: 'tests', is_member: false } as Community;
const space = { cuid: 's1', name: 'General', slug: 'general', type: 'chat', visibility: 'members', posting_policy: 'members' } as Space;

function title(folds: boolean) {
  render(
    <AppDataProvider>
      <SpaceHeader community={community} space={space} folds={folds} />
    </AppDataProvider>,
  );
  return screen.getByRole('heading', { level: 1, name: /General/ });
}

describe('the title of a space', () => {
  // jsdom has no layout: the classes are what a test can see
  it('is one small line on the phone for a chat, which fills the screen (#1879)', () => {
    expect(title(true)).toHaveClass('text-base', 'leading-5', 'md:text-3xl');
  });

  it('has the size of every page for the other spaces (#1598)', () => {
    expect(title(false)).toHaveClass('text-2xl', 'sm:text-3xl');
  });
});
