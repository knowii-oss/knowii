# Deploy and roll back acceptance

Use this runbook to set up an acceptance environment that follows `main` by itself, to watch it, to stop it, and to go back to an image by hand. The same steps work for any instance that runs `compose.production.yaml`: another instance follows a `sha-` tag, or a release tag once releases are published.

The server fetches each new image itself ([ADR 0046](../adr/0046-production-image-and-compose.md)). Nothing connects from GitHub to the server, and GitHub holds no secret of a server. A systemd timer runs `deploy/server/knowii-update.sh` every 5 minutes. When the followed tag points at a new image, the script:

1. Notes the image that runs now.
2. Pulls the new image by its digest, and reads its commit from the label `org.opencontainers.image.revision`.
3. Downloads the archive of that commit from the source repository of its settings (`KNOWII_SOURCE_REPOSITORY`, a public download from GitHub). It takes the folder of the legal texts and the Compose file of the commit from it. It never runs a downloaded file.
4. Starts the new image with the Compose file of the server, which only a person changes. It compares that file with the Compose file of the commit, and writes a line at each run while the two differ (see "Update the Compose file").
5. With `KNOWII_BACKUP`, makes a snapshot. When it fails, nothing changes, and the next try is an hour later. While a restore is not finished, the script does nothing. Then it copies the legal texts into the volume, starts the new image, waits until every service is healthy, and runs `php artisan app:health`. Only then does it record the new image as deployed.
6. When a step fails: puts the legal texts and the image of before back, records the digest that failed, and exits with code 3. The next runs skip that digest.
7. Removes the old images that it pulled itself. It keeps the image that runs and the image before it, and never touches an image that another instance pulled.

Placeholders below: `<name>` is the name of the instance for systemd (for example `acceptance`), `<folder>` is the folder of the Compose project, `<commit>` is a full commit of `main`, `<state>` is `/var/lib/knowii-update/<name>`.

## First start

Do these steps once, by hand. The timer starts only an instance that already runs.

1. Make the folder, and get the Compose file and the settings of a known commit:

   ```bash
   mkdir -p <folder> && cd <folder>
   curl -fsSL -o compose.production.yaml https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/compose.production.yaml
   curl -fsSL -o .env https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/.env.production.example
   chmod 600 .env
   ```

   Keep one Compose file per folder. A value of this server (a port, a name) goes in `.env`, or in an override file that you name in `KNOWII_COMPOSE_OVERRIDE_FILE`. The script never writes `.env` or the override file.

2. Fill in `.env` as "First start" in the Docker section of `SELF_HOSTING.md` says: `COMPOSE_PROJECT_NAME` (one name per environment), `APP_URL`, the Reverb values, `LEGAL_OPERATOR`, `LEGAL_CONTACT_EMAIL`, and every `CHANGE_ME`. Make the secrets on the server, never in a chat or a file of a repository. Keep `ROBOTS_ALLOW_INDEXING=false`. `LOG_DAILY_DAYS` (14 when it is not set) is the number of days of logs that the privacy policy shows: the script reads it for the age of the container logs.

3. The proxy. Fill in the template with your values, test, then reload (never restart nginx):

   ```bash
   curl -fsSL -o /tmp/knowii-site.conf https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/deploy/server/nginx-site.conf.template
   sed -e 's|<HOST_NAME>|<your host name>|g' \
       -e 's|<CERTIFICATE_FILE>|<your certificate file>|g' \
       -e 's|<CERTIFICATE_KEY_FILE>|<your key file>|g' \
       -e 's|<APP_PORT>|3400|g' -e 's|<REVERB_PORT>|3401|g' \
       -e 's|<REAL_IP_INCLUDE>|<your file of the real address>|g' \
       /tmp/knowii-site.conf > /etc/nginx/sites-available/<name>.conf
   ln -s /etc/nginx/sites-available/<name>.conf /etc/nginx/sites-enabled/
   nginx -t && systemctl reload nginx
   ```

   The ports are `KNOWII_APP_PORT` and `KNOWII_REVERB_PORT` of `.env` (3400 and 3401 by default). The file of the real address is yours: `set_real_ip_from` for the address ranges of the proxy or CDN in front, and `real_ip_header`. The template has no default server: the default server of step 7 of `SELF_HOSTING.md` refuses the other host names.

   The access log of nginx holds the addresses of the visitors. Keep it no longer than `LOG_DAILY_DAYS`: on Ubuntu, `/etc/logrotate.d/nginx` rotates it daily and keeps 14 old files; set `rotate 13` there, or add `access_log off;` to the site. The template writes no line for the addresses of a live room.

