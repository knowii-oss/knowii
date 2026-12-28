import { useState } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, ProgramTarget, ProgramTargetCourse, ProgramTargets } from '@knowii/common';
import { knowiiApiClient, MAX_PROGRAM_TARGETS_OF_A_KIND } from '@knowii/common';
import { PROGRAM_COMMUNITY } from '@/test-utils/programs';
import type { CommunityTarget } from './path-editor';
import type { StepPickerProps } from './StepPicker';
import { inCourseOrder, StepPicker } from './StepPicker';

const api = knowiiApiClient.communities.programs;
const findTargets = vi.spyOn(api, 'findTargets');
const targetCourse = vi.spyOn(api, 'targetCourse');
const targetsAt = vi.spyOn(api, 'targetsAt');

const lesson = (at: number, course = 'notes'): ProgramTarget => ({
  type: 'lesson',
  cuid: `${course}-${at}`,
  slug: `l${at}`,
  title: `Lesson ${at} of ${course}`,
  minutes: at === 3 ? null : 5,
  space: { cuid: course, slug: course, name: `Course ${course}` },
});
const page = (title: string): ProgramTarget => ({
  type: 'page',
  cuid: title,
  slug: title,
  title,
  minutes: 4,
  space: { cuid: 'guides', slug: 'guides', name: 'Guides' },
});
const COURSE: ProgramTargetCourse = { cuid: 'notes', slug: 'notes', name: 'Better notes', emoji: '🎓', lessons_count: 5, minutes: 25 };
const WITH_LESSONS: ProgramTargetCourse = {
  ...COURSE,
  sections: [
    { title: 'Start', lessons: [lesson(1), lesson(2), lesson(3)] },
    { title: 'Connect', lessons: [lesson(4), lesson(5)] },
  ],
};
const ok = <T,>(data: T): ApiResult<T> => ({ ok: true, message: '', data });
/** What the server found: the lists that are not named are empty */
const found = (some: Partial<ProgramTargets>): ApiResult<ProgramTargets> =>
  ok({ courses: [], pages: [], events: [], resources: [], spaces: [], ...some });
const no = (status: number, message = 'Refused'): ApiResult<never> => ({ ok: false, status, message, errors: {} });

const onAdd = vi.fn();
const onClose = vi.fn();

beforeAll(() => {
  Element.prototype.scrollIntoView = vi.fn();
});
beforeEach(() => {
  vi.clearAllMocks();
  findTargets.mockImplementation(async (_community, search) =>
    found({ courses: search === '' ? [COURSE] : [], pages: [page(`The guide ${search}`.trim())] }),
  );
  targetCourse.mockResolvedValue(ok(WITH_LESSONS));
});

function Picker(props: Partial<StepPickerProps>) {
  const [chosen, setChosen] = useState<CommunityTarget[]>([]);
  return (
    <StepPicker
      community={PROGRAM_COMMUNITY}
      open
      used={new Set()}
      lessonsUsedOf={new Set()}
      room={100}
      chosen={chosen}
      onChoose={setChosen}
      onAdd={onAdd}
      onClose={onClose}
      onAfterClose={vi.fn()}
      {...props}
    />
  );
}
const open = (props: Partial<StepPickerProps> = {}) => ({ user: userEvent.setup(), ...render(<Picker {...props} />) });
const field = () => screen.getByRole('textbox', { name: 'Search, or paste a web address' });
const courseButton = () => screen.findByRole('button', { name: 'Lessons of Better notes' });
const addButton = () => screen.getByRole('button', { name: /^Add/ });

