import { z } from 'zod';
import { courseMaterialSchema } from './course-material.schema';
import { pageSchema } from './page.schema';
import { lockedSpaceSchema, spaceSchema } from './space.schema';

/**
 * A file or a link of a free lesson (#1881, ADR 0086): the server gives the address of a file, which is not the one of its
 * course
 */
export const freePreviewMaterialSchema = courseMaterialSchema
  .pick({ cuid: true, kind: true, title: true, url: true, file_name: true, mime_type: true, size_bytes: true })
  .extend({ download_path: z.string().nullable() });
export type FreePreviewMaterial = z.infer<typeof freePreviewMaterialSchema>;

/**
 * What a reader of a free lesson learns of its space: the locked shape when the space is shown locked, else the words that the
 * address holds
 */
export const freePreviewSpaceSchema = z.union([
  lockedSpaceSchema,
  spaceSchema.pick({ name: true, slug: true, type: true }).extend({ locked: z.literal(false) }),
]);
export type FreePreviewSpace = z.infer<typeof freePreviewSpaceSchema>;

/**
 * A lesson or a page that every member of the community reads, also without access to its space (#1881, ADR 0086).
 * WARNING: aligned with FreePreviewResource.php
 */
export const freePreviewSchema = pageSchema
  .pick({ cuid: true, slug: true, title: true, body_html: true, video: true, author: true, created_at: true, updated_at: true })
  .extend({
    type: z.enum(['lesson', 'page']),
    materials: z.array(freePreviewMaterialSchema),
    has_quiz: z.boolean(),
    // The own mark of the reader, on a lesson
    done: z.boolean(),
    space: freePreviewSpaceSchema,
  });
export type FreePreview = z.infer<typeof freePreviewSchema>;

/**
 * A free lesson in the list of the lock page
 */
export type FreePreviewLink = Pick<FreePreview, 'cuid' | 'slug' | 'title' | 'type'>;
