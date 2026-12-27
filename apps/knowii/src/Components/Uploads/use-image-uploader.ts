import { useMemo } from 'react';
import { ACCEPTED_IMAGE_TYPES, knowiiApiClient, MAX_UPLOAD_SIZE_BYTES, storageFullSchema } from '@knowii/common';
import type { ImageUploader } from '@/Components/ui';

/**
 * Image uploads for the Markdown editor, stored in the community (#1178). When the community has no room for new files
 * (#1909), the server says so, with the address of the page "Storage" for the people who can make room.
 */
export function useImageUploader(communityCuid: string): ImageUploader {
  return useMemo(
    () => ({
      maxSizeBytes: MAX_UPLOAD_SIZE_BYTES,
      acceptedTypes: ACCEPTED_IMAGE_TYPES,
      upload: async (file: File, alt: string) => {
        const result = await knowiiApiClient.communities.uploads.image(communityCuid, file, alt);
        if (result.ok) {
          return { url: result.data.url };
        }
        const full = storageFullSchema.safeParse(result.metadata);
        return { error: result.message, ...(full.success ? { noRoom: { href: full.data.storage_url ?? null } } : {}) };
      },
    }),
    [communityCuid],
  );
}
