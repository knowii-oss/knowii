import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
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

type StateBadges = Readonly<Record<string, BadgeProps>>;
const files = import.meta.glob<Readonly<Record<string, StateBadges>>>('./**/*-state-badges.tsx', { eager: true });
const maps: Readonly<Record<string, StateBadges>> = Object.assign({}, ...Object.values(files));

describe('the states of a thing (#1602)', () => {
  // A new map and a new state get their row here: yes, look at it, no, or a fact
  it('has one meaning for each variant', () => {
    const variants = Object.fromEntries(
      Object.entries(maps).map(([name, map]) => [
        name,
        Object.fromEntries(Object.values(map).map((props) => [props.children, props.variant ?? 'neutral'])),
      ]),
    );
    expect(variants, 'A new map or a new state gets its row in this test, with its variant').toEqual({
      EVENT_STATE_BADGES: { Draft: 'warning', Cancelled: 'danger', 'Happening now': 'success' },
      EVENT_ANSWER_BADGES: { 'You said Yes': 'success', 'You said Replay only': 'neutral', 'You said No': 'neutral' },
      INVITE_LINK_STATE_BADGES: { Active: 'success', Off: 'neutral', Ended: 'neutral', Full: 'neutral' },
      PLAN_LIMIT_BADGES: { 'Almost full': 'warning' },
      COHORT_BADGES: { Changed: 'warning' },
      COHORT_STATE_BADGES: { Draft: 'warning', Open: 'success', 'Entry closed': 'neutral', Ended: 'neutral' },
      PROGRAM_STATE_BADGES: { Draft: 'warning', Published: 'success', Archived: 'neutral' },
      RECORDING_BADGES: {
        Recorded: 'warning',
        'Recorded, not you': 'neutral',
        'Not recorded yet': 'neutral',
        'Not recorded now': 'neutral',
        'Not recorded': 'neutral',
      },
      QUIZ_RESULT_BADGES: { Correct: 'success', 'Not correct': 'danger', 'Correct answer': 'success' },
      REPLAY_BADGES: {
        'No replay yet': 'neutral',
        'No replay': 'neutral',
        Uploading: 'neutral',
        Waiting: 'neutral',
        'Being made': 'neutral',
        'Being made again': 'neutral',
        'Cannot be published': 'warning',
        'Not made': 'danger',
        'Not published': 'warning',
        Published: 'success',
      },
    });
  });

  const looks = Object.values(maps).flatMap((map) => Object.values(map).map(lookOf));

  it('shows the same word in the same way, whatever the thing is', () => {
    for (const word of ['Draft', 'Published']) {
      expect(looks.filter((look) => look.word === word).length, `Two things or more have the state "${word}"`).toBeGreaterThan(1);
    }
    for (const look of looks) {
      expect(look).toEqual(looks.find((other) => other.word === look.word));
    }
  });

  it('has an icon beside each color, and a person who sees no color can tell a yes from a no by it', () => {
    const colored = looks.filter((look) => look.variant !== 'neutral');
    for (const { word, variant, icon } of colored) {
      expect(icon, word?.toString()).toBeTruthy();
      expect(new Set(colored.filter((other) => other.icon === icon).map((other) => other.variant)), word?.toString()).toEqual(
        new Set([variant]),
      );
    }
  });
});
