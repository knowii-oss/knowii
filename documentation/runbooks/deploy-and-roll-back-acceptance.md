# Deploy and roll back acceptance

Use this runbook to set up an acceptance environment that follows `main` by itself, to watch it, to stop it, and to go back to an image by hand. The same steps work for any instance that runs `compose.production.yaml`: production follows a release tag instead of `main`.

The server fetches each new image itself ([ADR 0046](../adr/0046-production-image-and-compose.md)). Nothing connects from GitHub to the server, and GitHub holds no secret of a server. A systemd timer runs `deploy/server/knowii-update.sh` every 5 minutes. When the followed tag points at a new image, the script:

1. Notes the image that runs now.
2. Pulls the new image by its digest, and reads its commit from the label `org.opencontainers.image.revision`.
3. Downloads the archive of that commit from GitHub (a public download). It takes the Compose file and the folder of the legal texts from it. It never runs a downloaded file.
4. Checks the Compose file with `docker compose config` before anything stops.
5. Copies the legal texts into the volume, starts the new image, waits until every service is healthy, and runs `php artisan app:health`.
6. When a step fails: puts back the Compose file, the legal texts and the image of before, records the digest that failed, and exits with code 3. The next runs skip that digest.
7. Removes the old images of the platform. It keeps the image that runs and the image before it.

Placeholders below: `<name>` is the name of the instance for systemd (for example `acceptance`), `<folder>` is the folder of the Compose project, `<commit>` is a full commit of `main`.

## First start

Do these steps once, by hand. The timer starts only an instance that already runs.

1. Make the folder, and get the Compose file and the settings of a known commit:

   ```bash
   mkdir -p <folder> && cd <folder>
   curl -fsSL -o compose.production.yaml https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/compose.production.yaml
   curl -fsSL -o .env https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/.env.production.example
   chmod 600 .env
   ```

   Keep one Compose file per folder. A value of this server (a port, a name) goes in `.env`, or in an override file that you name in `KNOWII_COMPOSE_OVERRIDE_FILE`: the script replaces the Compose file at each new image, and never writes `.env` or the override file.

2. Fill in `.env` as "First start" in the Docker section of `SELF_HOSTING.md` says: `COMPOSE_PROJECT_NAME` (one name per environment), `APP_URL`, the Reverb values, `LEGAL_OPERATOR`, `LEGAL_CONTACT_EMAIL`, and every `CHANGE_ME`. Make the secrets on the server, never in a chat or a file of a repository. Keep `ROBOTS_ALLOW_INDEXING=false`.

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

2. Edit `/etc/knowii-update/<name>.env`: `KNOWII_DIR=<folder>`, `KNOWII_COMPOSE_FILE` if your file has another name, `KNOWII_FOLLOW_TAG=main`, and `KNOWII_LEGAL_DIR=deploy/<instance>/legal` for the hosted instance (empty for another operator, who copies their own texts by hand). Read the comments of the file for the other settings.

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
   1. `deployed <image> (commit <commit>)`: a new image runs.
   2. `rolled back: <image> runs again`: the new image failed, the image of before runs, exit code 3.
   3. `skipped <image>`: the followed tag still points at the image that failed, exit code 2. The line says how to clear the record.
   4. `refused <image>`: the new image did not pass a check before the start (its label, its Compose file, its legal texts). Nothing stopped, exit code 2.
   5. `the roll back failed`: no image runs well, exit code 4. Act by hand (next sections).
   6. `renewing the containers`: the daily renewal of the logs (below).
4. `systemctl --failed` lists the service after a run with exit code 1 to 4.
5. To see which image the servers will fetch: `docker buildx imagetools inspect ghcr.io/knowii-oss/knowii:main`. Without the buildx plugin, `docker pull ghcr.io/knowii-oss/knowii:main` shows the digest.

## After a failed image

The script records the digest that failed in `/var/lib/knowii-update/<name>/failed` and does not try it again. The next image of `main` (the next merge) clears the record when it runs well.

1. Read the log of the run that failed, and the log of the app: `docker compose -f compose.production.yaml logs app`.
2. Fix the cause in the repository. A new merge brings a new image.
3. To try the same image again (for example after you fixed a value of `.env`): `rm /var/lib/knowii-update/<name>/failed`. The next run tries it.

A roll back keeps the migrations of the failed image in the database. A migration must stay compatible with the version before it (ADR 0046).

## Stop it

1. `systemctl disable --now knowii-update@<name>.timer`: no more runs. The stack keeps running.
2. To start it again: `systemctl enable --now knowii-update@<name>.timer`.

## Roll back by hand

1. Stop the timer (above), so that it does not start the newer image again.
2. Find the digest of the image to run: the record of the last image that the script started is `/var/lib/knowii-update/<name>/deployed`, and `docker image ls --digests ghcr.io/knowii-oss/knowii` lists the images on the server. A `sha-<short>` tag of the registry works too.
3. Start it and run the deep check, from `<folder>`:

   ```bash
   KNOWII_IMAGE=ghcr.io/knowii-oss/knowii@sha256:<digest> docker compose -f compose.production.yaml up -d --wait --wait-timeout 300
   docker compose -f compose.production.yaml exec -T app php artisan app:health
   ```

   Set `KNOWII_IMAGE` on every `docker compose` command that starts a container: without it, Compose uses the value of `.env` or the tag `main`. When the Compose file of the newer image does not fit the older image, the script kept the file of before in `/var/lib/knowii-update/<name>/compose.previous.yaml`.

4. When the timer starts again, it records the image that runs, and it deploys the followed tag when that tag points at another image. If the tag still points at the image that you left, write its digest (`sha256:...`) to `/var/lib/knowii-update/<name>/failed` before you start the timer: the script then skips it.

## The age of the logs

The privacy policy promises that a log line stays at most 14 days. The Compose file limits the log of each container to 3 files of 10 MB, and a log goes with its container. Once a day, at `KNOWII_RENEW_HOUR` (04 by default, the time of the server), the script recreates every container of the project when the oldest one is older than 13 days, with the same image and the same volumes. **The application stops for some seconds at that hour**: the pages answer with an error of the proxy, and the live connections connect again by themselves. A deployment recreates the containers too, so on acceptance the renewal is rare.

With `KNOWII_RENEW_CONTAINERS=false`, the script does not do it, and you must hold the 14 days another way, for example with `docker compose -f compose.production.yaml up -d --force-recreate` at least every 13 days.

## Check

1. `systemctl list-timers 'knowii-update@*'` shows the timer.
2. After a merge to `main`, the journal shows `deployed` within some minutes, and `docker compose -f compose.production.yaml ps` shows every service `healthy`.
3. `docker inspect --format '{{.HostConfig.LogConfig}}' <container>` shows the `local` driver with `max-size` and `max-file`.
