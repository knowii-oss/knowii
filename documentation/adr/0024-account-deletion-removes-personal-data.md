# 0024. Deleting an account removes the personal data, the content of the member stays anonymous

- Status: Accepted
- Date: 2026-11-09
- Issue: #1261
- Changed by #1910 (2026-12-31): point 6
- Changed by [ADR 0043](0043-delete-content-with-the-account.md): the member can also delete their posts, comments and messages with the account

## Context

Deleting an account detached the profile (`user_id = null`) instead of deleting it, "so that associated resources are not lost". The profile kept the email address, the name, the bio, the location, the phone and every link, and a new sign-up with the same email took it back. The action also logged the whole user model (email, profile, communities) at INFO level.

Under the GDPR, deleting an account must delete the personal data, and logs must not keep it. But the posts, comments and resources of a member are also part of the threads and collections of other members: deleting them would leave holes in discussions.

## Decision

1. What the member wrote stays, without an author: posts, comments, community resources and the images they show. The pages show "Deleted member". The foreign keys already do this (`author_id`, `curator_id`, `uploads.user_id`: `nullOnDelete`).
2. Everything else goes, in one transaction: the profile, the owned communities (with their content), the memberships, the reactions, the mentions, the invitations sent to the address, the API tokens, the sessions and the password reset tokens. The avatar folder (`avatars/{cuid}`, ADR 0021) is deleted after the commit.
3. A profile always belongs to an account: `user_profiles.user_id` is required, with a foreign key `cascadeOnDelete`. A migration deletes the detached profiles left by the old behavior.
4. A new sign-up always gets a new profile. Nothing is taken back by email.
5. Logs of account and community actions keep the cuid only, never a whole model.
6. The person reads before the deletion which shared communities go with the account (2026-12-31, #1910): the name and the number of members of each one, in the section and again in the dialog, which reads the list again when it opens. The dialog sends the communities that it names (`communities`, their cuids), and the deletion compares them with the row of the account locked (`AccountDeletion::checkCommunities()`): when the account owns another shared community by now, for example after a yes in another tab, nothing is deleted, and the person reads the list again. On the API the field is optional. For a community with other members, the section leads to the way out: ask a member to become the owner ([ADR 0035](0035-ownership-transfer.md)). A question without a yes keeps nothing: the community goes with the account. The names are in the order that a person counts (2 before 10), and the dialog opens at its title. After the deletion, the first page of the site says one time that the account is deleted. A member who has a page of a community open that goes reads that it is deleted.

## Consequences

1. A deleted account cannot be restored. The delete form says so.
2. The text of the posts and comments that stay can still name the member (a signature, a mention written by hand). The member can edit or delete their content before they delete the account.
3. The privacy policy (#77) must describe this.
4. The files of a deleted community go after the commit: its uploads, and the images of the resources that no other community shares (#1265, `App\Support\ContentFiles`). Images that the member uploaded to communities of others stay with the content; `uploads:prune` (#1201) deletes the ones that nothing uses.

## Alternatives considered

1. Delete all the content of the member: complete, but it breaks the threads and collections of other members.
2. Anonymize the profile and keep it (no email, no name, no fields): it keeps an empty row for nothing, and the content already works without an author.
3. Refuse the deletion while the account owns a community with other members: the person has the right to delete their data at any time, also when nobody wants to follow them.
4. The community goes to an admin by itself: nobody gets a community without a yes.
5. A grace period (soft delete for 30 days): useful against mistakes, but it keeps personal data longer and needs a purge job. It can come later.