describe('what is there to add', () => {
  it('shows the courses and the last pages first, and keeps the choice after another search', async () => {
    const { user } = open();
    await user.click(await screen.findByRole('checkbox', { name: 'The guide Page in Guides, 4\u00A0min' }));
    expect(screen.getByText('1 chosen')).toBeInTheDocument();
    await user.type(field(), 'notes');
    await user.click(await screen.findByRole('checkbox', { name: /The guide notes/ }));
    // One request for the first list and one for the word, not one for each key
    expect(findTargets.mock.calls.map(([, search]) => search)).toEqual(['', 'notes']);
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([page('The guide'), page('The guide notes')]);
  });

  it('chooses the lessons of a section or of the whole course, without the ones that are steps already', async () => {
    const { user } = open({ used: new Set(['notes-2']) });
    await user.click(await courseButton());
    const start = within(await screen.findByRole('list', { name: 'Start' }));
    expect(targetCourse).toHaveBeenCalledExactlyOnceWith('c1', 'notes', expect.any(AbortSignal));
    expect(start.queryByRole('checkbox', { name: /Lesson 2/ })).toBeNull();
    expect(start.getByText('In the program')).toBeInTheDocument();
    expect(start.getByRole('checkbox', { name: 'Lesson 3 of notes no time yet' })).toBeInTheDocument();

    await user.click(screen.getByRole('checkbox', { name: 'Start (3 lessons)' }));
    const all = screen.getByRole('checkbox', { name: /^All 5 lessons/ });
    expect(all).toBePartiallyChecked();
    await user.click(all);
    expect(all).toBeChecked();
    expect(addButton()).toHaveTextContent('Add 4 steps');
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    // The second opening of the course asks nothing again
    await user.click(await courseButton());
    await user.click(await courseButton());
    expect(targetCourse).toHaveBeenCalledOnce();
  });

  it('adds the lessons in the order of the course, whatever the order of the choice', () => {
    const [one, two, five] = [lesson(1), lesson(2), lesson(5)];
    expect(inCourseOrder([five, page('A'), one, two], [WITH_LESSONS])).toEqual([one, two, five, page('A')]);
    // A course that was not opened has no known order
    const other = [lesson(9, 'x'), lesson(8, 'x')];
    expect(inCourseOrder([...other, two, one], [WITH_LESSONS])).toEqual([...other, one, two]);
  });

  it('refuses a choice that does not fit in the program, and says how many are too many', async () => {
    const { user } = open({ room: 3 });
    await user.click(await courseButton());
    await user.click(await screen.findByRole('checkbox', { name: 'All 5 lessons, each as a step' }));
    expect(screen.getByText('A program holds 100 steps: choose 2 fewer.')).toBeInTheDocument();
    expect(addButton()).toHaveAttribute('aria-disabled', 'true');
    expect(addButton()).toHaveAccessibleDescription('A program holds 100 steps: choose 2 fewer.');
    screen.getByRole('checkbox', { name: /Lesson 1/ }).focus();
    await user.keyboard('{Enter}');
    expect(onAdd).not.toHaveBeenCalled();
    await user.click(screen.getByRole('checkbox', { name: 'Connect (2 lessons)' }));
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledOnce();
  });
});

const inSpace = (type: 'event' | 'resource' | 'space', title: string, space: string): ProgramTarget => ({
  type,
  cuid: title,
  slug: 'it',
  title,
  minutes: null,
  space: { cuid: space, slug: space, name: space },
});
const CHAT: ProgramTarget = { ...inSpace('space', 'Say hello', 'hello'), space_type: 'chat' };
const CALL: ProgramTarget = {
  ...inSpace('event', 'The first call', 'Live'),
  minutes: 60,
  event: {
    starts_at: new Date('2020-01-14T18:00:00Z'),
    ends_at: new Date('2020-01-14T19:00:00Z'),
    state: 'published',
    has_replay: true,
    replay: 'published',
  },
};
const VIDEO: ProgramTarget = { ...inSpace('resource', 'A talk', 'Library'), minutes: 12, resource_type: 'video' };

