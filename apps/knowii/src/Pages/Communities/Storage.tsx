import type { Community, CommunityStorage } from '@knowii/common';
import { COMMUNITY_SETTINGS_URL, COMMUNITY_URL } from '@knowii/common';
import { FaGear } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { LargestFiles } from '@/Components/Communities/LargestFiles';
import { STORAGE_WORDS } from '@/Components/Communities/storage-words';
import { StorageMeter } from '@/Components/Communities/StorageMeter';
import type { BreadcrumbItem } from '@/Components/ui';
import { Callout, Card, CardBody, CardHeader, EmptyState, PageHeading } from '@/Components/ui';

/**
 * WARNING: aligned with CommunityStorageController.php
 */
export interface CommunityStoragePageProps {
  community: Community;
  storage: CommunityStorage;
}

/**
 * "Storage" (#1909), for the owner and the admins: what the files take, by kind, and the largest ones with their place
 */
export default function CommunityStoragePage({ community, storage }: CommunityStoragePageProps) {
  const isAccount = storage.scope === 'account';
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: 'Settings', href: route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug }), icon: <FaGear /> },
    { label: STORAGE_WORDS.title },
  ];

  return (
    <AppLayout
      contentWidth="form"
      browserPageTitle={`${community.name} - ${STORAGE_WORDS.title}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <PageHeading className="mb-6">{STORAGE_WORDS.title}</PageHeading>
      <div className="flex flex-col gap-6">
        {storage.state === 'nearly_full' && (
          <Callout tone="warning" title={STORAGE_WORDS.left(storage.left_bytes ?? 0)}>
            {isAccount ? STORAGE_WORDS.nearlyFullAccount : STORAGE_WORDS.nearlyFull}
          </Callout>
        )}
        {storage.state === 'full' && (
          <Callout tone="warning" title={STORAGE_WORDS.full}>
            {isAccount ? STORAGE_WORDS.fullAccount : STORAGE_WORDS.fullShared} {STORAGE_WORDS.makeRoom}
          </Callout>
        )}
        <Card aria-labelledby="use-title">
          <CardHeader title={<span id="use-title">In use</span>} />
          <CardBody>
            <StorageMeter storage={storage} showsKinds />
            {isAccount && <p className="mt-4 text-sm text-muted">{STORAGE_WORDS.account(storage.community_bytes)}</p>}
            <p className="mt-4 text-sm text-muted">{STORAGE_WORDS.notCounted}</p>
          </CardBody>
        </Card>
        <Card aria-labelledby="largest-title">
          <CardHeader title={<span id="largest-title">Largest files</span>} />
          <CardBody>
            {storage.largest_files.length === 0 ? (
              <EmptyState size="inline" title="No files yet" description="The largest images and files will show here, with their place." />
            ) : (
              <>
                <p className="mb-6 text-sm text-muted">
                  {STORAGE_WORDS.deleteThere} {STORAGE_WORDS.atOnce} {STORAGE_WORDS.nextNight(storage.unused_images_days)}
                </p>
                <LargestFiles files={storage.largest_files} />
              </>
            )}
          </CardBody>
        </Card>
      </div>
    </AppLayout>
  );
}
