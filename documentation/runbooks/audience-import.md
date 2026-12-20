# Audience import

Use this runbook when a community moves to Knowii from another tool and its owner wants to invite the people of that tool. The old tool gives an audience export: one CSV file with the members, the people who were invited and never joined, their tags, their access and, sometimes, their choice to be hidden from the member list. The command `communities:import-audience` reads that file with a mapping file and invites the people through the bulk invitations ([ADR 0079](../adr/0079-the-import-of-an-audience-file-uses-the-bulk-invitations-and-carries-the-choice-to-be-hidden.md), [ADR 0061](../adr/0061-invitations-carry-access-groups-and-tags-and-come-from-a-file.md)). It never creates an account.

The export is personal data of many people: addresses, names, tags. Handle it with care, keep it out of every repository and out of the kept volumes, and delete it after the move.

## Before the day of the move

1. Ask the old tool for the full export early, while the plan of the community there is still active. Keep that plan active until the move is checked, then cancel it and ask the old tool to delete the data. Close the paid subscriptions of the members there first, if any: a cancelled plan does not always cancel them.
2. Decide with the owner, in writing:
   1. Who is invited: the members only, or also the people who were invited and never joined. The column of the file that says it, and each of its values.
   2. What each old tag and each old access gives on Knowii: the access groups and the member tags. A value can give nothing.
   3. Which column holds the choice to be hidden from the member list, if any, and which values mean hidden.
3. Create the access groups and the member tags in the community. The import never creates one: a mapping that names a missing one is refused.
4. An access group that an entitlement rule gives is not given by hand through an import: a mapping that names one is refused. Leave it out of the mapping; the rule gives the group when the person joins and their entitlements are read.
5. Choose the account that invites (`--as`): the owner or an admin. A moderator works only with the right to manage members and also the rights to give access groups and member tags; else every row with a group or a tag is refused. The mails go out in the name of that account, and its daily cap counts them.
6. A real run replaces a preview that this account left unconfirmed on the page "Invite from a file" of this community (one preview per account and community). Tell the person who uses that account, or confirm or discard that preview first. A dry run keeps it.
7. Before the first real run, set the setting "New members" of the community with the owner: the access groups that every new member gets (for example the free tier) and the landing space (`PUT /v1/communities/{community}/onboarding`). Each person gets the marked groups when they join, by any way in; the link of their invitation also gives the groups of their row. A mark set later gives nothing to the people who joined before.

## The mapping file

JSON. Every column name and every value comes from the export: the command knows no tool.

```json
{
  "email_column": "Email",
  "invite": { "column": "Status", "values": { "Member": true, "Invited": false } },
  "hidden_from_member_list": { "column": "Show in directory", "values": { "Yes": false, "No": true, "": false } },
  "labels": [
    {
      "column": "Tags",
      "separator": ",",
      "values": {
        "Founding member": { "member_tags": ["Founder"] },
        "Newsletter": {}
      }
    },
    { "column": "Access", "separator": ",", "values": { "Paid": { "access_groups": ["Paid"] } } }
  ]
}
```

1. `email_column` is required. Without `invite`, every row is invited. Without `hidden_from_member_list`, nobody is hidden.
2. Names and values are compared after a trim, with their case. An empty cell of `invite` or `hidden_from_member_list` must be listed as `""` when the file holds one.
3. A value of the file that the mapping does not list refuses the whole run, with the list of the values and their counts of rows. Add each one to the mapping (with `{}` when it gives nothing), then run again.
4. The file: UTF-8, at most 20 MB, 100 000 data rows and 200 cells in a row. A row of the report is the number of the record in the file, the first record being 1 (empty lines count; a quoted cell over several lines counts once).

## Plan the days

1. Check the month first: `docker compose -f compose.production.yaml exec -T app php artisan mail:check-budget` prints the mail of the month and the quota. On a small plan of the mail provider, the month quota is the limit that stops the import first: the import stops before the hold of the budget.
2. Every invitation mail counts in three daily caps, over the last 24 hours: the community, the account of `--as`, and the whole instance (`MAIL_INVITATIONS_PER_COMMUNITY_PER_DAY`, `MAIL_INVITATIONS_PER_ACCOUNT_PER_DAY`, `MAIL_INVITATIONS_PER_INSTANCE_PER_DAY`, 1000 each by default). The command never goes around a cap.
3. One run invites at most what the caps leave now, then stops cleanly and says how many rows are left and from when the caps have room. With the default caps, 3000 people take three runs, one a day. The other communities of the instance share the cap of the instance: plan the move on quiet days.
4. A run skips every address that has an invitation in the community, valid or expired: nobody gets a second mail from a later run, also after the 7 days of the first invitation. It also skips an address that an earlier import of the community sent an invitation to, when a manager cancelled that invitation since: a later run does not undo a cancel. To remind the people who did not join, use "Invite again the people who did not join" in the import log of the page "Invite from a file" (one time per import, 3 days after its send at the earliest). After the records of the expired invitations are pruned, a run would invite those addresses again: finish the runs within about a month.
5. Tell the owner the plan: the people of the first day get their mail first.