describe('every kind of target (#1865)', () => {
  const courseBox = () => screen.findByRole('checkbox', { name: /^🎓 Better notes|^Better notes/ });

  it('has a list for each kind, with what each one is, and counts them all', async () => {
    findTargets.mockResolvedValue(found({ courses: [COURSE], pages: [page('Read')], events: [CALL], resources: [VIDEO], spaces: [CHAT] }));
    const { user } = open();
    for (const [list, name] of [
      ['Events', 'The first call Event in Live, Replay, 1\u00A0h'],
      ['Resources', 'A talk Video in Library, 12\u00A0min'],
      ['Whole spaces', 'Say hello Chat'],
    ] as const) {
      const region = within(await screen.findByRole('region', { name: list }));
      await user.click(region.getByRole('checkbox', { name }));
    }
    await user.type(field(), 'a');
    expect(await screen.findByText('5 results')).toBeInTheDocument();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([CALL, VIDEO, CHAT]);
  });

  it('says that an event is a draft before the choice', async () => {
    const draft = { ...CALL, cuid: 'draft', title: 'A secret call', event: { ...CALL.event, state: 'draft' } } as ProgramTarget;
    findTargets.mockResolvedValue(found({ events: [CALL, draft] }));
    open();
    expect(await screen.findByRole('checkbox', { name: /^A secret call Event in Live, Draft, / })).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /^The first call/ })).not.toHaveAccessibleName(/Draft/);
  });

  it('adds a whole course as one step: its lessons are in it, and a lesson that was chosen goes', async () => {
    const { user } = open();
    await user.click(await courseButton());
    await user.click(await screen.findByRole('checkbox', { name: /Lesson 2/ }));
    expect(await courseBox()).toHaveAccessibleName(/Course, 5 lessons, 25\u00A0min/);
    await user.click(await courseBox());
    expect(screen.getByText('1 chosen')).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /Lesson 2/ })).toBeNull();
    expect(screen.getByText('You chose the whole course: its lessons are in it.')).toBeInTheDocument();
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([{ ...COURSE, type: 'course' }]);
  });

  it('offers no whole course beside one of its lessons, and no lesson beside its whole course', async () => {
    const { user, unmount } = open({ used: new Set(['notes-2']), lessonsUsedOf: new Set(['notes']) });
    await courseButton();
    expect(screen.queryByRole('checkbox', { name: /Better notes/ })).toBeNull();
    expect(screen.getByText('Some of its lessons are steps already')).toBeInTheDocument();
    unmount();

    findTargets.mockResolvedValue(found({ courses: [COURSE], pages: [lesson(2)] }));
    open({ used: new Set(['notes']) });
    await user.click(await courseButton());
    expect(await screen.findByText('The course is one step of the program: its lessons are in it.')).toBeInTheDocument();
    // Neither in the course nor among the lessons that the search found
    expect(screen.queryByRole('checkbox')).toBeNull();
  });

  it('offers no course without a lesson: nobody can do it', async () => {
    findTargets.mockResolvedValue(found({ courses: [{ ...COURSE, lessons_count: 0, minutes: null }], pages: [page('Read')] }));
    open();
    expect(await courseButton()).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /Better notes/ })).toBeNull();
    expect(screen.getByRole('checkbox', { name: /^Read/ })).toBeInTheDocument();
  });

  it('says that there are more when one kind is full', async () => {
    const spaces = Array.from({ length: MAX_PROGRAM_TARGETS_OF_A_KIND }, (_, at) => ({ ...CHAT, cuid: `s${at}`, title: `Space ${at}` }));
    findTargets.mockResolvedValue(found({ spaces: spaces.slice(1) }));
    const { unmount } = open();
    await screen.findByRole('checkbox', { name: /Space 1/ });
    expect(screen.queryByText('Type a title to find the others.')).toBeNull();
    unmount();
    findTargets.mockResolvedValue(found({ spaces }));
    open();
    expect(await screen.findByText('Type a title to find the others.')).toBeInTheDocument();
  });
});

describe('a web address', () => {
  it('asks for its title, sends no search, and becomes a step', async () => {
    const { user } = open();
    await courseButton();
    await user.click(field());
    await user.paste('example.org/spring');
    expect(screen.getByText('https://example.org/spring')).toBeInTheDocument();
    expect(addButton()).toHaveAttribute('aria-disabled', 'true');
    await user.keyboard('{Enter}');
    expect(screen.getByRole('textbox', { name: 'Title of this step' })).toHaveFocus();
    await user.keyboard('Spring{Enter}');
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([{ type: 'link', url: 'https://example.org/spring', title: 'Spring' }]);
    expect(findTargets.mock.calls.map(([, search]) => search)).toEqual(['']);
  });

  it('is never one with another scheme: the text is searched', async () => {
    const { user } = open();
    await user.click(field());
    await user.paste('javascript:alert(1)');
    await waitFor(() => expect(findTargets).toHaveBeenLastCalledWith('c1', 'javascript:alert(1)', expect.any(AbortSignal)));
    expect(screen.queryByRole('textbox', { name: 'Title of this step' })).toBeNull();
  });
});

