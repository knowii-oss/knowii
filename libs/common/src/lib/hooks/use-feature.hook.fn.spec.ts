import { describe, expect, it, vi } from 'vitest';
import type { InstanceFeature } from '../types/instance-feature.schema';
import { useFeature } from './use-feature.hook.fn';

const page = vi.hoisted(() => ({ props: {} as { features?: InstanceFeature[] } }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

describe('useFeature (#1908)', () => {
  it.each<[string, { features?: InstanceFeature[] }, boolean]>([
    ['in the list', { features: ['programs'] }, true],
    ['not in the list', { features: ['rooms'] }, false],
    ['without a list', {}, false],
  ])('a feature %s', (_case, props, wanted) => {
    page.props = props;
    expect(useFeature('programs')).toBe(wanted);
  });
});
