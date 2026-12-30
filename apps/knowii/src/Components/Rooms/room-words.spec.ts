import { describe, expect, it, vi } from 'vitest';
import type * as common from '@knowii/common';
import { ROOM_WORDS, doorTime, openingTime, problemWords, roomBrowser, roomTime } from './room-words';

vi.mock('@knowii/common', async (original) => ({ ...(await original<typeof common>()), browserTimeZone: vi.fn(() => 'Europe/Brussels') }));

const START = '2026-11-18T16:00:00Z';
const NOW = new Date('2026-11-18T15:00:00Z');

describe('the words of a live room (#1933)', () => {
  it('says who is there', () => {
    expect(ROOM_WORDS.there(['Ada'], 1)).toBe('Ada is there.');
    expect(ROOM_WORDS.there(['Ada', 'Ben', 'Cem'], 3)).toBe('Ada, Ben and Cem are there.');
    expect(ROOM_WORDS.there(['Ada', 'Ben', 'Cem'], 5)).toBe('Ada, Ben, Cem and 2 more are there.');
    // A name that reads from the right keeps to itself
    expect(ROOM_WORDS.there(['Ada', 'נועה'], 2)).toBe('Ada and \u2068נועה\u2069 are there.');
  });

  it('asks the question about a recording also before it knows who records', () => {
    expect(ROOM_WORDS.wantsToRecord('Mara')).toBe('Mara wants to record this session');
    expect(ROOM_WORDS.wantsToRecord(null)).toBe('Do you want to be in the recording?');
  });

  it('gives the hour in the zone of the person', () => {
    expect(roomTime(START, 'America/New_York')).toBe('11:00');
    expect(roomTime(START, 'Asia/Singapore')).toBe('00:00');
  });

  it('names the zone at the door only when the device reads another time', () => {
    expect(doorTime(START, 'Europe/Brussels', NOW)).toBe('Wed 18 Nov, 17:00');
    expect(doorTime(START, 'Europe/Paris', NOW)).toBe('Wed 18 Nov, 17:00');
    expect(doorTime(START, 'America/New_York', NOW)).toBe('Wed 18 Nov, 11:00 Eastern Standard Time');
  });

  it.each([
    ['2026-11-18T16:00:00Z', 'Europe/Brussels', 'at', 'today at 17:00'],
    ['2026-11-18T23:30:00Z', 'Europe/Brussels', 'from', 'tomorrow from 00:30'],
    ['2026-11-24T16:00:00Z', 'Europe/Brussels', 'at', 'on Tue 24 Nov at 17:00'],
    ['2026-11-18T16:00:00Z', 'America/New_York', 'at', 'today at 11:00 (Eastern Standard Time)'],
    ['2026-11-18T16:00:00Z', null, 'at', `today at ${roomTime('2026-11-18T16:00:00Z', null)}`],
  ] as const)('says when the room can open: %s in %s', (at, zone, word, words) => {
    expect(openingTime(at, zone, NOW, word)).toBe(words);
  });

  it.each([
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) CriOS/140.0 Mobile Safari/604.1', 5, 'iphone'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Version/26.0 Safari/605.1.15', 5, 'iphone'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Version/26.0 Safari/605.1.15', 0, 'safari'],
    ['Mozilla/5.0 (Linux; Android 16) Chrome/140.0 Mobile Safari/537.36', 5, 'android'],
    ['Mozilla/5.0 (Android 16; Mobile; rv:140.0) Gecko/140.0 Firefox/140.0', 5, 'firefox'],
    ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 0, 'firefox'],
    ['Mozilla/5.0 (Windows NT 10.0) Chrome/140.0 Safari/537.36 Edg/140.0', 0, 'chrome'],
  ] as const)('knows %s with %i touches as %s', (agent, touches, browser) => {
    expect(roomBrowser(agent, touches)).toBe(browser);
  });

  it.each(['dismissed', 'refused', 'system', 'none', 'busy', 'gone', 'other'] as const)('has steps for "%s" in each browser', (problem) => {
    for (const browser of ['iphone', 'android', 'firefox', 'safari', 'chrome'] as const) {
      const { title, steps } = problemWords('camera', problem, null, browser);
      expect(title).toContain('camera');
      expect(steps.length).toBeGreaterThan(0);
    }
  });

  it('names the device that another program uses', () => {
    expect(problemWords('camera', 'busy', 'The C920', 'chrome').title).toBe('Another program uses The C920.');
  });
});
