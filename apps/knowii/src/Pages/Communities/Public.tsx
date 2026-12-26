import { Link } from '@inertiajs/react';
import type { Community, NewestPost, SpaceEvent, SpaceGroup } from '@knowii/common';
import { POST_URL } from '@knowii/common';
import { FaRegNewspaper } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { JoinCommunity } from '@/Components/Communities/JoinCommunity';
import { NextEvents } from '@/Components/Events/NextEvents';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import type { BreadcrumbItem } from '@/Components/ui';
import { Avatar, Card, CardBody, CardHeader, RelativeTime } from '@/Components/ui';

interface Props {
  // The public shape: no member count, no rights, no settings (#1485)
  community: Community;
  // The public spaces only, never a chat space
  spaceGroups: SpaceGroup[];
  // The newest posts of the public discussion spaces, 10 at most
  newestPosts: NewestPost[];
  // The next upcoming events of the public events spaces, 3 at most, without their meeting address (#1514)
  nextEvents: SpaceEvent[];
}

/**
 * The public page of a community (#1485, ADR 0044), for a visitor and for a signed-in person who is not a member: the
 * name, the description, the navigation of the public spaces, the next events of the public events spaces and the newest
 * public posts. No team, no member count and no member list: the server sends none of it.
 */
export default function PublicCommunityPage({ community, spaceGroups, newestPosts, nextEvents }: Props) {
  const breadcrumbItems: BreadcrumbItem[] = [{ label: community.name, icon: <CommunityIcon visibility={community.visibility} /> }];

  return (
    <AppLayout browserPageTitle={community.name} breadcrumbItems={breadcrumbItems} breadcrumbHome={breadcrumbHome()} titleInContent>
      <CommunityShell community={community} spaceGroups={spaceGroups} contentWidth="readable">
        <div className="flex flex-col gap-6">
          <section aria-labelledby="community-name" className="flex flex-col gap-3">
            <h1 id="community-name" dir="auto" className="text-2xl font-extrabold tracking-tight sm:text-3xl">
              {community.name}
            </h1>
            {community.description && (
              <p dir="auto" className="text-base text-muted">
                {community.description}
              </p>
            )}
            {/* The way in (#1486, #1578): "Join <community>" for a signed-in outsider of an open community, "Sign up to join <community>"
                and "Sign in" for a visitor; in a community by invitation, only the invitation text: the top bar has "Sign in" (#1594) */}
            <div id="community-join-slot" data-slot="join">
              <JoinCommunity community={community} />
            </div>
          </section>

          {/* "Next events" (#1514): the title and the time only, and only when an event is planned */}
          <NextEvents community={community} events={nextEvents} />

          <Card aria-labelledby="newest-posts-title" className="overflow-hidden">
            <CardHeader title={<span id="newest-posts-title">Newest posts</span>} icon={<FaRegNewspaper aria-hidden="true" />} />
            <CardBody>
              {newestPosts.length > 0 ? (
                <ul className="flex flex-col gap-4">
                  {newestPosts.map((post) => (
                    <li key={post.cuid}>
                      <article aria-labelledby={`newest-post-${post.cuid}`} className="flex flex-col gap-1">
                        <h2 dir="auto" id={`newest-post-${post.cuid}`} className="text-lg font-extrabold">
                          <Link
                            href={route(POST_URL, { communitySlug: community.slug, spaceSlug: post.space.slug, postSlug: post.slug })}
                            className="rounded hover:underline focus-visible:outline-2 focus-visible:outline-primary"
                          >
                            {post.title}
                          </Link>
                        </h2>
                        {post.excerpt && (
                          <p dir="auto" className="line-clamp-3 text-sm wrap-anywhere">
                            {post.excerpt}
                          </p>
                        )}
                        <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted">
                          {post.author ? (
                            <span className="flex items-center gap-2">
                              <Avatar name={post.author.name} imageUrl={post.author.avatar_url} size="sm" />
                              <span className="min-w-0 wrap-anywhere">
                                <span dir="auto">{post.author.name}</span> <span className="sr-only">, username</span>
                                <span aria-hidden="true">@</span>
                                {post.author.username}
                              </span>
                            </span>
                          ) : (
                            <span>Deleted member</span>
                          )}
                          <span aria-hidden="true">·</span>
                          <span>
                            {post.space.emoji && <span aria-hidden="true">{post.space.emoji} </span>}
                            <span dir="auto">{post.space.name}</span>
                          </span>
                          <span aria-hidden="true">·</span>
                          <RelativeTime date={post.created_at} />
                        </p>
                      </article>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-sm text-muted">No posts yet.</p>
              )}
            </CardBody>
          </Card>
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