4. Copy the legal texts of the same commit into the volume. For an acceptance environment of the hosted instance, the folder is `deploy/<instance>/legal`. Another operator uses their own texts (`SELF_HOSTING.md`, "Legal pages"):

   ```bash
   mkdir -p /tmp/knowii-legal
   curl -fsSL https://github.com/knowii-oss/knowii/archive/<commit>.tar.gz | tar -xz -C /tmp/knowii-legal --strip-components=4 knowii-<commit>/deploy/<instance>/legal
   tar -c -C /tmp/knowii-legal . | docker compose -f compose.production.yaml run --rm --no-deps -T --entrypoint sh app -c 'mkdir -p /app/storage/app/legal && tar -x -C /app/storage/app/legal'
   ```

5. Start the stack and run the deep check:

   ```bash
   KNOWII_IMAGE=ghcr.io/knowii-oss/knowii:sha-<short commit> docker compose -f compose.production.yaml up -d --wait --wait-timeout 300
   docker compose -f compose.production.yaml exec -T app php artisan app:health
   ```

   `app:health` prints one line per check and exits with 1 when one fails. `docker compose -f compose.production.yaml ps` shows `healthy` for every service.

## Install the timer

1. Get the four files of `deploy/server/` at the same commit, read the script, and install them:

   ```bash
   base=https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/deploy/server
   curl -fsSL -o /tmp/knowii-update "$base/knowii-update.sh"
   install -m 0755 /tmp/knowii-update /usr/local/bin/knowii-update
   curl -fsSL -o /etc/systemd/system/knowii-update@.service "$base/knowii-update@.service"
   curl -fsSL -o /etc/systemd/system/knowii-update@.timer "$base/knowii-update@.timer"
   install -d -m 0700 /etc/knowii-update
   curl -fsSL -o /etc/knowii-update/<name>.env "$base/knowii-update.env.example"
   chmod 600 /etc/knowii-update/<name>.env
   ```

2. Edit `/etc/knowii-update/<name>.env`: `KNOWII_DIR=<folder>`, `KNOWII_COMPOSE_FILE` if your file has another name, `KNOWII_FOLLOW_TAG=main`, and `KNOWII_LEGAL_DIR=deploy/<instance>/legal` for the hosted instance (empty for another operator, who copies their own texts by hand). Read the comments of the file for the other settings. With backups (`SELF_HOSTING.md`, "Backup"), set `KNOWII_BACKUP=<name>`: each update makes a snapshot first. A script that you installed before 2026-12-31 does not know this setting: install it and its unit again.

3. Run it once by hand, then start the timer:

   ```bash
   systemctl daemon-reload
   systemctl start knowii-update@<name>.service
   journalctl -u knowii-update@<name>.service -n 50 --no-pager
   systemctl enable --now knowii-update@<name>.timer
   ```

   The first run records the image that runs. When `main` has a newer image, it deploys that image at once.

## Read its log

1. `systemctl list-timers 'knowii-update@*'`: the time of the last run and of the next one.
2. `journalctl -u knowii-update@<name>.service --since today`: every line of the script starts with `knowii-update:`. A run with nothing to do writes no line of the script.
3. The words to look for:
   1. `deployed <image> (commit <commit>)`: a new image runs and passed its deep check.
   2. `differs from`: the Compose file of the commit of the image that runs is not the one of the server. The line comes at each run until you update the file. See "Update the Compose file".
   3. `rolled back: <image> runs again`: the new image failed, the image of before runs, exit code 3.
   4. `a run stopped before its end`: a run was cut (a reboot, a stop of Docker, the time limit of the unit). The next run put the image of before back, exit code 3.
   5. `skipped <image>`: the followed tag still points at the image that failed, exit code 2. The line says how to clear the record.
   6. `refused <image>`: the new image did not pass a check before the start (its label, its files). Nothing stopped, exit code 2.
   7. `the roll back failed`, `a roll back failed before`, `is the one that failed`: no image runs well, exit code 4. The script does nothing more until a person acts (next sections).
   8. `renewing the containers`: the renewal of the logs (below).
4. `systemctl --failed` lists the service after a run with exit code 1 to 4.
5. To see which image the servers will fetch: `docker buildx imagetools inspect ghcr.io/knowii-oss/knowii:main`. Without the buildx plugin, `docker pull ghcr.io/knowii-oss/knowii:main` shows the digest.

## Update the Compose file

The script never changes the Compose file of the server: you do it. When the log says `differs from`, the commit of the image that runs has another `compose.production.yaml` (a new service, a new command, a new limit). The line names the commit and comes at each run until the two files are the same.

