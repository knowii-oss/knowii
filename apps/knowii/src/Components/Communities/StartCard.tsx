import type { ReactNode } from 'react';
import { FaEnvelopeOpenText, FaPlus } from 'react-icons/fa6';
import { PRODUCT_ICONS } from '@/Components/product-icons';
import { Button, Card, CardBody, CardHeader } from '@/Components/ui';
import { FIRST_STEPS_WORDS } from './first-steps-words';

const WORDS = FIRST_STEPS_WORDS.start;

interface WayProps {
  icon: ReactNode;
  title: string;
  text: string;
  action?: ReactNode;
}

function Way({ icon, title, text, action }: WayProps) {
  return (
    <li className="flex gap-3">
      <span aria-hidden="true" className="mt-0.5 text-xl text-muted">
        {icon}
      </span>
      <div className="flex min-w-0 flex-col items-start gap-1">
        <h3 className="font-bold">{title}</h3>
        <p className="text-sm text-muted">{text}</p>
        {action && <div className="mt-2">{action}</div>}
      </div>
    </li>
  );
}

/**
 * The start page of a person who has no shared community yet: how to join one, and how to start one (#1575)
 */
export function StartCard({ onCreate }: { onCreate: () => void }) {
  return (
    <Card aria-labelledby="start-title">
      <CardHeader title={<span id="start-title">{WORDS.title}</span>} />
      <CardBody>
        <ul className="grid gap-6 sm:grid-cols-2">
          <Way icon={<FaEnvelopeOpenText />} title={WORDS.join} text={WORDS.joinText} />
          <Way
            icon={<PRODUCT_ICONS.community />}
            title={WORDS.create}
            text={WORDS.createText}
            action={
              <Button className="touch-target" onClick={onCreate}>
                <FaPlus aria-hidden="true" />
                {WORDS.createButton}
              </Button>
            }
          />
        </ul>
      </CardBody>
    </Card>
  );
}
