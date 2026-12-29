/*
 * What a form of a page does, in words. A form that goes to a page of the application (`useForm` and `router` of Inertia, or a link
 * with another method than GET) gives them with its visit, and `LostConnection` says them when the server did not do it: "We could not
 * send the link. Try again." `sending-forms.spec.tsx` refuses a form without them.
 */
const IN_WORDS = 'actionInWords';
const LEAVES = 'leavesThePage';

/**
 * For the options of a visit: `form.put(address, { ...inWords('send the link'), onSuccess })`
 *
 * @param action The verb and the thing
 * @param leavesThePage Whether its success is another page than the open one. Without it, only the open page that comes back is a
 *   success: another page asks for something first (the password, a sign-in, the check of the email address)
 */
export const inWords = (action: string, { leavesThePage = false } = {}): object => ({ [IN_WORDS]: action, [LEAVES]: leavesThePage });

/**
 * The same for a link, which takes no other option: `<Link method="post" onStart={visitInWords('sign you out')}>`
 */
export const visitInWords =
  (action: string) =>
  (visit: object): void => {
    Object.assign(visit, inWords(action));
  };

export const leavesThePage = (visit: object): boolean => (visit as Record<string, unknown>)[LEAVES] === true;

export function wordsOfVisit(visit: object): string {
  const words = (visit as Record<string, unknown>)[IN_WORDS];
  return typeof words === 'string' ? words : 'do this';
}
