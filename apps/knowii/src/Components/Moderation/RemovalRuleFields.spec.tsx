import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { Community, ModerationGround } from '@knowii/common';
import { ModerationRulesProvider } from './ModerationRules';
import { RemovalRuleFields } from './RemovalRuleFields';

const SPAM = 'The content policy forbids spam, in the words of the server.';

function renderFields(ground: ModerationGround | null, rules: Community['moderation_rules'], error?: string) {
  return render(
    <ModerationRulesProvider community={{ moderation_rules: rules } as Community}>
      <RemovalRuleFields name="Ana" ground={ground} onGroundChange={vi.fn()} note="" onNoteChange={vi.fn()} errors={{ ground: error }} />
    </ModerationRulesProvider>,
  );
}

const rules = { policy_spam: SPAM } as Community['moderation_rules'];
const ruleField = () => screen.getByRole('button', { name: /Which rule does it break/ });

describe('RemovalRuleFields, the sentence of the chosen rule (#1480)', () => {
  it('shows what the author reads under the chosen rule, as the description of the field', async () => {
    renderFields('policy_spam', rules);

    expect(ruleField()).toHaveAccessibleDescription(`What Ana reads: ${SPAM}`);
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });

  it('shows nothing before a rule is chosen, and nothing without the words of the server', () => {
    const { unmount } = renderFields(null, rules);
    expect(screen.queryByText(/What/)).not.toBeInTheDocument();
    expect(ruleField()).not.toHaveAttribute('aria-describedby');
    unmount();

    renderFields('policy_spam', undefined);
    expect(screen.queryByText(/reads:/)).not.toBeInTheDocument();
  });

  it('fails without a provider: a dialog that would miss the sentence cannot pass a test', () => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined);

    expect(() =>
      render(<RemovalRuleFields name="Ana" ground={null} onGroundChange={vi.fn()} note="" onNoteChange={vi.fn()} errors={{}} />),
    ).toThrow('The fields of a removal need a <ModerationRulesProvider>');
    vi.restoreAllMocks();
  });

  it('keeps the error of the rule in the description', () => {
    renderFields('policy_spam', rules, 'Choose the rule that it breaks.');

    expect(ruleField()).toHaveAccessibleDescription(`What Ana reads: ${SPAM} Choose the rule that it breaks.`);
  });
});
