import { FaCircleCheck, FaCircleXmark } from 'react-icons/fa6';
import type { BadgeProps } from '@/Components/ui';

/**
 * What the server says about an answered question and about a choice: the word, the variant and the icon, in one place (#1602)
 */
export const QUIZ_RESULT_BADGES = {
  correct: { variant: 'success', icon: <FaCircleCheck />, children: 'Correct' },
  notCorrect: { variant: 'danger', icon: <FaCircleXmark />, children: 'Not correct' },
  correctAnswer: { variant: 'success', icon: <FaCircleCheck />, children: 'Correct answer' },
} satisfies Record<string, BadgeProps>;
