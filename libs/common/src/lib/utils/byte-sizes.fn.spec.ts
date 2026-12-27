import { describe, expect, it } from 'vitest';
import { bytesInWords, limitInWords } from './byte-sizes.fn';

// WARNING: the same cases as in ByteSizesTest.php
describe('sizes in words (#1909)', () => {
  it.each([
    [0, '0 KB'],
    [1, '1 KB'],
    [655_360, '640 KB'],
    [50_541_363, '48.2 MB'],
    [125_829_120, '120 MB'],
    [3_221_225_472, '3.0 GB'],
    [161_061_273_600, '150 GB'],
  ])('writes %i bytes as %s', (bytes, words) => {
    expect(bytesInWords(bytes)).toBe(words);
  });

  it.each([
    [10_737_418_240, '10 GB'],
    [1_610_612_736, '1.5 GB'],
    [536_870_912, '512 MB'],
  ])('writes a limit of %i bytes as %s', (bytes, words) => {
    expect(limitInWords(bytes)).toBe(words);
  });
});