1. Read the difference. The script keeps the file of the commit, only to compare, in `<state>/commit-compose`: `diff <folder>/compose.production.yaml <state>/commit-compose`. The same file is at `https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/compose.production.yaml`.
2. Read the release notes and `.env.production.example` of the commit for new values, and set them in `.env` first.
3. Replace the file and start the stack with the image that runs:

   ```bash
   cd <folder>
   curl -fsSL -o compose.production.yaml https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/compose.production.yaml
   KNOWII_IMAGE="$(cat <state>/deployed)" docker compose -f compose.production.yaml up -d --wait --wait-timeout 300
   docker compose -f compose.production.yaml exec -T app php artisan app:health
   ```

   Read what the new file lets the containers do on the server before you install it. Keep your own values in `.env` or in the override file, not in this file.

## After a failed image

The script records the digest that failed in `<state>/failed` and does not try it again. The next image of the followed tag (the next merge) clears the record when it runs well.

1. Read the log of the run that failed, and the log of the app: `docker compose -f compose.production.yaml logs app`. The log of the run has the last 20 lines of each container that did not start. The whole log of this container went with it. A start that failed says its reason again with `KNOWII_IMAGE=<the image that failed> docker compose -f compose.production.yaml run --rm --no-deps app true`: it runs the start and the migrations, and nothing else.
2. Fix the cause in the repository. A new merge brings a new image.
3. To try the same image again (for example after you fixed a value of `.env`): `rm <state>/failed`. The next run tries it.
4. A roll back keeps the migrations of the failed image in the database. A migration must stay compatible with the version before it (ADR 0046). When the image that failed ran a migration that the image of before cannot read, the database is ahead of the code: the image of before can pass `app:health` and still fail on some pages. Then either fix forward (a new merge with the fix, which the timer deploys), or stop the timer, restore the snapshot of before the update: `knowii-backup list <name>` shows it with the tag `update`, and `knowii-backup restore <name> <id>` puts the database back and starts the image of that snapshot (`SELF_HOSTING.md`, "Restore").
5. When the image of before is older than [ADR 0098](../adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md) and the image that failed ran its migrations, the images in the texts need the addresses of before. Give them back with the newer image, from `<folder>`: `KNOWII_IMAGE=ghcr.io/knowii-oss/knowii@sha256:<digest of the newer image> docker compose -f compose.production.yaml run --rm --no-deps --entrypoint php app artisan files:addresses --back`.

## When the script stops (exit code 4)

The script stops in three cases: a roll back failed, the record of a cut run cannot be read, or the image that runs is the one that failed. It then does nothing at each run until a person acts.

1. Read the journal and the logs of the services.
2. Start an image that works, by hand (next section).
3. Delete the records that the log names: `<state>/blocked`, and `<state>/deploying` if it is there. The next run starts from the image that runs.

## Stop it

1. `systemctl disable --now knowii-update@<name>.timer`: no more runs. The stack keeps running.
2. To start it again: `systemctl enable --now knowii-update@<name>.timer`.

## Roll back by hand

1. Stop the timer (above), so that it does not start the newer image again.
2. Find the digest of the image to run: `<state>/deployed` holds the last image that passed its deep check, and `docker image ls --digests ghcr.io/knowii-oss/knowii` lists the images on the server. A `sha-<short>` tag of the registry works too.
3. When that image is older than ADR 0098, run `docker compose -f compose.production.yaml exec -T app php artisan files:addresses --back` first, while the newer image still runs (`SELF_HOSTING.md`, step 8).
4. Start it and run the deep check, from `<folder>`:

   ```bash
   KNOWII_IMAGE=ghcr.io/knowii-oss/knowii@sha256:<digest> docker compose -f compose.production.yaml up -d --wait --wait-timeout 300
   docker compose -f compose.production.yaml exec -T app php artisan app:health
   ```

   Set `KNOWII_IMAGE` on every `docker compose` command that starts a container: without it, Compose uses the value of `.env` or the tag `main`. If you updated the Compose file for the newer image, put the file of before back first.

5. When the timer starts again, it records the image that runs, and it deploys the followed tag when that tag points at another image. If the tag still points at the image that you left, write its digest (`sha256:...`) to `<state>/failed` before you start the timer: the script then skips it.

## The age of the logs

The privacy policy promises that a log line stays at most `LOG_DAILY_DAYS` days (14 by default). The Compose file limits the log of each container to 3 files of 10 MB, and a log goes with its container.

