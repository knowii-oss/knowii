import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type {
  AccessGroup,
  Author,
  Comment,
  Community,
  CommunityMember,
  CourseMaterial,
  MemberTag,
  ModerationCase,
  Paginated,
  Space,
  SpaceGroup,
} from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { AccessGroupsManager } from '@/Components/Communities/AccessGroupsManager';
import { CommunityMembersManager } from '@/Components/Communities/CommunityMembersManager';
import CreateCommunityDialog from '@/Components/Communities/CreateCommunityDialog';
import { MemberTagsManager } from '@/Components/Communities/MemberTagsManager';
import { UpdateCommunityForm } from '@/Components/Communities/UpdateCommunityForm';
import { EventForm } from '@/Components/Events/EventForm';
import { InviteLinkFormDialog } from '@/Components/InviteLinks/InviteLinkFormDialog';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { ModerationDecisionForm } from '@/Components/Moderation/ModerationDecisionForm';
import { PostComposer } from '@/Components/Posts/PostComposer';
import type { ReportDialogProps } from '@/Components/Reports/ReportDialog';
import { ReportDialog } from '@/Components/Reports/ReportDialog';
import { CreateResourceDialog } from '@/Components/Resources/CreateResourceDialog';
import { CourseMaterials } from '@/Components/SpacePages/CourseMaterials';
import { PageEditor } from '@/Components/SpacePages/PageEditor';
import { QuizEditor } from '@/Components/SpacePages/QuizEditor';
import { FirstSpaceDialog } from '@/Components/Spaces/FirstSpaceDialog';
import { SpaceDialog } from '@/Components/Spaces/SpaceDialog';
import { SpaceGroupDialog } from '@/Components/Spaces/SpaceGroupDialog';
import { Toaster } from '@/Components/ui';
import TransferOwnershipForm from '@/Pages/Communities/Partials/TransferOwnershipForm';
import { chooseInMenu } from '@/test-utils/content-menu';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { write as writeIn } from '@/test-utils/write';

/*
 * Each form of the API client says a refusal ONCE, at its field or beside the form, keeps what the person wrote, and sends it again at
 * the next press (#1595). A new form gets a row here.
 */

vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@inertiajs/react', () => ({
  router: { on: () => () => undefined, visit: vi.fn(), reload: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'ada1' } }, legalPages: [], oidc: null }, url: '/' }),
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));

const communities = knowiiApiClient.communities;
const nothing = () => undefined;
const closed = vi.fn();
const now = new Date('2026-12-20T09:00:00Z');

const SPACE_GROUPS = [{ cuid: 'sg1', name: 'Start', position: 1 }] as SpaceGroup[];
const page = <T,>(items: T[]): Paginated<T> => ({
  items,
  pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
});
const group: AccessGroup = {
  cuid: 'g1',
  name: 'Paid members',
  description: '',
  members_count: 1,
  spaces_count: 2,
  for_new_members: false,
  created_at: '',
  space_groups: [],
};
const alan: CommunityMember = {
  cuid: 'a',
  name: 'Alan',
  username: 'alan',
  headline: '',
  role: 'admin',
  member_since: '2026-11-01T10:00:00.000000Z',
  tags: [],
  in_member_list: true,
};
const comment: Comment = {
  cuid: 'c1',
  body: 'First',
  body_html: '<p>First</p>',
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'ada1', name: 'Ada', username: 'ada' },
  parent_cuid: null,
  replies: [],
  created_at: now,
  updated_at: now,
};
const moderationCase: ModerationCase = {
  cuid: 'm1',
  item_kind: 'post',
  item_cuid: 'p1',
  source: 'report',
  status: 'open',
  space: { cuid: 's1', slug: 'general', name: 'General' },
  author: { cuid: 'u9', name: 'Bruno Author', username: 'bruno', avatar_url: null },
  content_title: 'A loud post',
  excerpt: 'Buy now',
  reports_count: 1,
  reasons: ['spam'],
  result: 'Open',
  content_action: null,
  member_removed: false,
  ground: null,
  note: null,
  decided_by: null,
  decided_at: null,
  closed_at: null,
  created_at: now,
  content_copy: 'Buy now',
  content_copied_at: now,
  current: { is_marker: false, title: 'A loud post', copy: 'Buy now', changed: false, url: '/post', replies_count: 0 },
  reports: [],
  earlier_decisions: [],
  held: false,
  can_remove_member: false,
  next_case_cuid: null,
};

