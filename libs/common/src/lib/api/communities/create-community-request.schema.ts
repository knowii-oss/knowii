import type { z } from 'zod';
import { communityJoinPolicySchema, newCommunitySchema } from '../../types/community.schema';

/**
 * `join_policy`: who can join a new shared community (#1910). Never for a personal one. Without it, the community is by invitation, and an
 * instance whose first plan has no private community refuses the request: nothing becomes open in silence
 */
export const createCommunityRequestSchema = newCommunitySchema.extend({ join_policy: communityJoinPolicySchema.optional() });

export type CreateCommunityRequest = z.infer<typeof createCommunityRequestSchema>;