## The day of the move

The commands below run from the folder of the Compose file on the server. The files go to `/tmp/audience` in the `app` container: not to `storage/app`, which is the kept and backed up volume `storage`.

1. Copy the export and the mapping into the container (the same form as the legal texts in `SELF_HOSTING.md`), from a folder on the server that holds only these two files:

   ```bash
   tar -c -C /root/audience export.csv mapping.json | docker compose -f compose.production.yaml exec -T app sh -c 'mkdir -p /tmp/audience && tar -x -C /tmp/audience'
   ```

2. Run the dry run. It checks every row as the import does and changes nothing:

   ```bash
   docker compose -f compose.production.yaml exec -T app php artisan communities:import-audience gardeners /tmp/audience/export.csv --mapping=/tmp/audience/mapping.json --as=owner@example.com --dry-run
   ```

   It prints the rows of the file, the rows that the mapping leaves out, how many can be invited now and on a later run, how many of them carry the choice to be hidden, the members already, the people invited already, and each refused row with its row number and its reason. It prints no address: open the file at the row number to see the row.

3. Read the refused rows with the owner. Fix what can be fixed (a typo in an address, a missing group), in the mapping or in a copy of the file, copy it again, and run the dry run again.
4. Run the import: the same command without `--dry-run`. It asks before the mails go out; `--force` skips the question in a script.
5. Read the report. The exit code says how the run ended:
   1. `0`: every row was handled (a dry run ends with `0` too).
   2. `1`: the run was refused (the mapping, the file, the account, another run of the same community) or stopped on an error. Nothing more was sent after the error.
   3. `2`: a cap stopped the run, and rows are left for a later run.
6. "Stopped" with the words of a cap gives the time from when it has room. Run the same command, with the same file and the same mapping, after that time.
7. "Stopped" on an error (the account cannot invite any more, or a set was replaced by another upload of the same account): fix the cause (the role of the account, an upload on the page by the same account at the same time), then run the same command again. The sets that were sent before the error are in the report and in the import log; the next run skips their people.
8. One run at a time per community: a second run while one runs is refused with "Another import runs for this community now."

## Who gets which mail

1. Each invited row gets the invitation mail of the community, in the name of the account of `--as`, on the mail queue at the pace of the provider. Its link is valid 7 days.
2. A member already, a person who has an invitation already (valid or expired) or whose invitation from an earlier import a manager cancelled, a row that the mapping leaves out and a refused row get no mail.
3. A person whose row carries the choice to be hidden is hidden from the member lists of all their communities when they join the community, by the mail link, an invite link or an open join, and the join tells them with a message that stays until they close it. The choice applies once, at the first join. A new invitation for the same address keeps the choice. A person who is a member already keeps their own choice.

## Check

1. Each run makes one import per set of at most 1000 rows, in the import log of the community (the page "Invite from a file", "Earlier imports"), made by the account of `--as`. The report lists their identifiers. The log shows each row with its result.
2. A row `held` or `failed` did not get its mail: "Send the mails that were not sent" in the log sends it later.
3. The pending invitations: `GET /v1/communities/{community}/invitations` (the API, ability `communities:read`) lists the people who did not join yet, each with `hidden_from_member_list`. The page of the members lists them without the choice.
4. The log has one line `Audience import run` per run, with the identifiers of the community, of the account and of the imports, the counts, `dry_run` and `stopped`. It never holds an address. The lines `Invitation import checked` of a dry run carry `audience_dry_run`: their import was never kept.

## After the move

1. Delete the export and the mapping file in the container and on the server, and from every other place where they were copied (a download folder, a shared drive). Tell the owner that they are deleted:

   ```bash
   docker compose -f compose.production.yaml exec -T app rm -r /tmp/audience
   rm -r /root/audience
   ```

2. The records of the imports hold the addresses of their rows: `retention:prune` deletes them 37 days after each confirm, as the invitations.