const show = (form: ReactNode) =>
  render(
    <AppDataProvider>
      {form}
      <Toaster />
    </AppDataProvider>,
    { wrapper: WithModerationRules },
  );
// The last one: the field of an open dialog comes after the page
const field = async (label: string | RegExp) =>
  (await screen.findAllByLabelText<HTMLInputElement>(label, { selector: 'input, textarea' })).at(-1) as HTMLInputElement;
const write = async (label: string | RegExp, words: string) => writeIn(await field(label), words);
// The list closes, and gives the focus back to its field in a later frame. On a fast machine the test would type before that
const choiceEnds = async () => {
  await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument());
  await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
};
const press = async (name: string) => userEvent.click(await screen.findByRole('button', { name }));

const comments = (
  <CommentSection
    readers={null}
    community={{ cuid: 'c', name: 'Tests', slug: 'tests', visibility: 'private', join_policy: 'open', is_member: true } as Community}
    subject={{ communityCuid: 'c', spaceCuid: 's', postCuid: 'p' }}
    initialComments={[comment]}
    currentUserCuid="ada1"
    canComment
    canModerate={false}
    onCountChange={nothing}
  />
);

interface Form {
  /** The call that the server refuses */
  call: () => { mockResolvedValue: (value: never) => { mock: { calls: unknown[] } }; mockReturnValue: (value: never) => unknown };
  /** Shows the form and writes in it */
  open: () => Promise<void>;
  button: string;
  /** The fields of the server whose error the form shows, and a control with the words that stay */
  refused: string[];
  /** Fields of the server that this form does not show */
  hidden?: string[];
  label: string | RegExp;
  words: string;
}

