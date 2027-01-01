export function common(): string {
  return 'common';
}

// Constants
export * from './constants';
export * from './footer-links';

export * from './api/knowii-api-client';
export * from './api/waitlist/join-waitlist-request.schema';
export * from './api/api-result';
export * from './api/failed-actions';
export * from './api/page-account';
export * from './api/text-key';
export * from './api/communities/event-request.schema';

export * from './contexts/app-context';

export * from './hooks/use-debounce.hook.fn';
export * from './hooks/use-presence';
export * from './hooks/use-socket';
export * from './hooks/use-feature.hook.fn';
export * from './hooks/use-typed-page.hook.fn';

export * from './types/base-entity.schema';
export * from './types/community.schema';
export * from './types/community-resource.schema';
export * from './types/http-status.intf';
export * from './types/identifiable.schema';
export * from './types/instance-feature.schema';
export * from './types/jetstream/jetstream-inertia.intf';
export * from './types/resource.schema';
export * from './types/new-community-resource.schema';
export * from './types/resource-capture.schema';
export * from './types/social-media-link.schema';
export * from './types/space.schema';
export * from './types/space-lock-screen.schema';
export * from './types/post.schema';
export * from './types/page.schema';
export * from './types/free-preview.schema';
export * from './types/lesson-question.schema';
export * from './types/event.schema';
export * from './types/event-answer.schema';
export * from './types/event-room.schema';
export * from './types/user-recording.schema';
export * from './types/removal.schema';
export * from './types/report.schema';
export * from './types/course-material.schema';
export * from './types/quiz.schema';
export * from './types/chat-message.schema';
export * from './types/comment.schema';
export * from './types/reaction.schema';
export * from './types/member.schema';
export * from './types/access-group.schema';
export * from './types/onboarding.schema';
export * from './types/community-plan.schema';
export * from './types/plan-refusal.schema';
export * from './types/community-storage.schema';
export * from './types/getting-started.schema';
export * from './types/member-tag.schema';
export * from './types/search.schema';
export * from './types/program.schema';
export * from './types/cohort.schema';
export * from './types/invite-link.schema';
export * from './types/invitation-import.schema';
export * from './types/upload.schema';
export * from './types/toast.intf';
export * from './types/url.schema';
export * from './types/conversation.schema';
export * from './types/notification.schema';
export * from './types/email-settings.schema';
export * from './types/email-status.schema';
export * from './types/notification-follow.schema';
export * from './types/presence.schema';
export * from './types/user.schema';
export * from './types/username.schema';

export * from './utils/sleep.fn';
export * from './utils/safe-url.fn';
export * from './utils/time-zone.fn';
export * from './utils/byte-sizes.fn';
export * from './utils/access-end.fn';
export * from './utils/video-url.fn';
export * from './utils/markdown-images.fn';
export * from './utils/film-place.fn';
export * from './utils/kept-text.fn';
export * from './utils/isolate.fn';

export { default as metadata } from './metadata.json';
