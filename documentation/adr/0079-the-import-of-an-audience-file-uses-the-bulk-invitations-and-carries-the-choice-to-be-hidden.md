# 0079. The import of an audience file uses the bulk invitations and carries the choice to be hidden

- Status: Accepted
- Date: 2026-12-19
- Issue: #1396
- Pull request: none
- Amends: [0063](0063-a-member-chooses-to-be-in-the-member-list-of-their-communities.md) (decision 19: the community export holds the choice that an import carried, on its pending invitations only; decisions 22 to 25: what the import gets, with the answer to question 25)
- Uses: [0061](0061-invitations-carry-access-groups-and-tags-and-come-from-a-file.md) (the bulk invitations, the daily caps), [0047](0047-entitlement-rules-feed-access-groups.md) (entitlement rules), [0060](0060-member-tags-labels-on-members.md), [0025](0025-access-groups.md)

## Context

A community that moves to Knowii from another tool brings an audience export: one CSV file with the members, the people who were invited and never joined, their tags, their access and, for some of them, the choice to be hidden from the member list (117 of 610 people in the live community of the owner, ADR 0063). The file holds the personal data of thousands of people. The owner decides on the day of the move who is invited: the members only, or also the people who never joined.

The platform already invites many people at once (ADR 0061): `CreateInvitationImport::create()` checks the records of a file and stores a preview, `ConfirmInvitationImport::confirm()` creates the invitations and queues the mails, under the daily caps of a community, an account and the instance (1000 invitation mails each in 24 hours by default) and the month quota of the mail budget. An import holds at most 1000 rows, and a confirm that passes a cap refuses the whole set. ADR 0061 consequence 4 already says that the import of another tool calls `create()` with its own records.

The column names and the values of an export are different in every tool, and the platform holds no code for one community or one tool.

## Decision

### The command

1. An operator command, `php artisan communities:import-audience <community> <file> --mapping=<mapping.json> --as=<email>`, with `--dry-run` and `--force`. It reads a CSV file and a mapping file on the server. It knows no tool by name: every column name and every value is in the mapping file. It never reads the API of another tool.
2. The work is the action `ImportAudience` (behind `ImportsAudiences`), which calls `CreatesInvitationImports::create()`, `ConfirmsInvitationImports::confirm()` and `DeletesInvitationImports::delete()`: no second path. Every check, cap and mail rule of ADR 0061 applies, the gate `addCommunityMember` of the account of `--as` too. It never creates an account. Each set is an import in the log of the community, made by that account; the mails go out in its name, and its daily cap counts them. A real run replaces an unconfirmed preview that the account made on the page (one preview per account and community, ADR 0061 decision 10).
3. The mapping file is JSON (the repository reads no YAML): `email_column` (required); `invite` (a column and its values, `true` for a row to invite, `false` for one to leave out; without it every row is invited); `hidden_from_member_list` (a column and its values, `true` for a person to hide); `labels` (a list of columns, each with a separator and its values, each value giving `access_groups` and `member_tags` of the platform, or nothing). Names and values are compared after a trim, with their case.
4. The run is refused, with the full list and before anything changes (the dry run too): an unknown key, a column that the file does not have or holds twice, a value of the file that the mapping does not list (with its column and its count of rows; a value with `@` is not printed, and a printed value loses its control characters and is escaped for the console), a group or a tag of the platform that the community does not have (never a new one, ADR 0061 alternative 4), an access group that an entitlement rule gives (decision 9), and a name with `|`.
5. The file: UTF-8, CRLF, LF, or line ends that are all a lone CR; at most `Constants::MAX_AUDIENCE_FILE_KILOBYTES` (20 MB), `MAX_AUDIENCE_FILE_ROWS` (100 000) data rows and `MAX_AUDIENCE_FILE_COLUMNS` (200) cells in a record; the reader keeps only the cells of the columns that the mapping names. A row is the number of its record in the file, the first record being 1.
6. A selected row becomes an `InvitationCsvRecord` (its row number, the address, the groups and the tags of its values, the carried choice). A later row with the address of an earlier selected row is refused `duplicate_in_file`, also across sets of 1000. The result of a row: `invited` (queued); `skipped` (not selected, `already_member`, invited already: decision 10); `refused` (any other reason of ADR 0061, with the row number and the reason). The report also counts the invited rows that carry the choice to be hidden, and the rows whose choice is not carried because another invitation of the address is there. It prints no address and no name: the row number points to the file that the operator holds.
7. The dry run checks every set with `create()` inside a transaction that it rolls back, and says how many people the caps of now let go. Nothing stays: no preview, no invitation, no mail. Its log lines carry `audience_dry_run`, and the line `Audience import run` carries `dry_run`.
8. One run at a time per community, the dry run too: a session advisory lock (`ImportAudience::LOCK_RUN` and the id of the community) for the whole run. A second run is refused: "Another import runs for this community now." The preview of a set is deleted whenever it is not confirmed (by the account, else by the owner of the community, through the delete action). An account that loses its right during a run, or a preview that another upload of the same account replaced, ends the run with a fixed sentence; the report still prints what was sent. Exit codes: 0 done, 1 refused or stopped on an error, 2 rows left after a cap.
9. An access group that an entitlement rule gives is not given by hand through an import. A membership by hand stays when the rule stops giving the group (ADR 0047), so a paid group mapped by hand would stay after the payment ends, and the rule gives the group at the join anyway. The mapping is refused: "The access group "X" comes from an entitlement rule: leave it out, the rule gives it at the join".

