import { vi } from 'vitest';

type Handler = (payload: unknown) => void;
type StateHandler = (states: { previous: string; current: string }) => void;
const stateHandlers = new Set<StateHandler>();

// Each document has its own connection: a test that starts again gets a new one, that was never up
const newConnection = () => ({
  state: 'connected',
  bind(event: string, handler: StateHandler) {
    if (event === 'state_change') {
      stateHandlers.add(handler);
    }
  },
  unbind(event: string, handler: StateHandler) {
    if (event === 'state_change') {
      stateHandlers.delete(handler);
    }
  },
});

const listeners = new Map<string, Map<string, Set<Handler>>>();

/**
 * A fake Laravel Echo for the tests (#1180): components subscribe through useSocket, and tests send events with
 * emitSocketEvent(). Only private channels are used by the app.
 */
export const fakeEcho = {
  private(channel: string) {
    const events = listeners.get(channel) ?? new Map<string, Set<Handler>>();
    listeners.set(channel, events);
    return {
      listen(event: string, handler: Handler) {
        const handlers = events.get(event) ?? new Set<Handler>();
        handlers.add(handler);
        events.set(event, handlers);
        return this;
      },
      stopListening(event: string, handler: Handler) {
        events.get(event)?.delete(handler);
        return this;
      },
      // The subscription of the channel failed: its authorization answered an error (useSocketRefused)
      error(callback: RefusedHandler) {
        const callbacks = refusedHandlers.get(channel) ?? new Set<RefusedHandler>();
        callbacks.add(callback);
        refusedHandlers.set(channel, callbacks);
        return this;
      },
      // The server confirmed the subscription, at first and after each drop (useSocketHeardAgain)
      subscribed(callback: () => void) {
        const callbacks = subscribedHandlers.get(channel) ?? new Set<() => void>();
        callbacks.add(callback);
        subscribedHandlers.set(channel, callbacks);
        return this;
      },
    };
  },
  join(channel: string) {
    return fakeJoin(channel);
  },
  leaveChannel(name: string): void {
    // The listeners are removed by stopListening. Echo forgets the channel object, with its error callbacks
    refusedHandlers.delete(name.replace(/^private-/, ''));
    subscribedHandlers.delete(name.replace(/^private-/, ''));
  },
  // The connection of Pusher: useSocketReconnected binds to its state changes (#1484)
  connector: {
    pusher: {
      connection: newConnection(),
      // One more channel that the page hears, and one that it left before the server answered
      allChannels: () => [
        ...[...refusedHandlers.keys()].map((name) => ({ name, subscribed: false, subscriptionCancelled: false })),
        { name: 'heard', subscribed: true, subscriptionCancelled: false },
        { name: 'left', subscribed: false, subscriptionCancelled: true },
      ],
      connect: () => {
        // As Pusher does: a connection that is up, or comes up, stays as it is
        if (fakeEcho.connector.pusher.connection.state === 'disconnected') {
          emitConnectionState('disconnected', 'connected');
        }
      },
      disconnect: () => emitConnectionState(fakeEcho.connector.pusher.connection.state, 'disconnected'),
      // As Pusher does: without a connection it asks for nothing
      subscribe(name: string) {
        if (this.connection.state === 'connected') {
          subscribedAgain(name);
        }
      },
    },
  },
};

type RefusedHandler = (status: unknown) => void;
const refusedHandlers = new Map<string, Set<RefusedHandler>>();
const subscribedHandlers = new Map<string, Set<() => void>>();

/**
 * The authorization of a channel answers an error, as Pusher reports it to the channel (`pusher:subscription_error`)
 */
export function emitChannelRefused(channel: string, status = 403): void {
  refusedHandlers.get(channel)?.forEach((handler) => handler({ type: 'AuthError', error: 'Forbidden', status }));
}

/**
 * The channels that the page asked for again, after a refusal
 */
export const subscribedAgain = vi.fn((_channel: string) => undefined);

/**
 * The server confirms the subscription of a channel (`pusher:subscription_succeeded`)
 */
export function emitChannelHeard(channel: string): void {
  subscribedHandlers.get(channel)?.forEach((handler) => handler());
}

/**
 * The connection changes state, as Pusher reports it ("unavailable", then "connected" after a drop)
 */
export function emitConnectionState(previous: string, current: string): void {
  fakeEcho.connector.pusher.connection.state = current;
  stateHandlers.forEach((handler) => handler({ previous, current }));
}

/**
 * The connection is lost and comes back, and the server confirms the channel again
 */
export function dropAndReconnect(channel: string): void {
  emitConnectionState('connected', 'unavailable');
  emitConnectionState('unavailable', 'connected');
  emitChannelHeard(channel);
}

interface FakePresence {
  here: Set<(members: unknown[]) => void>;
  joining: Set<(member: unknown) => void>;
  leaving: Set<(member: unknown) => void>;
  whispers: Map<string, Set<(data: unknown, metadata: { user_id: string }) => void>>;
  sent: Array<{ event: string; data: unknown }>;
}

const presenceChannels = new Map<string, FakePresence>();

/**
 * Presence channels (#1187): Echo.join(), with here, joining, leaving and whispers
 */
export function fakeJoin(channel: string) {
  const presence: FakePresence = presenceChannels.get(channel) ?? {
    here: new Set(),
    joining: new Set(),
    leaving: new Set(),
    whispers: new Map(),
    sent: [],
  };
  presenceChannels.set(channel, presence);
  const api = {
    here(callback: (members: unknown[]) => void) {
      presence.here.add(callback);
      return api;
    },
    joining(callback: (member: unknown) => void) {
      presence.joining.add(callback);
      return api;
    },
    leaving(callback: (member: unknown) => void) {
      presence.leaving.add(callback);
      return api;
    },
    listenForWhisper(event: string, callback: (data: unknown, metadata: { user_id: string }) => void) {
      const callbacks = presence.whispers.get(event) ?? new Set();
      callbacks.add(callback);
      presence.whispers.set(event, callbacks);
      return api;
    },
    whisper(event: string, data: unknown) {
      presence.sent.push({ event, data });
      return api;
    },
  };
  return api;
}

/**
 * The members in a presence channel, as Reverb sends them after the join
 */
export function emitPresenceHere(channel: string, members: unknown[]): void {
  presenceChannels.get(channel)?.here.forEach((callback) => callback(members));
}

/**
 * A client event of another member: Reverb adds their identifier (user_id)
 */
export function emitWhisper(channel: string, event: string, data: unknown, userCuid: string): void {
  presenceChannels
    .get(channel)
    ?.whispers.get(event)
    ?.forEach((callback) => callback(data, { user_id: userCuid }));
}

/**
 * The client events that the current member sent on a presence channel
 */
export function sentWhispers(channel: string): Array<{ event: string; data: unknown }> {
  return presenceChannels.get(channel)?.sent ?? [];
}

export function joinedPresenceChannels(): string[] {
  return [...presenceChannels.keys()];
}

/**
 * Send an event as Reverb would (the channel name without the private- prefix, the event name without the dot)
 */
export function emitSocketEvent(channel: string, event: string, payload: unknown): void {
  listeners
    .get(channel)
    ?.get(`.${event}`)
    ?.forEach((handler) => handler(payload));
}

export function resetFakeEcho(): void {
  listeners.clear();
  refusedHandlers.clear();
  subscribedHandlers.clear();
  stateHandlers.clear();
  subscribedAgain.mockClear();
  fakeEcho.connector.pusher.connection = newConnection();
  presenceChannels.clear();
}
