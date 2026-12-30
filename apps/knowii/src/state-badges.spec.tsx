import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { EVENT_ANSWER_BADGES, EVENT_STATE_BADGES, REPLAY_BADGES } from '@/Components/Events/event-state-badges';
import { INVITE_LINK_STATE_BADGES } from '@/Components/InviteLinks/invite-link-state-badges';
import { PROGRAM_STATE_BADGES } from '@/Components/Programs/program-state-badges';
import type { BadgeProps } from '@/Components/ui';
import { Badge } from '@/Components/ui';

/** What a person sees of a label: its word, its variant and the drawing of its icon */
function lookOf(props: BadgeProps) {
  const { container, unmount } = render(<Badge {...props} />);
  const look = {
    word: container.textContent,
    variant: props.variant ?? 'neutral',
    icon: container.querySelector('path')?.getAttribute('d'),
  };
  unmount();
  return look;
}

const variantsOf = (badges: Readonly<Record<string, BadgeProps>>) =>
  Object.fromEntries(Object.values(badges).map((props) => [props.children, props.variant ?? 'neutral']));

describe('the states of a thing (#1602)', () => {
  it('has one meaning for each variant: yes, not visible yet, no, or a fact', () => {
    expect(variantsOf(PROGRAM_STATE_BADGES)).toEqual({ Draft: 'warning', Published: 'success', Archived: 'neutral' });
    expect(variantsOf(EVENT_STATE_BADGES)).toEqual({ Draft: 'warning', Cancelled: 'danger', 'Happening now': 'success' });
    expect(variantsOf(EVENT_ANSWER_BADGES)).toEqual({
      'You said Yes': 'success',
      'You said Replay only': 'neutral',
      'You said No': 'neutral',
    });
    expect(variantsOf(REPLAY_BADGES)).toEqual({
      'No replay yet': 'neutral',
      'No replay': 'neutral',
      Uploading: 'neutral',
      Waiting: 'neutral',
      'Being made': 'neutral',
      Failed: 'danger',
      'Not published': 'warning',
      Published: 'success',
    });
    expect(variantsOf(INVITE_LINK_STATE_BADGES)).toEqual({ Active: 'success', Off: 'neutral', Ended: 'neutral', Full: 'neutral' });
  });

  it('shows the same word in the same way, whatever the thing is', () => {
    const maps: Readonly<Record<string, BadgeProps>>[] = [
      PROGRAM_STATE_BADGES,
      EVENT_STATE_BADGES,
      EVENT_ANSWER_BADGES,
      REPLAY_BADGES,
      INVITE_LINK_STATE_BADGES,
    ];
    const looks = maps.flatMap((map) => Object.values(map).map(lookOf));
    for (const word of ['Draft', 'Published']) {
      expect(looks.filter((look) => look.word === word).length, word).toBe(2);
    }
    for (const look of looks) {
      expect(look).toEqual(looks.find((other) => other.word === look.word));
    }
    // A color never stands alone: each label with a color has an icon
    expect(looks.filter((look) => look.variant !== 'neutral' && !look.icon)).toEqual([]);
  });
});
