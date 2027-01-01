# 0105. A server has encrypted snapshots, from a script outside of the application

- Status: Accepted
- Date: 2026-12-31
- Issue: #1182
- Extends: [ADR 0030](0030-retention-periods-enforced-by-scheduled-tasks.md), point 4 (the periods), and [ADR 0046](0046-production-image-and-compose.md), the stack

## Context

An instance with Docker made its backup with commands by hand. A backup is worth something when it is away from the server, when its restore was tried, and when somebody hears that it stopped. It also holds what people delete later, so its age is part of the privacy policy.

A restore is needed when the application is broken or the server is gone. So nothing of a restore can need the application.

## Decision

1. **One script of the server,** `deploy/server/knowii-backup.sh`, makes the snapshots, deletes the old ones, restores and tests the restore. It is no command of the application. It needs Docker with Compose, `flock` and `curl`, and works on a new server that has nothing yet.
2. **[restic](https://restic.net), in a container with a fixed version and digest.** It encrypts before anything leaves the server, and sends only what is new. The snapshots go to a storage that speaks S3, or to a folder on another disk.
3. **Who holds the key.** The operator makes the password of the repository, and keeps it in a password manager. It is on the server in `/etc/knowii-backup/<name>.env` beside the key of the storage, and not in `.env`: every container of the application gets the values of `.env`, and it needs neither. Nobody can open a snapshot without this password, the project neither.
4. **What is in a snapshot:** the dump of the database, the files, the added disks, `.env` (with `APP_KEY`), the Compose file and the name of the image. Never the exports, the volumes `media-work` and `media-films`, the archives of `backup:run`, and the rows of `sessions`, `cache` and `cache_locks`: a restore opens no session that a person ended.
5. **The dump comes first,** and is read again before it is sent. A file never changes, so each file that the dump names is in the copy, or was deleted by a person since.
6. **The age is `RETENTION_BACKUPS_*` and nothing else.** A snapshot without one of the disks is a failed run, and the ones that are older than the longest period go on that night too.
7. **Only `init` makes a repository.** A wrong address is an error, never a new and empty place.
8. **A restore deletes no database and no file.** The database of now gets another name. Until the restore is finished, no snapshot and no update begins, and the next try takes the same snapshot. The rows of each table are compared with the numbers of the snapshot, which are counted in the same moment as the dump. Then, before a worker starts, it deletes what must not happen twice: the emails that waited in the queue `mail` or in `notification_mail_waits`, and the open questions to a new owner. A new task that sends an email at a later moment by a mark in the database runs once before this deletion, as `access:remind` does. The notifications and the jobs of the other queues stay. A version of the application without one of these tables or commands is restored too. An `.env` that is there stays, when its `APP_KEY` or one of its `APP_PREVIOUS_KEYS` is the key of the snapshot.
9. **Who hears of a failure.** The script tells `app:health` through `storage/app/backups.json`, and a service outside through `BACKUP_PING_URL`. The check is a warning in a full run: a backup that failed never undoes an update. A fault of the storage or of a test stays a warning until the same work passes.
10. **`knowii-update` makes a snapshot before it changes anything** (`KNOWII_BACKUP`), and does not begin when that fails. The next try is an hour later.
11. **The restore is tested each quarter,** in a project of its own. The test refuses a Compose file that could reach the instance.
12. `backup:run` stays for an instance without Docker.

## Consequences

1. Whoever loses the password loses every snapshot. The guide says it at the step that makes it.
2. The script deletes the old snapshots, so its key can delete each one. `SELF_HOSTING.md` has the way to a second copy: another computer fetches it with a key that only reads.
3. Up to one day of work is lost with the server.
4. A restore brings back what people deleted after the snapshot. The files of the folder `removals` come from the newest snapshot, whatever the day of the database is. Each start of the application does what they say once more, also for a deleted account ([ADR 0104](0104-a-person-can-take-themselves-out-of-a-replay.md), point 14, `SELF_HOSTING.md`, "What stays deleted after a restore").
5. A place of the files with S3 is not in a snapshot in this version: the run fails with its name.

## Alternatives considered

1. A command of the application (`backup:run` with the driver of S3 and the password of its archive): it cannot restore, it needs a running application, and it sends every file again each night.
2. A continuous archive of the database (WAL): it loses minutes in place of a day, and needs a service of its own that somebody must watch. The files would still need this script.
3. A copy of the disk by the company of the server: it is at the same company, it is not encrypted with a key of ours, and it does not follow the periods of the policy.
4. The password in `.env`: one file less, but in every container.
5. A key that cannot delete: the storage would keep each snapshot for longer than the policy says.