describe('a title with a dot', () => {
  it('is searched, and the first result comes before the address', async () => {
    const { user } = open();
    await courseButton();
    await user.type(field(), 'Node.js{Enter}');
    await waitFor(() => expect(screen.getByRole('checkbox', { name: /The guide Node.js/ })).toHaveFocus());
    expect(findTargets).toHaveBeenLastCalledWith('c1', 'Node.js', expect.any(AbortSignal));
    await user.keyboard('{ArrowUp}');
    expect(screen.getByRole('button', { name: 'Add the web address Node.js' })).toHaveFocus();
    await user.keyboard('{Enter}');
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Title of this step' })).toHaveFocus());
    await user.keyboard('Node{Enter}');
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([{ type: 'link', url: 'https://node.js/', title: 'Node' }]);
  });

  it('goes to the address when nothing was found, and offers none for the page of a step', async () => {
    findTargets.mockResolvedValue(found({ courses: [], pages: [] }));
    const { user, unmount } = open();
    await user.type(field(), 'node.js{Enter}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Add the web address node.js' })).toHaveFocus());
    unmount();
    open({ replacing: 'Read the guide' });
    await user.type(screen.getByRole('textbox', { name: 'Search' }), 'node.js');
    expect(await screen.findAllByText('Nothing found')).toHaveLength(2);
    expect(screen.queryByRole('button', { name: /Add the web address/ })).toBeNull();
  });
});

