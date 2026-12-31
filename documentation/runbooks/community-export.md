# Community export

Use this runbook when the owner of a community asks for an export of its data. The DPA promises it (section 9, GDPR art. 28(3)(g)). The owner writes to contact@developassion.be. A self-service export for owners does not exist yet.

The export is a copy of personal data: names, email addresses, posts, files. Handle it with care.

## Steps

1. Check that the request comes from the email address of the owner's account. Open the community in the database or the admin tools and compare the address with the owner's email. If the address differs, do not export. Ask the owner to write again from the account address.
2. Find the slug of the community (the last part of its address, for example `gardeners`).
3. Run the command on the server, in the application container:

   ```bash
   php artisan communities:export gardeners
   ```

   The command prints the absolute path of one zip file, under `exports/` of the `local` disk: `community-<slug>-<YYYYMMDD-HHMMSS>.zip`.

   Only the user of the application can read the file. With Docker, copy it out as the [guide](../../SELF_HOSTING.md#run-an-artisan-command) says. Without Docker, run the command as the user of PHP-FPM (`sudo -u www-data php artisan communities:export gardeners`): it refuses root. An export cleans up after itself, also when the server stops: there is no archive then, so run the command again.

   The command needs two times the size of the images and of the course files, and 1 GB must stay free. It stops with a sentence that names both numbers when the server has less.

4. Do not add `--with-direct-messages` by default. Direct messages are private between their participants. The option also adds the reports on direct messages to `moderation.json`. Use the option only when the owner asks for them in the request and you decided that the request is valid (for example, a legal duty of the owner). Then run `php artisan communities:export gardeners --with-direct-messages`.
5. The stored films of the replays are not in the file: `events.json` has the size of each one, and the `README.txt` says so. When the owner wants them all in one file, run `php artisan communities:export gardeners --with-films`. The file is then as large as the films together. With this option the command also needs the size of the films, and 15 GB must stay free. It also stops with a sentence when the server does not let it open so many films: the sentence then names the limit to raise. A film that is not on the server any more, that the application may not read, or that goes while the command runs is named in the `README.txt` and in the log: look there before you delete anything. A film that is there and cannot be opened stops the command, and its message names the event. With [another disk](../../SELF_HOSTING.md#another-disk-for-the-files), the command also stops, with and without films, when this disk is away: the message names the place and says what to do, and there is no export file. Another way without a large file: the owner, the admins and the host of an event save its film with "Download the film" on the page of the event.
6. Open the zip file and read `README.txt`. Check that the files you expect are there. Do not read the content for other reasons.
7. Send the file to the owner through a link that expires (for example a file sharing link that ends after a few days, with a password sent in another message). Never attach the file to an email.
8. Tell the owner that the file contains the email addresses of the members and, in `moderation.json`, who reported what, and that the owner is responsible for it from then on. Tell them also what the file leaves out: the lessons that the members marked as done and their quiz results are only in the export of each member ([member data export](member-data-export.md)). The quizzes with their questions are in `quizzes.json`. The `README.txt` in the file says the same.
9. The file stays on the server for `RETENTION_EXPORTS_DAYS` days (7 by default). Then `retention:prune` deletes it. No backup of the guide holds it. If the owner confirms the download earlier, delete the file yourself, and the copy that you made on the way.

## Check

1. `php artisan retention:prune --dry-run` shows the number of export files that are due for deletion in the `exports` line.
2. The log has one line `Community exported` with the community identifier. It never holds the content.
