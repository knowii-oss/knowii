import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import { planNoticeOf } from './plan-refusal-words';
import { PlanRefusal, PlanRefusalAlert } from './PlanRefusal';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, ...props }: React.ComponentProps<'a'>) => <a {...props}>{children}</a>,
}));

const notice = {
  message: 'Programs are in the plan \u2068Oak\u2069. The programs that you have stay as they are.',
  plan_url: '/tests/plan',
};
const Main = ({ children }: { children: React.ReactNode }) => <main>{children}</main>;
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

describe('the notice about what the plan does not give (#1910)', () => {
  afterEach(() => vi.clearAllMocks());

  it('says the words of the server, and leads to the plans in the same tab', async () => {
    render(<PlanRefusal notice={notice} />, { wrapper: Main });

    expect(screen.getByText(notice.message)).toBeInTheDocument();
    const link = screen.getByRole('link', { name: 'See the plans' });
    expect(link).toHaveAttribute('href', '/tests/plan');
    expect(link).not.toHaveAttribute('target');
    // 44 px high on a touch screen
    expect(link).toHaveClass('touch-target', 'mt-2');
    expect(await violations()).toEqual([]);
  });

  it('opens the plans beside a text that the person writes', async () => {
    render(<PlanRefusal notice={notice} inForm />, { wrapper: Main });

    const link = screen.getByRole('link', { name: 'See the plans (in a new tab)' });
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noreferrer');
    expect(await violations()).toEqual([]);
  });

  it('has no way to the plans for a person who may not read them', () => {
    const words = 'This community cannot have new programs at the moment. Ask the owner or an admin.';
    render(<PlanRefusal notice={{ message: words }} />);

    expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('lets a choice that is off name the words alone, without the way to the plans', () => {
    render(
      <>
        <button type="button" aria-describedby="why">
          Here
        </button>
        <PlanRefusal notice={notice} id="why" inForm />
      </>,
    );
    expect(screen.getByRole('button')).toHaveAccessibleDescription(notice.message);
  });

  it('is an alert after a press in a dialog, with the plans in a new tab, and nothing before', async () => {
    const { rerender, container } = render(<PlanRefusalAlert notice={null} />, { wrapper: Main });
    expect(container.querySelector('main')).toBeEmptyDOMElement();

    rerender(<PlanRefusalAlert notice={notice} />);
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent(notice.message);
    expect(alert.querySelector('a')).toHaveAttribute('target', '_blank');
    expect(alert.firstElementChild).toHaveClass('border-warning');
    expect(await violations()).toEqual([]);
  });

  it('comes from a refusal about the plan, and from no other one', () => {
    const refusal = { ok: false as const, status: 403, message: 'All 10 spaces are in use.', errors: {} };

    expect(planNoticeOf({ ...refusal, isOfPlan: true, planUrl: '/tests/plan' })).toEqual({
      message: refusal.message,
      plan_url: '/tests/plan',
    });
    expect(planNoticeOf({ ...refusal, isOfPlan: true })).toEqual({ message: refusal.message });
    expect(planNoticeOf(refusal)).toBeNull();
  });
});
