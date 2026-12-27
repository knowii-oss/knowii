export interface AddressedPage {
  component: string;
  url: string;
  props: Record<string, unknown>;
}

/**
 * What a page is about: the cuid of each of its props that has one (the community, the space, the post, the event, the
 * lesson, the member, the case, ...). A new page needs no entry here
 */
function subjectsOf(props: Record<string, unknown>): string {
  const subjects = Object.entries(props).flatMap(([name, value]) =>
    typeof value === 'object' && value !== null && 'cuid' in value && typeof value.cuid === 'string' ? [`${name}:${value.cuid}`] : [],
  );

  return subjects.sort().join(' ');
}

/**
 * The pages whose path alone says what they are about: their props name no subject
 */
const PAGES_OF_THEIR_PATH: readonly string[] = ['Legal/Show'];

const pathOf = (url: string): string => new URL(url, window.location.origin).pathname;

// The page of a new item that got its own address (addressOfNewItem)
let firstSave: { from: string; to: string } | null = null;

/**
 * The page of a new item saved it, and shows the address of the item from now on (router.replace): the page stays, with what
 * the person typed while the save ran. Call it before the replace. Without it, the page of a new item and the page of an item
 * are two pages
 */
export function addressOfNewItem(from: string, to: string): void {
  firstSave = { from: pathOf(from), to: pathOf(to) };
}

/**
 * Whether two pages in a row are the same page: the same component, and
 *
 * - the same path: a reload, a partial reload after a live update, another tab or search of a list (`?scope=past`);
 * - or another path for the same subjects: the address of an item changed on its open page (router.replace), or the page
 *   shows another list of the same community. Not for two legal texts, which name no subject;
 * - or the address that a new item got at its first save (addressOfNewItem).
 */
export function isSamePage(before: AddressedPage, after: AddressedPage): boolean {
  if (before.component !== after.component) {
    return false;
  }

  const [from, to] = [pathOf(before.url), pathOf(after.url)];
  const sameSubjects = !PAGES_OF_THEIR_PATH.includes(after.component) && subjectsOf(before.props) === subjectsOf(after.props);
  return from === to || sameSubjects || (firstSave?.from === from && firstSave.to === to);
}

/**
 * Whether the page that was open closed for the reader, and the lock page of its space is now at its address: a reload that
 * nobody asked for, which keeps the place of the window
 */
export function isLockedMeanwhile(before: AddressedPage, after: AddressedPage): boolean {
  return before.component !== after.component && after.component === 'Spaces/Locked' && pathOf(before.url) === pathOf(after.url);
}

/**
 * The pages of a space whose component holds no state above `CommunityShell`: only the content of the shell starts again
 * between two spaces. The header, the navigation with its focus, and the live channels of the account and of the community
 * stay. Every other page starts again whole, so a new page is right without an entry here
 */
export const PAGES_THAT_KEEP_THE_SHELL: readonly string[] = ['Spaces/Show', 'Spaces/Locked'];

/**
 * Whether the shell stays between two pages that are not the same page: the same kind of page, in the same community
 */
export function keepsShell(before: AddressedPage, after: AddressedPage): boolean {
  return (
    before.component === after.component &&
    PAGES_THAT_KEEP_THE_SHELL.includes(after.component) &&
    subjectsOf({ community: before.props['community'] }) === subjectsOf({ community: after.props['community'] })
  );
}