const FORMS: Record<string, Form> = {
  'a new post': {
    call: () => vi.spyOn(communities.posts, 'create'),
    open: async () => {
      show(
        <PostComposer
          readers={null}
          open
          communityCuid="c"
          spaceCuid="s"
          spaceName="Talk"
          canModerate={false}
          onClose={closed}
          onSaved={nothing}
        />,
      );
      await write('Title', 'Field notes');
      await writeIn(document.querySelector('#post-body') as HTMLElement, 'What I saw');
    },
    button: 'Publish',
    refused: ['title', 'body'],
    label: 'Title',
    words: 'Field notes',
  },
  'a new page': {
    call: () => vi.spyOn(communities.pages, 'create'),
    open: async () => {
      show(
        <PageEditor
          readers={null}
          open
          communityCuid="c"
          spaceCuid="s"
          spaceName="Guides"
          mode="page"
          onClose={closed}
          onSaved={nothing}
        />,
      );
      await write('Title', 'Field notes');
      await writeIn(document.querySelector('#page-body') as HTMLElement, 'What I saw');
    },
    button: 'Create',
    refused: ['title', 'body'],
    hidden: ['video_url'],
    label: 'Title',
    words: 'Field notes',
  },
  'a new lesson': {
    call: () => vi.spyOn(communities.pages, 'create'),
    open: async () => {
      show(
        <PageEditor
          readers={null}
          open
          communityCuid="c"
          spaceCuid="s"
          spaceName="Course"
          mode="lesson"
          onClose={closed}
          onSaved={nothing}
        />,
      );
      await write('Title', 'Field notes');
      await writeIn(document.querySelector('#page-body') as HTMLElement, 'What I saw');
      await write(/^Video/, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');
    },
    button: 'Create',
    refused: ['video_url', 'title', 'body'],
    label: /^Video/,
    words: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
  },
  'a new section, whose form shows no text': {
    call: () => vi.spyOn(communities.pages, 'create'),
    open: async () => {
      show(
        <PageEditor
          readers={null}
          open
          communityCuid="c"
          spaceCuid="s"
          spaceName="Course"
          mode="section"
          onClose={closed}
          onSaved={nothing}
        />,
      );
      await write('Title', 'Basics');
    },
    button: 'Create',
    refused: ['title'],
    hidden: ['body', 'video_url'],
    label: 'Title',
    words: 'Basics',
  },
  'a quiz': {
    call: () => vi.spyOn(communities.quizzes, 'save'),
    open: async () => {
      show(<QuizEditor open communityCuid="c" spaceCuid="s" pageCuid="p" quiz={null} onClose={closed} onChanged={nothing} />);
      await write('Question', 'What is 2 + 2?');
      await write('Choice 1 of question 1', 'Three');
      await write('Choice 2 of question 1', 'Four');
      await userEvent.click(screen.getByRole('radio', { name: 'Choice 2 is correct' }));
    },
    button: 'Save',
    refused: ['questions.0.prompt'],
    label: 'Question',
    words: 'What is 2 + 2?',
  },
  'a new space': {
    call: () => vi.spyOn(communities.spaces, 'create'),
    open: async () => {
      show(
        <SpaceDialog open communityCuid="c" spaceGroups={SPACE_GROUPS} defaultSpaceGroupCuid="sg1" onClose={closed} onSaved={nothing} />,
      );
      await write('Name', 'Lounge');
    },
    button: 'Create',
    refused: ['name'],
    // The form of a space for every member
    hidden: ['access_groups', 'url'],
    label: 'Name',
    words: 'Lounge',
  },
  'a new link space': {
    call: () => vi.spyOn(communities.spaces, 'create'),
    open: async () => {
      show(
        <SpaceDialog open communityCuid="c" spaceGroups={SPACE_GROUPS} defaultSpaceGroupCuid="sg1" onClose={closed} onSaved={nothing} />,
      );
      await write('Name', 'Our shop');
      await userEvent.click(await screen.findByRole('button', { name: /^Type/ }));
      await userEvent.click(await screen.findByRole('option', { name: /^Link/ }));
      await write('Address of the page', 'https://example.com/shop');
    },
    button: 'Create',
    refused: ['name', 'url'],
    label: 'Name',
    words: 'Our shop',
  },
  'a new space group': {
    call: () => vi.spyOn(communities.spaceGroups, 'create'),
    open: async () => {
      show(<SpaceGroupDialog open communityCuid="c" onClose={closed} onSaved={nothing} />);
      await write('Name', 'Courses');
    },
    button: 'Create',
    refused: ['name'],
    label: 'Name',
    words: 'Courses',
  },
  'the first space': {
    call: () => vi.spyOn(communities.spaces, 'create'),
    open: async () => {
      show(
        <FirstSpaceDialog
          open
          communityCuid="c"
          personal={false}
          spaceHref={(space) => space.slug}
          onClose={closed}
          onRefusedByPlan={vi.fn()}
        />,
      );
      await userEvent.clear(await field('Name'));
      await write('Name', 'Lounge');
    },
    button: 'Add the space',
    refused: ['name'],
    label: 'Name',
    words: 'Lounge',
  },
  'a new resource': {
    call: () => vi.spyOn(knowiiApiClient.resources, 'create'),
    open: async () => {
      const space = { cuid: 's', name: 'Links', slug: 'links', type: 'resources' } as Space;
      show(<CreateResourceDialog readers={null} open communityCuid="c" space={space} onClose={closed} onResourceCreated={nothing} />);
      await write('Link', 'https://example.com/article');
    },
    button: 'Add',
    refused: ['url'],
    label: 'Link',
    words: 'https://example.com/article',
  },
  'a new conversation': {
    call: () => vi.spyOn(communities.conversations, 'start'),
    open: async () => {
      const bruno: Author = { cuid: 'u9', name: 'Bruno', username: 'bruno', avatar_url: null };
      show(
        <NewConversationDialog
          open
          communityCuid="c"
          currentUserCuid="ada1"
          initialMembers={[bruno]}
          onClose={closed}
          onStarted={nothing}
        />,
      );
      await write('Message', 'Hello Bruno');
    },
    button: 'Send',
    refused: ['body', 'participant_cuids.0'],
    label: 'Message',
    words: 'Hello Bruno',
  },
  'a new community': {
    call: () => vi.spyOn(communities, 'create'),
    open: async () => {
      show(<CreateCommunityDialog visible onHide={closed} onCommunityCreated={nothing} />);
      await write('Name', 'Gardeners');
      await screen.findByText('This name is available.');
    },
    button: 'Create the community',
    refused: ['name', 'description'],
    label: 'Name',
    words: 'Gardeners',
  },
  'an invitation': {
    call: () => vi.spyOn(communities.invitations, 'create'),
    open: async () => {
      const permissions = { canAddCommunityMembers: true, canUpdateCommunityMembers: true, canRemoveCommunityMembers: true };
      show(
        <CommunityMembersManager communityCuid="c" communitySlug="tests" currentRole="owner" permissions={permissions} refreshKey={0} />,
      );
      await write('Invite by email', 'grace@example.com');
    },
    button: 'Invite',
    refused: ['email', 'role', 'access_groups.0'],
    label: 'Invite by email',
    words: 'grace@example.com',
  },
  'a new access group': {
    call: () => vi.spyOn(communities.accessGroups, 'create'),
    open: async () => {
      show(<AccessGroupsManager communityCuid="c" permissions={GROUP_RIGHTS} />);
      await userEvent.type(within(await screen.findByRole('form', { name: 'Create an access group' })).getByLabelText(/^Name/), 'Alumni');
    },
    button: 'Create',
    refused: ['name'],
    label: /^Name/,
    words: 'Alumni',
  },
  'an access group that changes': {
    call: () => vi.spyOn(communities.accessGroups, 'update'),
    open: async () => {
      show(<AccessGroupsManager communityCuid="c" permissions={GROUP_RIGHTS} />);
      await press('Edit Paid members');
      const dialog = within(await screen.findByRole('dialog'));
      await userEvent.type(dialog.getByLabelText(/^Name/), ' of 2026');
    },
    button: 'Save',
    refused: ['name'],
    label: /^Name/,
    words: 'Paid members of 2026',
  },
  'the entitlement rules of a group': {
    call: () => vi.spyOn(communities.accessGroups.rules, 'set'),
    open: async () => {
      show(<AccessGroupsManager communityCuid="c" permissions={{ ...GROUP_RIGHTS, canManageEntitlementRules: true }} />);
      await press('Entitlement rules of Paid members');
      await write(/^Product codes from/, 'course.paid');
    },
    button: 'Save',
    refused: ['keys', 'keys.0'],
    label: /^Product codes from/,
    words: 'course.paid',
  },
  'a new member tag': {
    call: () => vi.spyOn(communities.memberTags, 'create'),
    open: async () => {
      show(<MemberTagsManager communityCuid="c" permissions={{ canManageMemberTags: true }} />);
      await write('Name', 'Speaker');
    },
    button: 'Create the tag',
    refused: ['name'],
    hidden: ['color', 'visibility'],
    label: 'Name',
    words: 'Speaker',
  },
  'a member tag that changes': {
    call: () => vi.spyOn(communities.memberTags, 'update'),
    open: async () => {
      show(<MemberTagsManager communityCuid="c" permissions={{ canManageMemberTags: true }} />);
      await press('Edit Founder');
      await userEvent.type(within(await screen.findByRole('dialog')).getByLabelText('Name'), ' of 2026');
    },
    button: 'Save',
    refused: ['name'],
    hidden: ['color', 'visibility'],
    label: 'Name',
    words: 'Founder of 2026',
  },
  'an invite link': {
    call: () => vi.spyOn(communities.inviteLinks, 'create'),
    open: async () => {
      show(
        <InviteLinkFormDialog
          communityCuid="c"
          open
          link={null}
          accessGroups={[]}
          memberTags={[]}
          canGiveAccessGroups
          canGiveMemberTags
          onClose={closed}
          onSaved={nothing}
        />,
      );
      await write('Name', 'Autumn fair');
    },
    button: 'Create the link',
    refused: ['name', 'max_uses', 'expires_at', 'access_groups', 'access_days', 'member_tags'],
    label: 'Name',
    words: 'Autumn fair',
  },
  'the details of a community': {
    call: () => vi.spyOn(communities, 'update'),
    open: async () => {
      show(<UpdateCommunityForm community={COMMUNITY} />);
      await write('Description', 'We plant trees');
    },
    button: 'Save',
    refused: ['description', 'name', 'visibility'],
    label: 'Description',
    words: 'We plant trees',
  },
  'a report': {
    call: () => vi.spyOn(communities.reports, 'send'),
    open: async () => {
      show(
        <ReportDialog
          open
          community={COMMUNITY}
          target={{ kind: 'post', cuid: 'p1', author: { name: 'Bruno', username: 'bruno' } } as ReportDialogProps['target']}
          operator={{ name: 'Grove', contact: 'help@example.com' }}
          onClose={closed}
          onAfterClose={nothing}
          onSent={nothing}
        />,
      );
      await userEvent.click(await screen.findByRole('radio', { name: 'Spam' }));
      await write('What should the team know?', 'The same link each day');
    },
    button: 'Send report',
    refused: ['text', 'reason'],
    // The box of this field shows for an illegal content only
    hidden: ['good_faith'],
    label: 'What should the team know?',
    words: 'The same link each day',
  },
  'a new owner': {
    call: () => vi.spyOn(communities, 'askNewOwner'),
    open: async () => {
      show(<TransferOwnershipForm communityCuid="c" communityName="Tests" offer={null} onChanged={nothing} twoFactor={false} />);
      await press('Ask a member');
      await userEvent.click(await screen.findByRole('combobox', { name: /New owner/ }));
      await userEvent.click(await screen.findByRole('option', { name: /^Alan/ }));
      await choiceEnds();
      await write('Your password, to confirm', 'secret');
    },
    button: 'Send the question',
    refused: ['password'],
    label: 'Your password, to confirm',
    words: 'secret',
  },
  'a decision on a report': {
    call: () => vi.spyOn(communities.moderationCases, 'decide'),
    open: async () => {
      show(
        <ModerationDecisionForm
          moderationCase={moderationCase}
          communityCuid="c"
          communityName="Tests"
          contactEmail="help@example.com"
          onDecided={nothing}
          onStale={nothing}
        />,
      );
      await userEvent.click(screen.getByRole('radio', { name: 'Remove the post' }));
      await userEvent.click(screen.getByRole('button', { name: /Which rule does it break\?/ }));
      await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
      await write(/Note to Bruno Author/, 'Too many links');
    },
    button: 'Save decision',
    refused: ['note'],
    label: /Note to Bruno Author/,
    words: 'Too many links',
  },
  'a new event': {
    call: () => vi.spyOn(communities.events, 'create'),
    open: async () => {
      show(
        <EventForm
          community={COMMUNITY}
          space={{ cuid: 's', name: 'Office hours', slug: 'office-hours', type: 'events' } as Space}
          event={null}
          timeZones={['UTC']}
          rooms={{ max_people: 12, longest_minutes: 220, own_people: null }}
          permissions={{ canNotifyNow: false, canManageAllEvents: false, canChooseHost: false }}
          currentUser={{ cuid: 'ada1', name: 'Ada', username: 'ada', avatar_url: null }}
        />,
      );
      await write('Title', 'Weekly review');
      fireEvent.change(await field('Start date'), { target: { value: '2027-01-20' } });
      fireEvent.change(await field('Start time'), { target: { value: '17:00' } });
      fireEvent.change(await field('End time'), { target: { value: '18:00' } });
    },
    button: 'Publish',
    refused: ['title', 'body', 'starts_at', 'ends_at', 'time_zone', 'place', 'capacity', 'cover_upload_cuid', 'cover_alt'],
    // The event is in a live room, it is not over, and a member is its host
    hidden: ['has_room', 'meeting_url', 'notes', 'host_cuid'],
    label: 'Title',
    words: 'Weekly review',
  },
  'a new material, a link': {
    call: () => vi.spyOn(communities.materials, 'addLink'),
    open: async () => {
      show(<CourseMaterials communityCuid="c" spaceCuid="s" targets={[{ pageCuid: null }]} canManage />);
      await press('Add a material');
      await userEvent.click(await screen.findByRole('radio', { name: 'Link' }));
      await write('Title', 'Reading list');
      await write('Address', 'https://example.com/list');
    },
    button: 'Add',
    refused: ['title', 'url'],
    hidden: ['file'],
    label: 'Title',
    words: 'Reading list',
  },
  'a new material, a file': {
    call: () => vi.spyOn(communities.materials, 'addFile'),
    open: async () => {
      show(<CourseMaterials communityCuid="c" spaceCuid="s" targets={[{ pageCuid: null }]} canManage />);
      await press('Add a material');
      await userEvent.upload(await field('File'), new File(['%PDF-1.4'], 'Workbook.pdf', { type: 'application/pdf' }));
    },
    button: 'Add',
    refused: ['title', 'file'],
    hidden: ['url'],
    label: 'Title',
    words: 'Workbook',
  },
  'a material that changes': {
    call: () => vi.spyOn(communities.materials, 'update'),
    open: async () => {
      show(<CourseMaterials communityCuid="c" spaceCuid="s" targets={[{ pageCuid: null }]} canManage />);
      await press('Edit "Cheat sheet"');
      await write('Title', ' of 2026');
    },
    button: 'Save',
    refused: ['title'],
    // A file has no address to change
    hidden: ['url'],
    label: 'Title',
    words: 'Cheat sheet of 2026',
  },
  'a new comment': {
    call: () => vi.spyOn(communities.comments, 'create'),
    open: async () => {
      show(comments);
      await write('Write a comment', 'I agree');
    },
    button: 'Comment',
    refused: ['body'],
    label: 'Write a comment',
    words: 'I agree',
  },
  'a reply': {
    call: () => vi.spyOn(communities.comments, 'create'),
    open: async () => {
      show(comments);
      await press('Reply to Ada');
      await userEvent.type(document.activeElement as HTMLElement, 'I agree');
    },
    button: 'Reply',
    refused: ['body'],
    label: /^Reply to/,
    words: 'I agree',
  },
  'a comment that changes': {
    call: () => vi.spyOn(communities.comments, 'update'),
    open: async () => {
      show(comments);
      await chooseInMenu('the comment by Ada', 'Edit');
      await write('Edit your comment', ', and more');
    },
    button: 'Save',
    refused: ['body'],
    label: 'Edit your comment',
    words: 'First, and more',
  },
};

const COMMUNITY = {
  cuid: 'c',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'private',
  join_policy: 'open',
  is_member: true,
} as Community;
const TAG: MemberTag = { cuid: 't1', name: 'Founder', color: 'gray', visibility: 'managers', members_count: 0, created_at: '' };

const MATERIAL: CourseMaterial = {
  cuid: 'f1',
  kind: 'file',
  title: 'Cheat sheet',
  position: 0,
  page_cuid: null,
  url: null,
  file_name: 'cheat-sheet.pdf',
  mime_type: 'application/pdf',
  size_bytes: 1024,
  created_at: now,
  updated_at: now,
};

const GROUP_RIGHTS = {
  canManageAccessGroups: true,
  canManageAccessGroupMembers: true,
  canManageSpaces: false,
  canManageEntitlementRules: false,
};

beforeEach(() => {
  vi.restoreAllMocks();
  closed.mockClear();
  window.localStorage.clear();
  Element.prototype.scrollIntoView = vi.fn();
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  vi.spyOn(communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
  vi.spyOn(communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page([alan]) });
  vi.spyOn(communities.members, 'joinBlocks').mockResolvedValue({ ok: true, message: '', data: [] });
  vi.spyOn(communities.invitations, 'list').mockResolvedValue({ ok: true, message: '', data: page([]) });
  vi.spyOn(communities.accessGroups, 'list').mockResolvedValue({ ok: true, message: '', data: [group] });
  vi.spyOn(communities.memberTags, 'list').mockResolvedValue({ ok: true, message: '', data: [TAG] });
  vi.spyOn(communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [MATERIAL] });
});

