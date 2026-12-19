# 0079. The import of an audience file uses the bulk invitations and carries the choice to be hidden

- Status: Accepted
- Date: 2026-12-19
- Issue: #1396
- Pull request: none
- Uses: [0061](0061-invitations-carry-access-groups-and-tags-and-come-from-a-file.md) (the bulk invitations, the daily caps), [0063](0063-a-member-chooses-to-be-in-the-member-list-of-their-communities.md) (decisions 22 to 25: what the import gets), [0060](0060-member-tags-labels-on-members.md), [0025](0025-access-groups.md)

## Context

A community that moves to Knowii from another tool brings an audience export: one CSV file with the members, the people who were invited and never joined, their tags, their access and, for some of them, the choice to be hidden from the member list (117 of 610 people in the live community of the owner, ADR 0063). The file holds the personal data of thousands of people. The owner decides on the day of the move who is invited: the members only, or also the people who never joined.

The platform already invites many people at once (ADR 0061): `CreateInvitationImport::create()` checks the records of a file and stores a preview, `ConfirmInvitationImport::confirm()` creates the invitations and queues the mails, under the daily caps of a community, an account and the instance (1000 invitation mails each in 24 hours by default) and the month quota of the mail budget. An import holds at most 1000 rows, and a confirm that passes a cap refuses the whole set. ADR 0061 consequence 4 already says that the import of another tool calls `create()` with its own records.

The column names and the values of an export are different in every tool, and the platform holds no code for one community or one tool.

## Decision

### The command

1. An operator command, `php artisan communities:import-audience <community> <file> --mapping=<mapping.json> --as=<email>`, with `--dry-run` and `--force`. It reads a CSV file and a mapping file on the server. It knows no tool by name: every column name and every value is in the mapping file. It never reads the API of another tool.
2. The work is the action `ImportAudience` (behind `ImportsAudiences`), which calls `CreatesInvitationImports::create()`, `ConfirmsInvitationImports::confirm()` and `DeletesInvitationImports::delete()`: no second path. Every check, cap and mail rule of ADR 0061 applies, the gate `addCommunityMember` of the account of `--as` too. It never creates an account. Each set is an import in the log of the community, made by that account; the mails go out in its name, and its daily cap counts them.
3. The mapping file is JSON (the repository reads no YAML): `email_column` (required); `invite` (a column and its values, `true` for a row to invite, `false` for one to leave out; without it every row is invited); `hidden_from_member_list` (a column and its values, `true` for a person to hide); `labels` (a list of columns, each with a separator and its values, each value giving `access_groups` and `member_tags` of the platform, or nothing). Names and values are compared after a trim, with their case.
4. The run is refused, with the full list and before anything changes (the dry run too): an unknown key, a column that the file does not have or holds twice, a value of the file that the mapping does not list (with its column and its count of rows; a value with `@` is not printed), a group or a tag of the platform that the community does not have (never a new one, ADR 0061 alternative 4), and a name with `|`.
5. A selected row becomes an `InvitationCsvRecord` (its row number in the file, the address, the groups and the tags of its values, the carried choice). A later row with the address of an earlier selected row is refused `duplicate_in_file`, also across sets of 1000. The result of a row: `invited` (queued); `skipped` (not selected, `already_member`, `pending_invitation`: an invitation of an earlier run); `refused` (any other reason of ADR 0061, with the row number and the reason). The report prints no address and no name: the row number points to the file that the operator holds.
6. The dry run checks every set with `create()` inside a transaction that it rolls back, and says how many people the caps of now let go. Nothing stays: no preview, no invitation, no mail.

### The caps

7. Before each set the command reads the room: the fewest mails that the three daily caps and the month quota let go now, 0 while the budget holds mail (`InvitationImportMailChecks::room()`, read only). A set with more valid rows than the room is made again with the records up to the last row that fits, so the confirm takes it. The confirm still checks every cap under its locks: if it refuses, the command deletes the preview and stops.
8. At 0 the command stops cleanly: it gives the words of the cap with the time from when it has room (the words of ADR 0061 decision 18), and how many rows are left. The same command runs again later, every day until it is done: the rows of an earlier run have a pending invitation and are skipped, the people who joined meanwhile are members and are skipped. Nobody gets a second invitation while the first one is valid (7 days); after that an expired invitation is renewed, as ADR 0061 says.

### The carried choice "hidden from the member list"

9. Two columns, `hidden_from_member_list`, boolean, not null, default `false`: on `community_invitations` (the invitation keeps the choice, ADR 0063 decision 24) and on `invitation_import_rows` (the preview carries it to the confirm, as it carries the role, the groups and the tags). A constant default: no rewrite of either table.
10. Only the import of an audience file sets it. A file of the screens never does (a column of that name is ignored), a single invitation never does (the field of a request is ignored), an invite link never does.
11. At the join (`AcceptCommunityInvitation`, in its transaction): when the invitation carries it and the accept makes the person a member, `UpdatesMemberListVisibility::update($user, ['show_in_member_list' => false])`, the one writer of the switch. It only hides (ADR 0063 decision 23). A person who is a member already keeps their choice: they chose here.
12. The words of the join (ADR 0063 question 25): "Welcome to <community>. You are hidden from the member lists of your communities, as you chose before. You can change this in your profile." The switch is one per account, so the words say "your communities".
13. The API gives `hidden_from_member_list`, read only, on each pending invitation and on each row of an import, to the readers that already get them. The member export lists it on the invitations and on the rows of the address. The community export lists it on its invitations and on the rows of its imports: it is data that the community gave with the address, not the switch of an account (ADR 0063 decision 19 still holds for the switch).
14. No retention period of its own: the value goes with its invitation and its row (ADR 0061 decision 17). The privacy policy names it (section 2, item 7).

## Consequences

1. The runbook `documentation/runbooks/audience-import.md` gives the order of the day of the move, who gets which mail, the checks, and the deletion of the export file.
2. With the default caps, one account and one community invite 1000 people a day: a file of several thousand people takes several days, and the runbook plans them. The caps are never raised for an import: an operator who raises a cap does it for the whole instance, in its configuration.
3. The invitation mail of the move and the carried notification choices (#1481), the history (#1431), the custom profile fields (#1403) and a read through the API of another tool are later work.

## Alternatives considered

1. A command that writes the invitations itself: a second path that could skip a check, a cap or the mail queue.
2. Accounts created for the people of the file: the platform never makes an account for a person, and the person never agreed to it.
3. The choice on the import (one flag per import, the file split in two): two imports for one file, and the log of each row would not say what its invitation carries.
4. The choice applied to a member already: they made their choice on this platform, and an import only ever hides.
5. A YAML mapping file: no YAML reader in the dependencies (architecture rule 11).
