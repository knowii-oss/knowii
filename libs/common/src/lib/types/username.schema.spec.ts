import { usernameSchema } from './username.schema';

const firstError = (username: string) => usernameSchema.safeParse(username).error?.issues[0]?.message;

// The words of the server (lang/en/validation.php), which tests/Feature/AccountTextsTest.php holds too: the profile form
// checks the username first, so a member reads these
describe('usernameSchema', () => {
  it.each([
    { username: '', error: 'Enter a username.' },
    { username: 'ab', error: 'Use at least 3 characters for the username.' },
    { username: 'a'.repeat(37), error: 'Use at most 36 characters for the username.' },
    { username: 'ada lovelace', error: 'Use only the letters a to z, numbers and dashes for the username.' },
    { username: "o'brien", error: 'Use only the letters a to z, numbers and dashes for the username.' },
  ])('says what to do with "$username"', ({ username, error }) => {
    expect(firstError(username)).toBe(error);
  });

  it.each(['ada', 'Ada-Lovelace-1815', 'a'.repeat(36)])('takes "%s"', (username) => {
    expect(usernameSchema.safeParse(username).success).toBe(true);
  });
});
