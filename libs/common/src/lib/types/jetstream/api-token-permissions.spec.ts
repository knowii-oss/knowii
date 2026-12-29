import { describe, expect, it } from 'vitest';
import { API_TOKEN_PERMISSION_LABELS, API_TOKEN_PERMISSIONS } from './jetstream-inertia.intf';

describe('the abilities of API tokens (ADR 0022)', () => {
  it('has a label for every ability, and no label twice', () => {
    const labels = API_TOKEN_PERMISSIONS.map((permission) => API_TOKEN_PERMISSION_LABELS[permission]);

    expect(Object.keys(API_TOKEN_PERMISSION_LABELS).sort()).toEqual([...API_TOKEN_PERMISSIONS].sort());
    expect(labels.every((label) => label.trim().length > 0)).toBe(true);
    expect(new Set(labels).size).toBe(labels.length);
  });

  it('names the ability that reads the answers to events, apart from the abilities of the events (#1515)', () => {
    expect(API_TOKEN_PERMISSIONS).toContain('event-answers:read');
    expect(API_TOKEN_PERMISSION_LABELS['event-answers:read']).toBe('Read the answers to the events that you host or manage');
    // It reads the answers of other members: the label of the events does not promise it
    expect(API_TOKEN_PERMISSION_LABELS['events:read']).not.toMatch(/answer/i);
  });

  it('names the abilities of the live rooms: one joins, the other one runs (#1931)', () => {
    expect(API_TOKEN_PERMISSION_LABELS['rooms:join']).toBe('Join live rooms as you, by your name');
    expect(API_TOKEN_PERMISSION_LABELS['rooms:run']).toBe('Open and end live rooms, mute and remove people');
  });

  it('names the abilities of the reports (#1394)', () => {
    expect(API_TOKEN_PERMISSIONS).toContain('reports:read');
    expect(API_TOKEN_PERMISSIONS).toContain('reports:write');
    expect(API_TOKEN_PERMISSION_LABELS['reports:write']).toBe('Report content and withdraw your reports');
  });

  it('names the abilities of the queue of the team, apart from the reports of the member (#1394)', () => {
    expect(API_TOKEN_PERMISSIONS).toContain('moderation:read');
    expect(API_TOKEN_PERMISSIONS).toContain('moderation:write');
    expect(API_TOKEN_PERMISSION_LABELS['moderation:read']).toBe('Read the reports of the communities that you moderate');
  });

  it('names the abilities of the programs (#1861)', () => {
    expect(API_TOKEN_PERMISSIONS).toContain('programs:read');
    expect(API_TOKEN_PERMISSIONS).toContain('programs:write');
    expect(API_TOKEN_PERMISSION_LABELS['programs:write']).toBe('Create, change, publish and delete programs');
  });

  it('says on both abilities of the instance that they are for its administrators (#1910)', () => {
    expect(API_TOKEN_PERMISSION_LABELS['instance:read']).toBe('Read the plans of every community, as an administrator of this instance');
    expect(API_TOKEN_PERMISSION_LABELS['instance:write']).toBe(
      'Give and end the plans of communities, as an administrator of this instance',
    );
  });
});
