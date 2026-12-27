import { StrictMode } from 'react';
import { expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { PageOfAddress } from './PageOfAddress';

const shown = vi.hoisted(() => ({ page: { component: 'Dashboard', url: '/dashboard', props: {} } }));
vi.mock('@inertiajs/react', () => ({ usePage: () => shown.page }));

/*
 * The focus of the first page of the document. main.spec.tsx has the changes of page
 */
it('leaves the focus of the first page to the browser, and gives it to the title of the next one', () => {
  const tree = () => (
    <StrictMode>
      <PageOfAddress>
        <main>
          <h1>{shown.page.component}</h1>
        </main>
      </PageOfAddress>
    </StrictMode>
  );
  const { rerender } = render(tree());
  expect(document.body).toHaveFocus();

  shown.page = { component: 'Contact', url: '/contact', props: {} };
  rerender(tree());
  expect(screen.getByRole('heading', { name: 'Contact' })).toHaveFocus();
});