describe('an address of this community', () => {
  const at = (path: string) => `${window.location.origin}/community/${path}`;
  const paste = async (address: string, props: Partial<StepPickerProps> = {}) => {
    const { user } = open(props);
    await waitFor(() => expect(findTargets).toHaveBeenCalled());
    await user.click(screen.getByRole('textbox', { name: /^Search/ }));
    await user.paste(address);
    return user;
  };

  it('is the page behind it, and not a link', async () => {
    targetsAt.mockResolvedValue(found({ courses: [], pages: [page('Why notes are lost')] }));
    const user = await paste(at('tests/space/guides/page/why?from=mail#start'));
    await user.click(await screen.findByRole('checkbox', { name: /Why notes are lost/ }));
    expect(targetsAt).toHaveBeenCalledExactlyOnceWith('c1', { space: 'guides', page: 'why' }, expect.any(AbortSignal));
    expect(screen.queryByRole('textbox', { name: 'Title of this step' })).toBeNull();
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([page('Why notes are lost')]);
  });

  it('is the course behind it, also for another page of a step', async () => {
    targetsAt.mockResolvedValue(found({ courses: [COURSE], pages: [] }));
    const user = await paste(at('tests/space/notes'), { replacing: 'Read the guide' });
    await waitFor(() => expect(targetsAt).toHaveBeenCalledExactlyOnceWith('c1', { space: 'notes' }, expect.any(AbortSignal)));
    await user.click(await courseButton());
    await user.click(await screen.findByRole('button', { name: /Lesson 2/ }));
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([lesson(2)]);
  });

  it('says one thing for a page that this person cannot open and for one that is not there', async () => {
    targetsAt.mockResolvedValue(no(404, 'Not found'));
    await paste(at('tests/space/guides/page/secret'));
    expect(await screen.findByRole('alert')).toHaveTextContent('Nothing that you can open matches');
    // Not the count of the list before
    expect(screen.queryByText(/result/)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();
    expect(screen.queryByRole('textbox', { name: 'Title of this step' })).toBeNull();
  });

  it('is the event, the resource or the whole space behind it (#1865)', async () => {
    targetsAt.mockResolvedValue(found({ spaces: [CHAT] }));
    const user = await paste(at('tests/space/hello'));
    await user.click(await screen.findByRole('checkbox', { name: 'Say hello Chat' }));
    expect(targetsAt).toHaveBeenLastCalledWith('c1', { space: 'hello' }, expect.any(AbortSignal));
    targetsAt.mockResolvedValue(found({ events: [CALL] }));
    await user.clear(field());
    await user.paste(at('tests/space/live/event/the-call'));
    await user.click(await screen.findByRole('checkbox', { name: /The first call/ }));
    expect(targetsAt).toHaveBeenLastCalledWith('c1', { space: 'live', event: 'the-call' }, expect.any(AbortSignal));
    await user.click(addButton());
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([CHAT, CALL]);
  });

  it.each([at('other/space/guides/page/why'), at('tests/members'), 'https://example.com/community/tests/space/guides'])(
    'is not %s: that is a link',
    async (address) => {
      await paste(address);
      expect(await screen.findByRole('textbox', { name: 'Title of this step' })).toBeInTheDocument();
      expect(targetsAt).not.toHaveBeenCalled();
    },
  );
});

describe('answers that are late, and answers that do not come', () => {
  it('never shows an older answer over a newer one', async () => {
    const answers = new Map<string, (found: ApiResult<ProgramTargets>) => void>();
    findTargets.mockImplementation((_community, search) => new Promise((resolve) => answers.set(search, resolve)));
    const { user } = open();
    await user.type(field(), 'a');
    await waitFor(() => expect(answers.has('a')).toBe(true));
    await user.type(field(), 'b');
    await waitFor(() => expect(answers.has('ab')).toBe(true));
    await act(async () => answers.get('ab')?.(found({ courses: [], pages: [page('New')] })));
    await act(async () => answers.get('a')?.(found({ courses: [], pages: [page('Old')] })));
    expect(screen.getByRole('checkbox', { name: /New/ })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /Old/ })).toBeNull();
  });

  it('goes to the first result when Enter came before the answer', async () => {
    const { user } = open();
    await courseButton();
    await user.type(field(), 'notes{Enter}');
    expect(field()).toHaveFocus();
    await waitFor(() => expect(screen.getByRole('checkbox', { name: /The guide notes/ })).toHaveFocus());
    await user.keyboard('{ArrowUp}');
    expect(field()).toHaveFocus();
  });

  it('cuts a long text between two characters, never in one', async () => {
    const { user } = open();
    await user.click(field());
    await user.paste('🌱'.repeat(101));
    await waitFor(() => expect(findTargets).toHaveBeenLastCalledWith('c1', '🌱'.repeat(100), expect.any(AbortSignal)));
  });

  it('says that the search did not work, keeps the choice, and tries again', async () => {
    const { user } = open();
    await user.click(await screen.findByRole('checkbox', { name: /The guide/ }));
    findTargets.mockResolvedValueOnce(no(0));
    await user.type(field(), 'x');
    expect(await screen.findByRole('alert')).toHaveTextContent('No connection. What you chose stays.');
    expect(screen.getByText('1 chosen')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Try again' }));
    expect(field()).toHaveFocus();
    expect(await screen.findByRole('checkbox', { name: /The guide x/ })).toBeInTheDocument();
  });

  it.each([
    [404, 'This course is not there any more, or you can no longer open it.', false],
    [403, 'This course is not there any more, or you can no longer open it.', false],
    [500, 'The lessons did not load.', true],
    [0, 'No connection. What you chose stays.', true],
  ])('says why a course does not open (%i), without a word of it', async (code, words, canRetry) => {
    targetCourse.mockResolvedValueOnce(no(code, 'Words of the server'));
    const { user } = open();
    await user.click(await courseButton());
    expect(await screen.findByRole('alert')).toHaveTextContent(words);
    expect(screen.queryByText('Words of the server')).toBeNull();
    const again = screen.queryByRole('button', { name: 'Try again' });
    expect(again !== null).toBe(canRetry);
    if (again) {
      await user.click(again);
      expect(await screen.findByRole('list', { name: 'Start' })).toBeInTheDocument();
      expect(await courseButton()).toHaveFocus();
    }
  });

  it('says that nothing is there yet, or that nothing was found', async () => {
    findTargets.mockResolvedValue(found({ courses: [], pages: [] }));
    const { user } = open();
    expect(await screen.findByText('There is nothing that you can open yet')).toBeInTheDocument();
    await user.type(field(), 'zebra');
    expect(await screen.findAllByText('Nothing found')).toHaveLength(2);
  });
});

describe('another page for a step', () => {
  it('is one choice, and the choice is the answer', async () => {
    const { user } = open({ replacing: 'Read the guide', used: new Set(['notes-1']) });
    expect(screen.getByRole('dialog', { name: 'Choose another target' })).toHaveAccessibleDescription('In the place of: Read the guide');
    await user.click(await courseButton());
    expect(await screen.findByRole('button', { name: /Lesson 2/ })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /Lesson 1/ })).toBeNull();
    await user.click(screen.getByRole('button', { name: /Lesson 2/ }));
    expect(onAdd).toHaveBeenCalledExactlyOnceWith([lesson(2)]);
  });
});
