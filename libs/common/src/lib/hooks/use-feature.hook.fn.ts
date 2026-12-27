import type { InstanceFeature } from '../types/instance-feature.schema';
import { useTypedPage } from './use-typed-page.hook.fn';

/**
 * Whether this instance has the feature (#1908, ADR 0087): the shared prop `features`, the same list as `GET /features`. A page
 * shows no word, link or button of a feature without it. It never says who reads something: the server does
 */
export function useFeature(feature: InstanceFeature): boolean {
  return useTypedPage().props.features?.includes(feature) ?? false;
}