1. The script recreates every container of the project, the database too, with the same image and the same volumes, when the oldest one is older than `LOG_DAILY_DAYS` minus 1 days. It does it at `KNOWII_RENEW_HOUR` (04 by default, the time of the server), or at any hour once the oldest one is older than `LOG_DAILY_DAYS` days minus 12 hours (after a day without the renewal, for example a day with a fault of the registry).
2. **The application stops for up to a minute or two at that hour**: the app service builds its caches and checks the migrations before it is healthy, and the other services wait for it. The pages answer with an error of the proxy meanwhile, and the live connections connect again by themselves.
3. A new image recreates the application services only. The database container is recreated by the renewal, so the renewal comes even when `main` changes every day.

With `KNOWII_RENEW_CONTAINERS=false`, the script does not do it, and you must hold the days another way, for example with `docker compose -f compose.production.yaml up -d --force-recreate` before the oldest container is `LOG_DAILY_DAYS` days old.

## The media services

For an instance with live rooms (`SELF_HOSTING.md`, "Live rooms"). The project of `compose.media.yaml` gets a timer and a file of settings of its own, with the same script. The timer of the application never touches it.

1. Install the settings, with the script and the units of "Install the timer" in place:

   ```bash
   curl -fsSL -o /etc/knowii-update/<name>-media.env https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/deploy/server/knowii-update-media.env.example
   chmod 600 /etc/knowii-update/<name>-media.env
   ```

2. Set `KNOWII_DIR=<media folder>` and `KNOWII_APP_DIR=<folder>`. If the application has other file names, set `KNOWII_APP_COMPOSE_FILE` and `KNOWII_APP_COMPOSE_OVERRIDE_FILE` too.
3. Run it once by hand, then start the timer:

   ```bash
   systemctl start knowii-update@<name>-media.service
   journalctl -u knowii-update@<name>-media.service -n 50 --no-pager
   systemctl enable --now knowii-update@<name>-media.timer
   ```

   The first run checks the services that run and keeps their files as the way back.

**To update**, change `compose.media.yaml` or the `.env` in `<media folder>`. The next run does the rest: it pulls the images, asks the application if a live room is open, starts the services and runs `php artisan app:health --only=rooms`. It goes back to the files of before only when the new ones do not start, or when their media server does not answer the application. With an open room (`but a live room is open`, exit code 1) it waits until the room ends. A problem elsewhere never does that: the new files stay, and each run checks again until the problem is gone. The words of its log:

1. `a live room is open, so a later run does it`: nothing stopped. The script looks again every 5 minutes.
2. `they passed every check`: the services run, and people can come in.
3. `warning: ... there is a problem elsewhere, and people may not come in`, exit code 1: the media server is fine, and the line names what is not: the certificate, the DNS record or the proxy. Correct it. You do not start anything: the next run checks again, and says `they passed every check`.
4. `warning: the application does not answer or cannot check the media server`, exit code 1: the application is away, for example during an update of its own, or the clocks of two servers differ. The line above it says more. The services stay, and the next run checks again. When this comes back for more than a few runs, look at the application.
5. `going back to the ones that passed last`, then `run again`: the new files failed, exit code 3. The next runs say `skipped the files` (exit code 2) until you change them, start them by hand or delete `<state>/failed`.
6. `look at the settings of the application`, exit code 1: neither the new files nor the ones of before answer the application, but both start. Compare `ROOMS_API_URL`, `ROOMS_API_KEY` and `ROOMS_API_SECRET` in its `.env` with the media project. The new files start again when the application can say that no room is open.
7. `could not say if a live room is open`: nothing changed, exit code 1. The application does not run, or it does not reach the media server. After a change of the key or the secret this always happens, because the two sides differ: start both by hand while no room is open.
8. `so they stay`, exit code 1: files that worked before, or that you started, do not work now. Run `php artisan app:health --only=rooms` in the application and correct what it names. The next run tries again.
9. `The next runs do nothing`: no files start, exit code 4. Look at `docker compose -f compose.media.yaml --profile rooms logs` in `<media folder>`, correct what it names, start the services by hand, then delete `<state>/blocked`.
10. `the media services need a project of their own`: the `.env` of the media folder sets `COMPOSE_PROJECT_NAME`. Take the line out.

`<state>` is `/var/lib/knowii-update/<name>-media`. `passed.yaml` in it holds the files that worked last with their values, the secret too (mode 600).

The two timers renew the containers at different hours (`KNOWII_RENEW_HOUR`: `04` for the application, `05` for the media services), because the check of the media services needs the application. Keep them apart when you change one.

## Check

1. `systemctl list-timers 'knowii-update@*'` shows the timer.
2. After a merge to `main`, the journal shows `deployed` within some minutes, and `docker compose -f compose.production.yaml ps` shows every service `healthy`.
3. `docker inspect --format '{{.HostConfig.LogConfig}}' <container>` shows the `local` driver with `max-size` and `max-file`.