const refusal = (answer: object) => ({ ok: false, message: 'Choose other words.', ...answer }) as never;

describe.each(Object.entries(FORMS))('%s that the server refuses', (_name, { call, open, button, refused, hidden = [], label, words }) => {
  it.each<[string, { status: number; errors: Record<string, string[]> }]>([
    ...refused.map((name): [string, { status: number; errors: Record<string, string[]> }] => [
      `at its field (${name})`,
      { status: 400, errors: { [name]: ['Choose other words.'] } },
    ]),
    // A rule of the server about something that the form does not show
    ...[...hidden, 'somewhere_else'].map((name): [string, { status: number; errors: Record<string, string[]> }] => [
      `beside the form (${name})`,
      { status: 400, errors: { [name]: ['Choose other words.'] } },
    ]),
    ['beside the form, without a field', { status: 500, errors: {} }],
  ])('says it once, %s, keeps the words, and sends them again', async (_place, answer) => {
    const api = call().mockResolvedValue(refusal(answer));
    await open();

    await press(button);

    expect(await screen.findAllByText('Choose other words.')).toHaveLength(1);
    expect(await field(label)).toHaveValue(words);
    await press(button);
    await waitFor(() => expect(api.mock.calls).toHaveLength(2));
    await waitFor(() => expect(screen.getByRole('button', { name: button })).not.toHaveAttribute('aria-busy', 'true'));
    // In the form, the text is there once. As a message too: the one of the last press, which a screen reader hears again
    const messages = within(screen.getByRole('region', { name: 'Status messages', hidden: true })).queryAllByText(
      'Choose other words.',
    ).length;
    const inTheForm = screen.getAllByText('Choose other words.').length - messages;
    expect([
      [1, 0],
      [0, 1],
    ]).toContainEqual([inTheForm, messages]);
    if (refused.some((name) => name in answer.errors)) {
      expect(messages).toBe(0);
    }
    expect(await field(label)).toHaveValue(words);
  });
});

