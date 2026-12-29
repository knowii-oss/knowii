import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { sentenceText } from '@/test-utils/sentence-text';
import { AudienceNotice } from './AudienceNotice';
import type { Readers } from './readers';
import type { AudienceOptions } from './readers-words';
import { chatPlaceholder } from './readers-words';

const NAME = 'Balcony Garden';
const readers = (who: Readers['who'], more: Partial<Readers> = {}): Readers => ({
  who,
  community: NAME,
  anyoneCanJoin: false,
  free: null,
  ...more,
});
const open = { anyoneCanJoin: true };
const INTERNET = 'Anyone on the internet can read this, with your name.';
const MEMBERS = 'Every member of Balcony Garden can read this.';

describe('the sentence on who reads a text (#1581)', () => {
  it.each<[string, Readers, AudienceOptions]>([
    ['Only you can read this.', readers('only_you'), {}],
    [MEMBERS, readers('members'), {}],
    ['Every member of Balcony Garden can read this, and anyone can join.', readers('members', open), {}],
    ['Only members with access to this space can read this.', readers('access'), {}],
    [INTERNET, readers('internet'), {}],
    ['Anyone with an account can read this, not only members.', readers('accounts'), {}],
    ['Only the team and members who answered the quiz can read this.', readers('after_quiz'), {}],
    ['Every member of Balcony Garden can read this lesson.', readers('members', { free: 'lesson' }), {}],
    ['Every member of Balcony Garden can read this lesson, and anyone can join.', readers('members', { ...open, free: 'lesson' }), {}],
    ['Every member of Balcony Garden can read this page.', readers('members', { free: 'page' }), {}],
    ['Every member of Balcony Garden can read this page, and anyone can join.', readers('members', { ...open, free: 'page' }), {}],
    // A draft of an event
    ['Only you can read this.', readers('only_you'), { oncePublished: true }],
    ['Once published, every member of Balcony Garden can read this.', readers('members'), { oncePublished: true }],
    [
      'Once published, every member of Balcony Garden can read this, and anyone can join.',
      readers('members', open),
      { oncePublished: true },
    ],
    ['Once published, only members with access to this space can read this.', readers('access'), { oncePublished: true }],
    ['Once published, anyone on the internet can read this, with your name.', readers('internet'), { oncePublished: true }],
    // The page shows the host of an event, not the person who writes for them
    ['Anyone on the internet can read this.', readers('internet'), { underAnotherName: true }],
    ['Once published, anyone on the internet can read this.', readers('internet'), { oncePublished: true, underAnotherName: true }],
    [MEMBERS, readers('members'), { underAnotherName: true }],
  ])('%s', (words, who, options) => {
    render(<AudienceNotice id="line" readers={who} {...options} />);
    const line = document.getElementById('line') as HTMLElement;
    expect(line).toHaveTextContent(new RegExp(`^${words.replaceAll('.', '\\.')}$`));
    // The globe marks what people outside the community read, and nothing else
    expect(line.querySelector('svg') !== null).toBe(['internet', 'accounts'].includes(who.who));
    // The name of the community takes its direction from its own letters
    expect(Array.from(line.querySelectorAll('[dir="auto"]'), (name) => name.textContent)).toEqual(words.includes(NAME) ? [NAME] : []);
  });

  it('has no line while the readers are not known, and keeps the region that says a later one', () => {
    render(<AudienceNotice id="line" readers={null} />);
    expect(document.getElementById('line')).toBeNull();
    expect(screen.getByRole('status')).toBeEmptyDOMElement();
    // The words are at the field already: not two times on the screen, and the globe is for the eyes
    expect(screen.getByRole('status')).toHaveClass('sr-only');
  });

  it('has a globe for the eyes only', () => {
    render(<AudienceNotice id="line" readers={readers('internet')} />);
    expect(document.querySelector('#line svg')).toHaveAttribute('aria-hidden', 'true');
  });

  it('is for a screen reader only in a chat whose empty field says it', () => {
    render(<AudienceNotice id="line" readers={readers('members')} hidden />);
    expect(document.getElementById('line')).toHaveClass('sr-only');
  });

  it.each<[string, Readers | null]>([
    ['Write a note to yourself', readers('only_you')],
    ['Write to all members', readers('members')],
    ['Write to all members', readers('members', open)],
    ['Write to members with access', readers('access')],
    ['Write a message', readers('accounts')],
    ['Write a message', null],
  ])('has its words in the empty field of a chat: %s', (words, who) => {
    expect(chatPlaceholder(who)).toBe(words);
  });

  it('never stands on one screen with the words of the space form, which say the same to a manager', () => {
    const form = readFileSync(`${import.meta.dirname}/SpaceDialog.tsx`, 'utf8');
    expect(form).toContain('PUBLIC_SPACE_FORM_WARNING');
    expect(form).not.toContain('AudienceNotice');
  });
});

