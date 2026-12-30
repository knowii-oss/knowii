import { describe, expect, it } from 'vitest';
import {
  COMMUNITY_SPACE_EVENT_CALENDAR_FILE_API_PATH,
  MY_EVENTS_URL,
  MY_PROGRAMS_URL,
  USER_EVENTS_API_PATH,
  USER_PROGRAMS_API_PATH,
  USER_REPORTS_URL,
} from './constants';

describe('the constants of "Your events" and of the calendar file (#1515)', () => {
  // WARNING: aligned with ApiRoutes::COMMUNITY_SPACE_EVENT_CALENDAR_FILE, ApiRoutes::USER_EVENTS and routes/web.php
  it('mirror the paths of the API and the name of the page', () => {
    expect(COMMUNITY_SPACE_EVENT_CALENDAR_FILE_API_PATH).toBe(
      '/api/v1/communities/{communityCuid}/spaces/{spaceCuid}/events/{eventCuid}/calendar-file',
    );
    expect(USER_EVENTS_API_PATH).toBe('/api/v1/user/events');
    expect(MY_EVENTS_URL).toBe('events.index');
  });
});

describe('the constants of "Your programs" (#1868)', () => {
  // WARNING: aligned with ApiRoutes::USER_PROGRAMS and routes/web.php
  it('mirror the path of the API and the name of the page', () => {
    expect(USER_PROGRAMS_API_PATH).toBe('/api/v1/user/programs');
    expect(MY_PROGRAMS_URL).toBe('my-programs.index');
  });
});

describe('the page "Your reports" (#1394)', () => {
  // WARNING: aligned with routes/web.php
  it('mirrors the name of the page', () => {
    expect(USER_REPORTS_URL).toBe('user-reports.index');
  });
});