// What the plan of the community does not give (#1910): in the form, because its way to the plans stays as long as the person needs it.
// A new community has words of its own, and "Who can join" has no form: their specs hold the same
describe.each(['a new space', 'the first space', 'the details of a community'].map((name) => [name, FORMS[name] as Form] as const))(
  '%s that the plan does not give',
  (name, { call, open, button, label, words }) => {
    // The settings have several forms: the sentence says that this one is not saved
    const said = `${name === 'the details of a community' ? 'Your changes are not saved. ' : ''}All 10 spaces are in use.`;

    it.each([
      ['with the way to the plans', { planUrl: '/tests/plan' }, 1],
      ['without one for a person who reads no plan', {}, 0],
    ])('says it once in the form, keeps the words, and sends them again: %s', async (_who, more, links) => {
      const ofPlan = { ok: false, status: 403, message: 'All 10 spaces are in use.', errors: {}, isRule: true, isOfPlan: true, ...more };
      const create = call();
      const api = create.mockResolvedValue(ofPlan as never);
      await open();
      await press(button);

      // At once: a second one in a message would be gone after three seconds
      expect(await screen.findAllByText(said)).toHaveLength(1);
      const alert = screen.getByRole('alert');
      expect(alert).toHaveTextContent(said);
      expect(alert.closest('form')).not.toBeNull();
      // In a new tab, so the form stays
      expect(within(alert).queryAllByRole('link', { name: 'See the plans (in a new tab)' })).toHaveLength(links);
      expect(await field(label)).toHaveValue(words);
      expect(closed).not.toHaveBeenCalled();

      // The next press asks again, and an answer about something else takes the sentence away
      create.mockResolvedValue(refusal({ status: 500, errors: {} }));
      await press(button);
      await waitFor(() => expect(api.mock.calls).toHaveLength(2));
      expect(await screen.findAllByText('Choose other words.')).toHaveLength(1);
      expect(screen.queryByText(said)).toBeNull();
      expect(await field(label)).toHaveValue(words);
    });
  },
);

