import { accessGroupMemberSchema, entitlementKeysError, ownAccessSchema, parseEntitlementKeys } from './access-group.schema';

describe('parseEntitlementKeys (#1386)', () => {
  it('takes one key per line, or separated by commas or spaces, without duplicates or empty keys', () => {
    expect(parseEntitlementKeys('a.b\nc-d, e_f  a.b\n\n')).toEqual(['a.b', 'c-d', 'e_f']);
    expect(parseEntitlementKeys('')).toEqual([]);
    expect(parseEntitlementKeys(' \n , ')).toEqual([]);
  });
});

describe('entitlementKeysError (#1386)', () => {
  it('accepts letters, digits, dot, dash and underscore up to 100 characters, and 20 keys', () => {
    expect(entitlementKeysError(['Abc.def-1_2', 'a'.repeat(100)], 20)).toBeNull();
    expect(
      entitlementKeysError(
        Array.from({ length: 20 }, (_, index) => `key.${index}`),
        20,
      ),
    ).toBeNull();
    expect(entitlementKeysError([], 20)).toBeNull();
  });

  it('refuses a character that the server refuses, a key that is too long and too many keys', () => {
    for (const key of ['two words', 'a/b', 'a:b', 'a*', '<b>', 'café']) {
      expect(entitlementKeysError([key], 20)).toBe('A code holds letters, digits, dots, dashes and underscores only');
    }
    expect(entitlementKeysError(['a'.repeat(101)], 20)).toBe('A code is too long (maximum 100 characters)');
    expect(
      entitlementKeysError(
        Array.from({ length: 21 }, (_, index) => `key.${index}`),
        20,
      ),
    ).toBe('Use at most 20 codes');
  });
});

describe('accessGroupMemberSchema (#1452)', () => {
  const member = { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null, ends_at: null, reads_every_space: false };
  const hidden = {
    cuid: null,
    kind: 'other',
    granted_by: null,
    invite_link: null,
    account: null,
    starts_at: null,
    ends_at: null,
    note: null,
    removable: false,
    ended_at: null,
    ended_by: null,
  };

  it('reads the reasons of a member, also one that the reader may only know of', () => {
    const invited = {
      ...hidden,
      cuid: 'r1',
      kind: 'invitation',
      granted_by: { cuid: 'u2', name: 'Mara' },
      starts_at: '2027-01-04T10:00:00+00:00',
    };
    const parsed = accessGroupMemberSchema.parse({ ...member, reasons: [invited, hidden], ended_reasons: [] });
    expect(parsed.reasons.map((reason) => reason.kind)).toEqual(['invitation', 'other']);
    expect(
      ownAccessSchema.parse({ group: { cuid: 'g1', name: 'Club' }, state: 'holds', at: null, once: false, reasons: [invited] }).reasons,
    ).toHaveLength(1);
    expect(
      ownAccessSchema.safeParse({ group: { cuid: 'g1', name: 'Club' }, state: 'soon', at: null, once: false, reasons: [] }).success,
    ).toBe(false);
  });

  it('refuses a member without reasons and an unknown kind', () => {
    expect(accessGroupMemberSchema.safeParse(member).success).toBe(false);
    expect(accessGroupMemberSchema.safeParse({ ...member, reasons: [{ ...hidden, kind: 'magic' }], ended_reasons: [] }).success).toBe(
      false,
    );
  });
});