describe('a space that gets other readers while a person writes', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  // The field of a comment, the one of a reply under it, and a dialog whose button is outside its form
  const page = (who: Readers | null) => (
    <>
      <form>
        <AudienceNotice id="comment" readers={who} />
        <textarea aria-label="Comment" />
      </form>
      <form>
        <AudienceNotice id="reply" readers={who?.who === 'internet' ? who : null} />
        <textarea aria-label="Reply" />
      </form>
      <div role="dialog" aria-label="Post">
        <form>
          <AudienceNotice id="post" readers={who} />
        </form>
        <button type="button">Publish</button>
      </div>
      <button type="button">Elsewhere</button>
    </>
  );
  const said = () => screen.getAllByRole('status').flatMap((region) => region.textContent || []);

  it.each([
    ['the field of the comment', () => screen.getByRole('textbox', { name: 'Comment' })],
    ['the field of the reply', () => screen.getByRole('textbox', { name: 'Reply' })],
    ['the button of the dialog', () => screen.getByRole('button', { name: 'Publish' })],
  ])('says it one time, where the person writes: %s', (_place, focused) => {
    const { rerender } = render(page(readers('members')));
    expect(said()).toEqual([]);
    act(() => focused().focus());
    rerender(page(readers('internet')));
    expect(document.getElementById('comment')).toHaveTextContent(INTERNET);
    expect(document.getElementById('reply')).toHaveTextContent(INTERNET);
    expect(said()).toEqual([INTERNET]);
    // The page loads the same answer again (a new live connection)
    rerender(page(readers('internet')));
    act(() => vi.advanceTimersByTime(4_900));
    expect(said()).toEqual([INTERNET]);
    act(() => vi.advanceTimersByTime(200));
    expect(said()).toEqual([]);
    rerender(page(readers('internet')));
    expect(said()).toEqual([]);
  });

  it('says nothing to a person who does not write there: the field says it when they come to it', () => {
    const { rerender } = render(page(readers('members')));
    act(() => screen.getByRole('button', { name: 'Elsewhere' }).focus());
    rerender(page(readers('internet')));
    expect(said()).toEqual([]);
    expect(document.getElementById('comment')).toHaveTextContent(INTERNET);
  });

  it('says nothing when the form opens with the focus in it: the field says it', () => {
    render(
      <form>
        <AudienceNotice id="line" readers={readers('internet')} />
        <textarea aria-label="Text" autoFocus />
      </form>,
    );
    expect(screen.getByRole('textbox')).toHaveFocus();
    expect(said()).toEqual([]);
  });

  it('says each change for its whole time, also the change back', () => {
    const { rerender } = render(page(readers('members')));
    act(() => screen.getByRole('textbox', { name: 'Comment' }).focus());
    rerender(page(readers('internet')));
    act(() => vi.advanceTimersByTime(3_000));
    rerender(page(readers('members')));
    expect(said()).toEqual([MEMBERS]);
    act(() => vi.advanceTimersByTime(4_900));
    expect(said()).toEqual([MEMBERS]);
    act(() => vi.advanceTimersByTime(200));
    expect(said()).toEqual([]);
  });

  it('says nothing more to a person who left the form before the next change', () => {
    const { rerender } = render(page(readers('members')));
    act(() => screen.getByRole('textbox', { name: 'Comment' }).focus());
    rerender(page(readers('internet')));
    act(() => screen.getByRole('button', { name: 'Elsewhere' }).focus());
    rerender(page(readers('access')));
    expect(said()).toEqual([]);
  });

  it('says that a lesson is free now', () => {
    const { rerender } = render(page(readers('members')));
    act(() => screen.getByRole('textbox', { name: 'Comment' }).focus());
    rerender(page(readers('members', { free: 'lesson' })));
    expect(said()).toEqual(['Every member of Balcony Garden can read this lesson.']);
  });

  it('says that anyone can join now, and not that the community has a new name', () => {
    const { rerender } = render(page(readers('members')));
    act(() => screen.getByRole('textbox', { name: 'Comment' }).focus());
    rerender(page(readers('members', { community: 'Roof Garden' })));
    expect(screen.getAllByText(sentenceText('Every member of Roof Garden can read this.'))).toHaveLength(2);
    expect(said()).toEqual([]);
    rerender(page(readers('members', { community: 'Roof Garden', ...open })));
    expect(said()).toEqual(['Every member of Roof Garden can read this, and anyone can join.']);
    // The line goes, and nothing old is said again when it comes back
    rerender(page(null));
    expect(said()).toEqual([]);
  });
});
