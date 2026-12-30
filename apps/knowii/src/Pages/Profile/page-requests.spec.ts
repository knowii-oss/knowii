import { describe, expect, it } from 'vitest';
import * as common from '@knowii/common';
import { COMES_BACK_TO_THE_ACCOUNT, LEAVES_THE_ACCOUNT } from './page-requests';

const sources = import.meta.glob<string>(['./Partials/*.tsx', '../../Components/ConfirmsPassword.tsx', '!./**/*.spec.tsx'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

describe('the requests of the account settings (#1580)', () => {
  it('are each in a list: the page asks about the words of the profile form, or the answer comes back with them', () => {
    // A request of the router or of a form of Inertia, or a link with a method. `axios` leaves no page
    const requests = /(?<!axios)\.(?:post|put|patch|delete)\(\s*route\((\w+)\)|href=\{route\((\w+)\)\}\s+method=/g;
    const sent = Object.values(sources).flatMap((source) => [...source.matchAll(requests)].map((found) => found[1] ?? found[2] ?? ''));
    const names = [...new Set(sent)].map((constant) => (common as Record<string, unknown>)[constant]);

    expect(names.sort()).toEqual([...COMES_BACK_TO_THE_ACCOUNT, ...LEAVES_THE_ACCOUNT].sort());
  });

  it('are in the right list: only the pages of the sign-in provider open in the place of the page', () => {
    expect([...LEAVES_THE_ACCOUNT].sort()).toEqual(
      [common.OIDC_CONFIRM_DELETION_URL, common.OIDC_CONFIRM_URL, common.OIDC_CONNECT_URL].sort(),
    );
    // Its own dialog asked already
    expect(COMES_BACK_TO_THE_ACCOUNT).toContain(common.DELETE_USER_URL);
  });
});
