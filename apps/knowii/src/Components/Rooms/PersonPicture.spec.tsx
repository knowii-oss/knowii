import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { ConnectedPerson, RoomConnection } from './connection';
import { PersonPicture } from './PersonPicture';

const connection = { show: vi.fn() } as unknown as RoomConnection;
const show = (size: 'normal' | 'small', weak: boolean, more: Partial<ConnectedPerson> = {}) => {
  const person = {
    cuid: 'u2',
    isMe: false,
    camera: false,
    screen: false,
    microphone: true,
    speaking: false,
    weak,
    hand: null,
    ...more,
  } as ConnectedPerson;
  render(<PersonPicture connection={connection} person={person} author={null} size={size} isPinned={false} onPin={null} />);
  return screen.getByRole('listitem').textContent;
};

describe('the picture of a person with a weak connection', () => {
  it('says so in words', () => {
    expect(show('normal', true)).toBe('?Somebody new, weak connectionweak connection');
  });

  it('has a mark beside the sign when it is small', () => {
    expect(show('small', true)).toBe('?!Somebody, weak connection');
  });

  it('has neither with a good connection', () => {
    expect(show('small', false)).toBe('?Somebody');
  });
});

describe('a picture that stopped (#1934)', () => {
  it('is the avatar and the name, as for a person whose camera is off', () => {
    expect(show('normal', false, { camera: true, stopped: true })).toBe('?Somebody new, picture stopped');
    expect(document.querySelector('video')).toHaveClass('opacity-0');
  });

  it('has no avatar while it comes', () => {
    expect(show('normal', false, { camera: true, stopped: false })).toBe('Somebody new');
    expect(document.querySelector('video')).not.toHaveClass('opacity-0');
  });
});
