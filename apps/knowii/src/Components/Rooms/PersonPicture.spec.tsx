import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { ConnectedPerson, RoomConnection } from './connection';
import { PersonPicture } from './PersonPicture';

const connection = { show: vi.fn() } as unknown as RoomConnection;
const show = (size: 'normal' | 'small', weak: boolean) => {
  const person = {
    cuid: 'u2',
    isMe: false,
    camera: false,
    screen: false,
    microphone: true,
    speaking: false,
    weak,
    hand: null,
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
