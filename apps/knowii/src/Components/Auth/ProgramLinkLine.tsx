import { PROGRAM_LINK_SIGN_IN } from '@/Components/Communities/no-access-texts';

/**
 * Why the visitor is on the sign-in page or on the sign-up page: they opened a link to a program (#1883). The first line of the
 * card, above the provider and the form, with no name of a community or of a program
 */
export function ProgramLinkLine() {
  return <p className="mb-6 text-base font-medium">{PROGRAM_LINK_SIGN_IN}</p>;
}
