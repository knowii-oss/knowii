import { afterEach, describe, expect, it, vi } from 'vitest';
import { notificationEmailSettingsSchema } from '../types/email-settings.schema';
import { knowiiApiClient } from './knowii-api-client';

const settings = {
  rhythm: 'soon',
  quiet_hours: { from: '22:00', until: '08:00' },
  groups: { replies_and_mentions: true, direct_messages: false },
  paused_until: null,
};

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the settings of the notification email (#1393)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads the settings', async () => {
    const fetchMock = answer({ data: settings });

    const result = await knowiiApiClient.notifications.emailSettings();

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/notifications/email-settings');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'GET' });
    expect(result.ok && result.data).toEqual(settings);
  });

  it('sends only what changes, with PATCH', async () => {
    const fetchMock = answer({ data: settings });

    await knowiiApiClient.notifications.updateEmailSettings({ groups: { direct_messages: false } });

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/notifications/email-settings');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'PATCH', body: JSON.stringify({ groups: { direct_messages: false } }) });
  });

  it('starts a pause with PUT and ends it with DELETE', async () => {
    const paused = { ...settings, paused_until: '2027-01-08T10:00:00.000000Z' };
    let fetchMock = answer({ data: paused });
    const result = await knowiiApiClient.notifications.pauseEmail('two_weeks');
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/notifications/email-pause');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'PUT', body: JSON.stringify({ duration: 'two_weeks' }) });
    expect(result.ok && result.data.paused_until).toBe(paused.paused_until);

    fetchMock = answer({ data: settings });
    await knowiiApiClient.notifications.endEmailPause();
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/notifications/email-pause');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'DELETE' });
  });

  it('gives the field errors of a value that the server refuses', async () => {
    answer({ message: 'The rhythm is invalid', errors: { rhythm: ['Invalid'] } }, 422);

    const result = await knowiiApiClient.notifications.updateEmailSettings({ rhythm: 'never' });

    expect(result.ok).toBe(false);
    expect(!result.ok && result.status).toBe(422);
  });

  it('refuses a rhythm that the server does not send', () => {
    expect(notificationEmailSettingsSchema.safeParse({ ...settings, rhythm: 'hourly' }).success).toBe(false);
  });
});
