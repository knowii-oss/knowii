import { useCallback, useEffect, useRef, useState } from 'react';
import type { Community, CommunityStorage } from '@knowii/common';
import { COMMUNITY_STORAGE_URL, knowiiApiClient } from '@knowii/common';
import { FaHardDrive } from 'react-icons/fa6';
import { Card, CardBody, CardHeader, LinkButton, LoadError, Skeleton } from '@/Components/ui';
import { STORAGE_WORDS } from './storage-words';
import { StorageMeter } from './StorageMeter';

/**
 * In the settings, for the owner and the admins (#1909): how much the files take, and the way to the page "Storage"
 */
export function StorageCard({ community }: { community: Pick<Community, 'cuid' | 'slug'> }) {
  const title = useRef<HTMLSpanElement>(null);
  const [storage, setStorage] = useState<CommunityStorage | null>(null);
  const [status, setStatus] = useState<'loading' | 'loaded' | 'failed' | 'retrying'>('loading');

  const load = useCallback(
    () =>
      knowiiApiClient.communities.storage(community.cuid).then((result) => {
        if (result.ok) {
          setStorage(result.data);
        }
        setStatus(result.ok ? 'loaded' : 'failed');
      }),
    [community.cuid],
  );
  useEffect(() => {
    void load();
  }, [load]);

  return (
    <Card as="section" aria-labelledby="storage-title">
      <CardHeader
        title={
          <span id="storage-title" ref={title} tabIndex={-1}>
            {STORAGE_WORDS.title}
          </span>
        }
        icon={<FaHardDrive aria-hidden="true" />}
        actions={
          <LinkButton
            variant="secondary"
            size="sm"
            className="touch-target"
            href={route(COMMUNITY_STORAGE_URL, { communitySlug: community.slug })}
          >
            {STORAGE_WORDS.seeFiles}
          </LinkButton>
        }
      />
      <CardBody>
        {storage !== null && <StorageMeter storage={storage} />}
        {storage?.state === 'full' && <p className="mt-4 text-sm font-bold">{STORAGE_WORDS.full}</p>}
        {status === 'loading' && <Skeleton label="The storage loads" lines={1} />}
        {(status === 'failed' || status === 'retrying') && (
          <LoadError
            message="The storage did not load."
            retrying={status === 'retrying'}
            onRetry={() => {
              setStatus('retrying');
              void load();
            }}
            focusAfterLoad={() => title.current}
          />
        )}
      </CardBody>
    </Card>
  );
}