describe('a dialog whose form is on its way', () => {
  // The forms of a page have no way to close
  const IN_A_PAGE = [
    'an invitation',
    'a new access group',
    'a new member tag',
    'the details of a community',
    'a decision on a report',
    'a new event',
    'a new comment',
    'a reply',
    'a comment that changes',
  ];

  it.each(Object.entries(FORMS).filter(([name]) => !IN_A_PAGE.includes(name)))(
    'stays open for the refusal, whatever the person presses: %s',
    async (_name, { call, open, button, refused, label, words }) => {
      let answer: (value: never) => void = nothing;
      const api = call();
      api.mockReturnValue(new Promise((resolve) => (answer = resolve)) as never);
      await open();
      await press(button);
      await waitFor(() => expect(api).toHaveBeenCalled());

      await userEvent.keyboard('{Escape}');
      await userEvent.click(screen.getByRole('button', { name: 'Close' }));
      const cancel = screen.queryByRole('button', { name: 'Cancel' });
      if (cancel) {
        await userEvent.click(cancel);
      }
      expect(closed).not.toHaveBeenCalled();

      await act(async () => answer(refusal({ status: 400, errors: { [refused[0] as string]: ['Choose other words.'] } })));
      expect(await screen.findAllByText('Choose other words.')).toHaveLength(1);
      expect(await field(label)).toHaveValue(words);
      expect(screen.getByRole('dialog')).toBeInTheDocument();
    },
  );
});
