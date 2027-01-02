import { useCallback, useMemo, useRef, useState } from 'react';
import type { Community, CommunityResource, Paginated, ResourcePayload, Space } from '@knowii/common';
import { knowiiApiClient, RESOURCE_URL, RESOURCES_PER_PAGE, useAppData, useSocket } from '@knowii/common';
import { FaPlus } from 'react-icons/fa6';
import { SignInPrompt, useIsVisitor } from '@/Components/Reader/Reader';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { readersOf } from '@/Components/Spaces/readers';
import {
  Button,
  cn,
  EmptyState,
  focusTargetClasses,
  linkOfListItem,
  LoadMoreButton,
  useFocusAfterEmptyBox,
  useFocusAfterRender,
} from '@/Components/ui';
import { useListAfterDrop } from '@/Components/ShownAgain/use-list-after-drop';
import { CreateResourceDialog } from './CreateResourceDialog';
import { ResourceCard } from './ResourceCard';

export interface ResourceListProps {
  community: Community;
  space: Space;
  initialResources: Paginated<CommunityResource>;
  canContribute: boolean;
}

/**
 * The resources of a resources space, newest first (ADR 0015). Members who can contribute add resources; the list
 * follows the resource events of the space channel. An event names the resource only: the list reads it through the API,
 * with the rights of the reader now (ADR 0009).
 */