### The caps

10. Before each set, the records whose address has an invitation in the community, valid or expired, are skipped and counted as "Skipped, invited already" (one query per set). Every other record still goes through `create()` and `confirm()`. A reminder goes only through "Invite again the people who did not join" of the import log (ADR 0061 decision 15). After the prune of an expired invitation (its validity plus `expired_invitations_days`), a run invites the address again.
11. Before each confirm the command reads the room: the fewest mails that the three daily caps and the month quota let go now, 0 while the budget holds mail (`InvitationImportMailChecks::room()`, read only). A set with more valid rows than the room is made again with the records up to the last row that fits, so the confirm takes it. The confirm still checks every cap under its locks: if it refuses, the command deletes the preview and stops.
12. At 0 the command stops cleanly: it gives the words of the cap with the time from when it has room (the words of ADR 0061 decision 18), and how many rows are left. The same command runs again later, every day until it is done: the rows of an earlier run have an invitation and are skipped, the people who joined meanwhile are members and are skipped. Nobody gets a second invitation from a later run.

### The carried choice "hidden from the member list"

13. Two columns, `hidden_from_member_list`, boolean, not null, default `false`: on `community_invitations` (the invitation keeps the choice, ADR 0063 decision 24) and on `invitation_import_rows` (the preview carries it to the confirm, as it carries the role, the groups and the tags). A constant default: no rewrite of either table.
14. Only the import of an audience file sets it first. A file of the screens never does (a column of that name is ignored), the field of a single invitation request is ignored, an invite link never does.
15. The choice that an invitation carries applies at every way to join, and a new invitation for the same address keeps it. One helper, `CarriedMemberListChoice::applyAtJoin()`, runs in the transaction of each join after the attach (the mail link, an invite link, an open join): when an invitation of the community for the address of the account carries the choice, valid or expired (the choice does not end with the link), it calls `UpdatesMemberListVisibility::update($user, ['show_in_member_list' => false])`, the one writer of the switch. It only hides (ADR 0063 decision 23). A person who is a member already keeps their choice: they chose here. A single invitation and a confirm of a file that replace an invitation of the same address, valid or expired, keep its choice.
16. The words of the join by the mail link (ADR 0063 question 25): "Welcome to <community>. In the tool that this community used before, you chose to be hidden from its member list. So you are hidden from the member lists of all your communities here. You can change this in your profile." They say where the choice comes from, for a person who forgot the old setting, and that the switch is one per account.
17. The API gives `hidden_from_member_list`, read only, on each pending invitation and on each row of an import, to the readers that already get them: the owner, the admins and the moderators who manage members, who already see the switch of a member with its marker (ADR 0063 decision 12). The member export lists it on the invitations and on the rows of the address. The community export lists it on its pending invitations only, as data that the community gave with the address; not on the rows of its imports, where it would stay after the join, maybe stale. This amends ADR 0063 decision 19, which still holds for the switch of an account.
18. No retention period of its own: the value goes with its invitation and its row (ADR 0061 decision 17). The privacy policy names it (section 2, item 7): who gives it, that it applies at any join, in all the communities of the account, that the managers see it on the invitation, and that the person changes it in the profile.

### Open question for the owner

19. One carried choice hides an account in all its communities, as ADR 0063 decisions 22 and 23 say, and the banner says so. For a person who already uses Knowii in another community and shows there, the alternative is to apply the choice only to an account that has no other membership. Until the owner decides, the rule of decision 15 holds.

## Consequences

1. The runbook `documentation/runbooks/audience-import.md` gives the steps in the production container, the order of the day of the move, who gets which mail, the checks, and the deletion of the export file.
2. With the default caps, one account and one community invite 1000 people a day: a file of several thousand people takes several days, and the runbook plans them. The caps are never raised for an import: an operator who raises a cap does it for the whole instance, in its configuration.
3. The invitation mail of the move and the carried notification choices (#1481), the history (#1431), the custom profile fields (#1403) and a read through the API of another tool are later work.

## Alternatives considered

1. A command that writes the invitations itself: a second path that could skip a check, a cap or the mail queue.
2. Accounts created for the people of the file: the platform never makes an account for a person, and the person never agreed to it.
3. The choice on the import (one flag per import, the file split in two): two imports for one file, and the log of each row would not say what its invitation carries.
4. The choice applied to a member already: they made their choice on this platform, and an import only ever hides.
5. A YAML mapping file: no YAML reader in the dependencies (architecture rule 11).
6. The choice applied only at the join by the mail link: a person who joins by an invite link or an open join on the day of the move would show, against the choice that the community gave.
7. A later run that renews an expired invitation (the rule of a file of the screens): a file of more days than the validity would mail the same people again before it reaches the next rows.
8. An access group that a rule gives, mapped by hand with a warning only: the membership by hand would outlive the entitlement.
