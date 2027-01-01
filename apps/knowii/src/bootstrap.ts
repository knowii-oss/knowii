import axios from 'axios';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { pageAccountHeaders, readLiveSocketIdWith } from '@knowii/common';
import { liveConnection } from './live-connection';

// WARNING: Required by Inertia
window.axios = axios;
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// WARNING: Required for WebSockets (Laravel Reverb/Pusher protocol/Laravel Echo)
window.Pusher = Pusher;
// Echo opens its connection when it is created: it is created on first use, so a visitor of a public space, whose
// pages subscribe to nothing (useSocket enabled=false), never opens a WebSocket connection (#1387)
let echo: Echo<'reverb'> | undefined;
Object.defineProperty(window, 'Echo', {
  configurable: true,
  get: (): Echo<'reverb'> => {
    if (echo) {
      return echo;
    }
    const { port, isSecure } = liveConnection(import.meta.env.VITE_REVERB_PORT, import.meta.env.VITE_REVERB_SCHEME);
    echo = new Echo({
      broadcaster: 'reverb',
      key: import.meta.env.VITE_REVERB_APP_KEY,
      wsHost: import.meta.env.VITE_REVERB_HOST,
      wsPort: port,
      wssPort: port,
      forceTLS: isSecure,
      enabledTransports: ['ws', 'wss'],
      // A channel answers for the account of the page only (ADR 0107): read at each subscription, the page can change
      channelAuthorization: { transport: 'ajax', endpoint: '/broadcasting/auth', headersProvider: pageAccountHeaders },
    });
    return echo;
  },
  set: (value: Echo<'reverb'>) => {
    echo = value;
  },
});

// The API client sends the id of the live connection, so that the live update of its own change does not come back to
// this page. Read without starting Echo: a page without a connection sends none
readLiveSocketIdWith(() => echo?.socketId());
