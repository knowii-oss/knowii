import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { CONTACT_URL, useTypedPage } from '@knowii/common';
import { EVENT_WORDS } from './event-words';

/**
 * "write to us", the link to the contact page, for a person whom the host does not help (#1941). Null: without an address, this instance has
 * no such page
 */
export function useWriteToUs(): ReactNode {
  return (useTypedPage().props.instance?.contactEmail ?? '') === '' ? null : (
    <Link href={CONTACT_URL} className="font-bold underline underline-offset-2 hover:no-underline">
      {EVENT_WORDS.takeMeOut.write}
    </Link>
  );
}
