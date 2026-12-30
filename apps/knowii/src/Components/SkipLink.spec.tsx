import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import AuthenticationCard from './AuthenticationCard';
import PageContentWrapper from './PageContentWrapper';
import PageWrapper from './PageWrapper';
import { SPACE_CONTENT_ID } from './SkipLink';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { auth: { user: null } }, url: '/' }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));

const inView = vi.fn();

beforeAll(() => {
  Element.prototype.scrollIntoView = inView;
});
beforeEach(() => {
  window.history.replaceState(null, '', '/community/tests#comment-1');
});
afterEach(() => {
  inView.mockClear();
  window.history.replaceState(null, '', '/');
});

const page = (content: React.ReactNode) => (
  <PageWrapper>
    <header>
      <button type="button">Menu</button>
    </header>
    <PageContentWrapper>{content}</PageContentWrapper>
  </PageWrapper>
);
const skipLink = () => screen.getByRole('link', { name: 'Skip to content' });

describe('"Skip to content" (#1598)', () => {
  it.each<[string, React.ReactElement]>([
    ['a page', page(<button type="button">First</button>)],
    ['a page of the sign-in', <AuthenticationCard title="Log in">Form</AuthenticationCard>],
  ])('is the first stop of the keyboard on %s, and shows only with the focus', async (_name, element) => {
    render(element);
    // jsdom has no layout: the classes are what a test can see
    expect(skipLink()).toHaveClass('fixed', '-translate-y-20', 'focus:translate-y-0');

    await userEvent.tab();

    expect(skipLink()).toHaveFocus();
  });

  it('gives the focus to the content: the next stop is its first control', async () => {
    render(page(<button type="button">First</button>));

    await userEvent.tab();
    await userEvent.keyboard('{Enter}');

    expect(screen.getByRole('main')).toHaveFocus();
    expect(inView).toHaveBeenCalledOnce();
    await userEvent.tab();
    expect(screen.getByRole('button', { name: 'First' })).toHaveFocus();
  });

  it('gives the focus to the card on a page of the sign-in, after the logo and the button of the theme', async () => {
    render(
      <AuthenticationCard title="Log in">
        <button type="button">First</button>
      </AuthenticationCard>,
    );

    await userEvent.tab();
    await userEvent.keyboard('{Enter}');
    await userEvent.tab();

    expect(screen.getByRole('button', { name: 'First' })).toHaveFocus();
  });

  it('goes after the navigation of the spaces on a page of a community', async () => {
    render(
      page(
        <>
          <a href="/general">General</a>
          <div id={SPACE_CONTENT_ID}>
            <button type="button">First</button>
          </div>
        </>,
      ),
    );

    await userEvent.tab();
    await userEvent.keyboard('{Enter}');
    await userEvent.tab();

    expect(screen.getByRole('button', { name: 'First' })).toHaveFocus();
  });

  it('works again, keeps the address, and leaves the content without a tabindex', async () => {
    render(page(<button type="button">First</button>));

    for (let time = 1; time <= 2; time++) {
      await userEvent.click(skipLink());
      expect(screen.getByRole('main')).toHaveFocus();
      await userEvent.tab();
      expect(screen.getByRole('main')).not.toHaveAttribute('tabindex');
    }
    expect(window.location.hash).toBe('#comment-1');
  });
});