export function ResourceList({ community, space, initialResources, canContribute }: ResourceListProps) {
  const { showToast } = useAppData();
  const isVisitor = useIsVisitor();
  const [resources, setResources] = useState<CommunityResource[]>(initialResources.items);
  const [nextOffset, setNextOffset] = useState<number | null>(initialResources.pagination.nextOffset);
  // Total in the space, kept current by the resource events (#1137)
  const [totalCount, setTotalCount] = useState<number>(initialResources.pagination.totalCount);
  const [loading, setLoading] = useState(false);
  const [dialogOpen, setDialogOpen] = useState(false);

  // The dialog and the event both announce a new resource, and a deleted one can be on a page not loaded yet:
  // count each cuid once
  const counted = useRef(new Set(initialResources.items.map((item) => item.cuid)));
  const removed = useRef(new Set<string>());

  const addResource = useCallback((resource: CommunityResource) => {
    if (!counted.current.has(resource.cuid)) {
      counted.current.add(resource.cuid);
      setTotalCount((count) => count + 1);
    }
    setResources((current) => (current.some((item) => item.cuid === resource.cuid) ? current : [resource, ...current]));
  }, []);

  // The capture job saves the resource at each step (ADR 0018): the card follows its status, name and images
  const replaceResource = useCallback((updated: CommunityResource) => {
    setResources((current) => current.map((item) => (item.cuid === updated.cuid ? { ...item, ...updated } : item)));
  }, []);

  const removeResource = useCallback((deletedCuid: string) => {
    if (!removed.current.has(deletedCuid)) {
      removed.current.add(deletedCuid);
      setTotalCount((count) => Math.max(0, count - 1));
    }
    setResources((current) => current.filter((item) => item.cuid !== deletedCuid));
  }, []);

  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );

  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !isVisitor,
    event: ['community.resource.created', 'community.resource.updated', 'community.resource.deleted'],
    callback: (event, payload) => {
      const { resource_cuid: resourceCuid } = payload as ResourcePayload;
      if (event === 'community.resource.deleted') {
        removeResource(resourceCuid);
        return;
      }
      // A resource that the API does not give to the reader is not shown
      void knowiiApiClient.resources.get(community.cuid, space.cuid, resourceCuid).then((result) => {
        if (!result.ok) {
          return;
        }
        if (event === 'community.resource.created') {
          addResource(result.data);
        } else {
          replaceResource(result.data);
        }
      });
    },
  });

  // The changes of the time without a connection
  const sectionRef = useRef<HTMLElement>(null);
  useListAfterDrop<CommunityResource>({
    channel,
    enabled: !isVisitor,
    items: resources,
    nextOffset,
    loading,
    pageSize: RESOURCES_PER_PAGE,
    list: (limit, offset) => knowiiApiClient.resources.list(community.cuid, space.cuid, limit, offset),
    sectionRef,
    onLoaded: (loaded) => {
      loaded.items.forEach((item) => counted.current.add(item.cuid));
      setTotalCount(loaded.totalCount);
      setResources(loaded.items);
      setNextOffset(loaded.nextOffset);
    },
  });

  const focusAfterRender = useFocusAfterRender();
  const loadMore = async () => {
    if (nextOffset === null) {
      return;
    }
    setLoading(true);
    const pressed = document.activeElement;
    const result = await knowiiApiClient.resources.list(community.cuid, space.cuid, RESOURCES_PER_PAGE, nextOffset);
    setLoading(false);
    if (result.ok) {
      // A resource can move between pages when new ones arrive: skip the ones already shown
      // Already in the total of the space
      result.data.items.forEach((item) => counted.current.add(item.cuid));
      setResources((current) => [...current, ...result.data.items.filter((item) => !current.some((shown) => shown.cuid === item.cuid))]);
      setNextOffset(result.data.pagination.nextOffset);
      const first = result.data.items.find((item) => !resources.some((shown) => shown.cuid === item.cuid));
      if (first && document.activeElement === pressed) {
        // The button goes away with the last page: the reader continues on the first new resource
        focusAfterRender(() => linkOfListItem(sectionRef.current, first.cuid));
      }
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  // The first action is in the box, and in the header once there are resources (#1589)
  const isEmpty = resources.length === 0;
  useFocusAfterEmptyBox(sectionRef, isEmpty);
  const signIn = isVisitor && space.posting_policy === 'members' && <SignInPrompt>Sign in to add a resource</SignInPrompt>;

  const href = (resource: CommunityResource) =>
    route(RESOURCE_URL, { communitySlug: community.slug, spaceSlug: space.slug, resourceSlug: resource.slug });

  return (
    <section
      ref={sectionRef}
      data-focus-place
      tabIndex={-1}
      aria-label={`Resources in ${space.name}`}
      className={cn('flex flex-col gap-4', focusTargetClasses)}
    >
      {/* The count stays in the page while it is empty: a screen reader hears the first resource */}
      <div className={cn('flex items-center justify-between gap-2 large-text:flex-wrap', isEmpty && 'sr-only')}>
        <p className="text-sm text-muted" aria-live="polite">
          {isEmpty ? '' : totalCount === 1 ? '1 resource' : `${totalCount} resources`}
        </p>
        {canContribute && !isEmpty && (
          <Button onClick={() => setDialogOpen(true)}>
            <FaPlus aria-hidden="true" />
            Add a resource
          </Button>
        )}
        {!isEmpty && signIn}
      </div>

      {isEmpty ? (
        <EmptyState
          titleAs="h2"
          icon="🔗"
          title={FIRST_STEPS_WORDS.noResources.title}
          description={
            !canContribute
              ? FIRST_STEPS_WORDS.noResources.description
              : community.visibility === 'personal'
                ? FIRST_STEPS_WORDS.personalLists.resources
                : 'Share the first useful link with the community.'
          }
          action={
            canContribute ? (
              <Button onClick={() => setDialogOpen(true)}>
                <FaPlus aria-hidden="true" />
                Add a resource
              </Button>
            ) : (
              signIn
            )
          }
        />
      ) : (
        <ul className="grid grid-cols-1 gap-3 @3xl:grid-cols-2 @6xl:grid-cols-3">
          {resources.map((resource) => (
            <li key={resource.cuid} data-list-item={resource.cuid}>
              <ResourceCard resource={resource} href={href(resource)} titleAs="h2" />
            </li>
          ))}
        </ul>
      )}

      {nextOffset !== null && (
        <LoadMoreButton onClick={() => void loadMore()} loading={loading}>
          Load more resources
        </LoadMoreButton>
      )}

      {/* The right can go while the person writes: the form stays with the words until they close it */}
      {(canContribute || dialogOpen) && (
        <CreateResourceDialog
          open={dialogOpen}
          communityCuid={community.cuid}
          space={space}
          readers={readersOf(community, space)}
          onClose={() => setDialogOpen(false)}
          onResourceCreated={addResource}
          onSavedBefore={(cuid) =>
            void knowiiApiClient.resources.get(community.cuid, space.cuid, cuid).then((result) => {
              if (result.ok) {
                addResource(result.data);
              }
            })
          }
        />
      )}
    </section>
  );
}
