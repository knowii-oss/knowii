import { z } from 'zod';
import { ALLOWED_USER_USERNAME_CHARACTERS_REGEX, MAX_LENGTH_USER_USERNAME, MIN_LENGTH_USER_USERNAME } from '../constants';

/**
 * The username of an account.
 * WARNING: the rules are aligned with UpdateUserProfileInformation.php, and the words with lang/en/validation.php
 */
export const usernameSchema = z
  .string()
  .min(1, { error: 'Enter a username.' })
  .min(MIN_LENGTH_USER_USERNAME, { error: `Use at least ${MIN_LENGTH_USER_USERNAME} characters for the username.` })
  .max(MAX_LENGTH_USER_USERNAME, { error: `Use at most ${MAX_LENGTH_USER_USERNAME} characters for the username.` })
  .regex(new RegExp(ALLOWED_USER_USERNAME_CHARACTERS_REGEX), {
    error: 'Use only the letters a to z, numbers and dashes for the username.',
  });

export type Username = z.infer<typeof usernameSchema>;
