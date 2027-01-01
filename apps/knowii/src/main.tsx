// First: Zod reads this setting when it creates a schema (#1777)
import './zod-setup';
import './bootstrap';
// Noto Sans is served by Knowii, never by a font service (#1341): Vite bundles the WOFF2 files of the package
import '@fontsource-variable/noto-sans/wght.css';
import '@fontsource-variable/noto-sans/wght-italic.css';
import './styles.css';

import { StrictMode } from 'react';
import * as ReactDOM from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { AppDataProvider, removeExpiredKept } from '@knowii/common';
import { ErrorBoundary, followSystemTheme, Toaster } from '@/Components/ui';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';
import { LostConnection } from '@/Components/LostConnection';
import { PageOfAddress } from '@/Components/PageOfAddress';
import { PageOfAnotherAccount } from '@/Components/PageOfAnotherAccount';
import { documentTitle } from './document-title';
import { pageComponents } from './page-components';
import { startPageViews } from './statistics';
import { startHistoryOfOneAccount } from './history-account';
import { startHistoryMoves } from './history-moves';
import { startPageAccount } from './page-account';
import { startHistoryOfReadableSpaces } from './history-spaces';
import { startItemsInAddresses } from './item-in-address';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// The texts that were not sent (after 7 days, #1622) and the places in films (after 90 days, #1937) leave the browser, for every
// account
removeExpiredKept();

// One page view per visit of a page, with the address that the server cleaned (#1316, ADR 0064): before the application
// starts, so that the first load counts. Nothing is sent when the instance sets no statistics
startPageViews();

// Every page follows the theme of the device, also when the control of the theme is in a closed menu (#1580)
followSystemTheme();

// Each request names the account of the page (ADR 0107)
startPageAccount();

// Before Inertia listens to the history: a page can then answer "Back" between its own addresses (#1582)
startHistoryMoves();

// The comment or the message that an address names is in view, also after the sign-in (#1393)
startItemsInAddresses();

// Per-request CSP nonce for the <style> elements that Inertia injects (progress bar, error dialog), see app.blade.php
const styleNonce = document.querySelector<HTMLMetaElement>('meta[property="csp-nonce"]')?.nonce;

createInertiaApp({
  ...(styleNonce ? { nonce: styleNonce } : {}),
  title: (title) => documentTitle(title, appName),
  resolve: (name) => resolvePageComponent(`./Pages/${name}.tsx`, pageComponents),
  setup({ el, App, props }) {
    // The history of the tab keeps the pages of one account (App\Support\BrowserHistory): before the first page goes in the
    // history, and then before each page that a visit brings
    startHistoryOfOneAccount(props.initialPage.props);
    // After the account: the history keeps no page of a space whose access ended
    startHistoryOfReadableSpaces(props.initialPage);

    const root = ReactDOM.createRoot(el);

    root.render(
      <StrictMode>
        {/* The toolkit imports nothing of the application (#657): its links are Inertia links, its videos the player */}
        <ApplicationToolkitProvider>
          <AppDataProvider>
            {/* The single application toaster lives here (not in a page layout), so toasts survive Inertia page visits */}
            <Toaster />
            {/* A visit without an answer says so in a toast, never in an empty panel */}
            <LostConnection />
            {/* The browser has another sign-in than this page: one message, and one way on */}
            <PageOfAnotherAccount />
            {/* Last resort: a page that fails outside its content area (the layout) shows this instead of a blank screen */}
            <ErrorBoundary className="mt-10">
              {/* A page for another space or another item starts again, also when the visit keeps the state of the page */}
              <App {...props}>{({ renderPage }) => <PageOfAddress>{renderPage()}</PageOfAddress>}</App>
            </ErrorBoundary>
          </AppDataProvider>
        </ApplicationToolkitProvider>
      </StrictMode>,
    );
  },
  progress: {
    // Knowii magenta
    color: '#e5007d',
  },
}).then((_createdApp) => {
  console.log('Welcome to Knowii ❤️');
});
