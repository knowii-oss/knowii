import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The shape that ProgramResource.php sends to a person who writes the programs
const program = {
  cuid: 'p1',
  title: 'Notes that work',
  slug: 'notes-that-work',
  emoji: '',
  outcome: null,
  description: null,
  published_at: null,
  created_at: '2026-12-26T10:00:00.000000Z',
  updated_at: '2026-12-26T10:00:00.000000Z',
  counts: { stages: 0, steps: 0, minutes: null, closed: 0 },
  start_here_for: null,
  stages: [],
  can_start: false,
  progress: { started_at: null, completed_at: null, done: 0, next_step: null, new_steps: 0 },
  state: 'draft',
  version: 3,
};

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

const callOf = (fetchMock: ReturnType<typeof answer>) => {
  const options = fetchMock.mock.calls[0]?.[1] as { method: string; body?: string };
  return [options.method, fetchMock.mock.calls[0]?.[0] as string, options.body === undefined ? undefined : JSON.parse(options.body)];
};

describe('the calls of the programs (#1861, ADR 0085)', () => {
  const { programs } = knowiiApiClient.communities;

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads a page of the list, and a program', async () => {
    const pagination = { limit: 20, offset: 40, previousOffset: 20, nextOffset: null, currentPage: 3, pageCount: 3, totalCount: 41 };
    let fetchMock = answer({ message: 'Programs', metadata: { pagination }, data: [program] });
    expect(await programs.list('c1', 20, 40)).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/programs?limit=20&offset=40', undefined]);

    fetchMock = answer({ message: 'Program', data: program });
    expect(await programs.get('c1', 'p1')).toMatchObject({ ok: true, data: { cuid: 'p1', version: 3 } });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/programs/p1', undefined]);
  });

  it('creates, publishes and deletes', async () => {
    let fetchMock = answer({ message: 'Program created', data: program }, 201);
    await programs.create('c1', { title: 'Notes that work' });
    expect(callOf(fetchMock)).toEqual(['POST', '/api/v1/communities/c1/programs', { title: 'Notes that work' }]);

    fetchMock = answer({ message: 'Program created', data: program }, 201);
    expect(await programs.fromCourse('c1', 's1')).toMatchObject({ ok: true, data: { cuid: 'p1' } });
    expect(callOf(fetchMock)).toEqual(['POST', '/api/v1/communities/c1/programs/from-course/s1', undefined]);

    fetchMock = answer({ message: 'Program published', data: program });
    await programs.publish('c1', 'p1', { expected_version: 3 });
    expect(callOf(fetchMock)).toEqual(['POST', '/api/v1/communities/c1/programs/p1/publish', { expected_version: 3 }]);

    fetchMock = answer(null, 204);
    expect(await programs.remove('c1', 'p1')).toMatchObject({ ok: true });
    expect(callOf(fetchMock).slice(0, 2)).toEqual(['DELETE', '/api/v1/communities/c1/programs/p1']);
  });

  it('sends the version that it read with a save, and a 409 gives the program of now', async () => {
    const refusal = { message: 'Another person changed this program', data: program };
    let fetchMock = answer(refusal, 409);
    const changes = { outcome: null, expected_version: 2 };
    expect(await programs.update('c1', 'p1', changes)).toMatchObject({ ok: false, status: 409, current: { version: 3 } });
    expect(callOf(fetchMock)).toEqual(['PATCH', '/api/v1/communities/c1/programs/p1', changes]);

    fetchMock = answer(refusal, 409);
    expect(await programs.publish('c1', 'p1', { expected_version: 2 })).toMatchObject({ ok: false, status: 409, current: { version: 3 } });

    fetchMock = answer(refusal, 409);
    const path = { expected_version: 2, stages: [{ steps: [{ cuid: 's1' }, { target: { type: 'page' as const, cuid: 'pg1' } }] }] };
    expect(await programs.savePath('c1', 'p1', path)).toMatchObject({ ok: false, status: 409, current: { version: 3 } });
    expect(callOf(fetchMock)).toEqual(['PUT', '/api/v1/communities/c1/programs/p1/path', path]);
  });

  it('keeps the place of a refused step', async () => {
    const errors = { 'stages.0.steps.3.target': ['No'] };
    answer({ message: 'The path was not saved', errors }, 422);

    expect(await programs.savePath('c1', 'p1', { stages: [] })).toMatchObject({ ok: false, errors });
  });

  it('takes a program back to draft, and finds what a program can point at (#1863)', async () => {
    let fetchMock = answer({ message: 'Program taken back to draft', data: program });
    expect(await programs.unpublish('c1', 'p1')).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['POST', '/api/v1/communities/c1/programs/p1/unpublish', undefined]);

    const lines = [{ code: 'closed', text: 'Step 2 is not open for every member.', step: 's2', asks: false }];
    fetchMock = answer({ message: 'Check', data: lines });
    expect(await programs.check('c1', 'p1')).toMatchObject({ ok: true, data: lines });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/programs/p1/check', undefined]);

    const lesson = {
      type: 'lesson',
      cuid: 'l1',
      slug: 'l',
      title: 'Notes',
      minutes: null,
      space: { cuid: 's1', slug: 's', name: 'Course' },
    };
    const nothing = { courses: [], pages: [], events: [], resources: [], spaces: [] };
    const course = { cuid: 's1', slug: 'course', name: 'Course', emoji: '', lessons_count: 1, minutes: 9 };
    fetchMock = answer({ message: 'Targets', data: { ...nothing, courses: [course], pages: [lesson] } });
    expect(await programs.findTargets('c1', 'a & b')).toMatchObject({ ok: true, data: { courses: [course], pages: [lesson] } });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/program-targets?search=a%20%26%20b', undefined]);

    fetchMock = answer({ message: 'Targets', data: { ...nothing, pages: [lesson] } });
    expect(await programs.targetsAt('c1', { space: 's', page: 'l & m' })).toMatchObject({ ok: true, data: { pages: [lesson] } });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/program-targets/at?space=s&page=l+%26+m', undefined]);
    fetchMock = answer({ message: 'Targets', data: nothing });
    await programs.targetsAt('c1', { space: 's', event: 'the-call' });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/program-targets/at?space=s&event=the-call', undefined]);

    fetchMock = answer({ message: 'Course', data: { ...course, sections: [{ title: null, lessons: [lesson] }] } });
    expect(await programs.targetCourse('c1', 's1')).toMatchObject({ ok: true, data: { sections: [{ title: null, lessons: [lesson] }] } });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/communities/c1/program-targets/course/s1', undefined]);
  });

  it('starts, marks and leaves for the person of the session only: no call names another one (#1864)', async () => {
    const progress = { started_at: '2026-12-26T10:00:00.000000Z', completed_at: null, done: 1, next_step: 's2', new_steps: 0 };
    const body = { message: 'Done', data: { ...program, progress } };
    const url = '/api/v1/communities/c1/programs/p1';

    let fetchMock = answer(body);
    expect(await programs.start('c1', 'p1')).toMatchObject({
      ok: true,
      data: { progress: { started_at: new Date(progress.started_at), next_step: 's2' } },
    });
    expect(callOf(fetchMock)).toEqual(['PUT', `${url}/enrolment`, undefined]);

    fetchMock = answer(null, 204);
    expect(await programs.leave('c1', 'p1', true)).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['DELETE', `${url}/enrolment`, { forget: true }]);

    fetchMock = answer(body);
    await programs.markStep('c1', 'p1', 's1');
    expect(callOf(fetchMock)).toEqual(['PUT', `${url}/steps/s1/mark`, undefined]);
    fetchMock = answer(body);
    await programs.unmarkStep('c1', 'p1', 's1');
    expect(callOf(fetchMock)).toEqual(['DELETE', `${url}/steps/s1/mark`, undefined]);

    fetchMock = answer({ ...body, metadata: { marked: ['s2'], marked_lessons: ['l1'] } });
    expect(await programs.markStage('c1', 'p1', 'g1')).toMatchObject({
      ok: true,
      data: { data: { cuid: 'p1' }, metadata: { marked: ['s2'], marked_lessons: ['l1'] } },
    });
    expect(callOf(fetchMock)).toEqual(['PUT', `${url}/stages/g1/marks`, undefined]);
    fetchMock = answer(body);
    await programs.unmarkStage('c1', 'p1', 'g1', { steps: ['s2'], lessons: ['l1'] });
    expect(callOf(fetchMock)).toEqual(['DELETE', `${url}/stages/g1/marks`, { steps: ['s2'], lessons: ['l1'] }]);

    // "I have the result" (#1865)
    fetchMock = answer(body);
    expect(await programs.markResult('c1', 'p1', 'g1')).toMatchObject({ ok: true, data: { cuid: 'p1' } });
    expect(callOf(fetchMock)).toEqual(['PUT', `${url}/stages/g1/result`, undefined]);
    fetchMock = answer(body);
    await programs.unmarkResult('c1', 'p1', 'g1');
    expect(callOf(fetchMock)).toEqual(['DELETE', `${url}/stages/g1/result`, undefined]);
  });
});
