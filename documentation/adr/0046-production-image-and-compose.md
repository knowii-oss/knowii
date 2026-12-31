# 0046. One production image, one Compose project with five services

- Status: Accepted, amended by [0054](0054-email-delivery-the-mail-queue-the-budget-bounces-and-the-one-click-stop.md) (point 6: the service `queue-mail`, the worker of the notification mail), amended in place on 2026-12-20 (#1172: point 15 and points 17 to 23, the server fetches each new image by itself, and the logs of the containers)
- Date: 2026-11-15
- Issue: #1172
- Pull request: #1490

## Context

Knowii runs in development in the Sail image (`docker/8.5`): Ubuntu, Node.js, Xdebug, Swoole, Supervisor, the development server of Artisan. It must not run in production. The acceptance environment (planned for `staging.knowii.net`) and the later production need one image that contains only what the application needs, starts the same way everywhere, and can be pulled by a server that never builds anything.

The application needs four long-running processes (the web server, the queue worker, Reverb and the scheduler) and PostgreSQL. `SELF_HOSTING.md` describes them for a host with PHP-FPM, nginx and Supervisor. The old `deploy.yml` workflow did not deploy anything itself: it rebased the `production` branch on `main`, and a service that watched that branch did the rest.

## Decision

### The image

1. One `Dockerfile` at the root with four stages: PHP with the extensions, Composer without dev packages, the Vite build, and the runtime. The runtime has no Composer, no Node.js, no test code and no Git folder (`.dockerignore`).
2. FrankenPHP in classic mode (no worker mode). One binary serves HTTP and runs PHP, so the image needs neither nginx nor PHP-FPM nor a process manager. Classic mode keeps the request model of PHP-FPM: no state survives a request, so the code needs no change. Worker mode would be faster, but it demands code that is safe to keep in memory (static state, singletons) and is not a goal of this decision.
3. The PHP extensions are the ones the code uses: `pdo_pgsql`, `pcntl`, `intl`, `zip`, `exif`, `gd` (with WebP, for the re-encoding of uploads) and `opcache`, and `bcmath`: no package requires it, several use it when it is there. Redis is not installed: sessions, cache and queue use the database.
4. The image runs as a non-root user, listens on port 8000, sets `expose_php=Off` (#887) and writes logs to stderr.
5. The image does not depend on the environment. The `VITE_*` values that Vite writes into the JavaScript at build time are placeholders, and the entrypoint replaces them with the values of the container at start (`REVERB_HOST`, `REVERB_APP_KEY`, `REVERB_PORT`, `REVERB_SCHEME`, `APP_NAME`). The same image therefore runs in acceptance and in production. The Laravel caches (`config`, `route`, `view`, `event`) are built at start, because they need the environment.

### The stack

6. `compose.production.yaml` has five services: `app`, `queue` (`queue:work` on `broadcasts,notifications,default`, ADR 0042), `reverb`, `scheduler` (`schedule:work`) and `postgres` (PostgreSQL 18). The first four use the same image with another command. The project name is mandatory (`COMPOSE_PROJECT_NAME`), so that two environments never share a project, its volumes or its network.
7. The app and Reverb share one host name. The proxy in front sends `/app/` and `/apps/` to the `reverb` service and the rest to `app`. Both ports are published on `127.0.0.1` only.
8. Two named volumes: the database, and `storage/app` (uploads, private files, exports), shared by the four application services.
9. Only the `app` service runs `php artisan migrate --force`, at start (`MIGRATE_ON_START=true`). Its host port is fixed, so Compose cannot start a second replica that races with it. The other three services wait until `app` is healthy, which happens after the migrations. A deployment has one migration step and no extra service.

### Health checks

10. `/up` stays the cheap check of the proxy and of Compose: it answers from the framework without touching the database.
11. `php artisan app:health` is the deep check that a deployment waits on: the database answers, every migration ran, the cache works, the queue connection works, Reverb answers. It exits with 1 when a check fails. It runs on the command line, so it shows no detail to the internet. The `reverb` service uses `app:health --only=reverb` as its health check; the `queue` and `scheduler` services check that their process runs.
12. `TRUSTED_PROXIES` (`config/app.php`) tells Laravel which proxies to trust for `X-Forwarded-*`. The default is none.
13. The application answers only for its own host names: the host of `APP_URL`, the names of `TRUSTED_HOSTS` (`config/app.php`, default none) and the loopback names, which the health check of the `app` service uses. Another host name gets the answer `400`, and the log names it at most once a minute, except in the local environment (`App\Http\Middleware\AnswerOnlyForOwnHostNames`). Every address that the application builds has a host name of that configuration (the host of `APP_URL`, or the name of `TRUSTED_HOSTS` that the request came by, with the port of `APP_URL` when it is not the default one) and the scheme of the request, and from a trusted proxy the application reads only `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port` and `X-Forwarded-Proto`. `APP_URL` must be a full address: without a host in it, every address answers `503`, the health check too.

### The workflows

14. `image.yml` builds the image on every pull request (no push, with a cache, and a small smoke test) and, on a push to `main`, builds it again and, only when the repository variable `PUBLISH_IMAGE` is `true` (not set by default), pushes `ghcr.io/<owner>/<repo>:main` and `:sha-<short>` with the permissions `contents: read` and `packages: write`.
15. No workflow deploys. Nothing connects from GitHub to a server, and GitHub holds no secret of a server: the server fetches each new image by itself (points 17 to 22). The skeleton workflow that was planned to connect to the server is removed (#1172, 2026-12-20).
16. `deploy.yml` is removed. The `production` branch mechanism it drove is not used by this decision.

### The update on the server (2026-12-20, #1172)

17. A systemd timer on the server (`deploy/server/knowii-update@.timer`) runs `deploy/server/knowii-update.sh` every 5 minutes, one service instance per Compose project. The settings are environment values in a file of the server (`/etc/knowii-update/<name>.env`, from `knowii-update.env.example`): the folder of the project, the image and the tag that it follows (`ghcr.io/knowii-oss/knowii:main` by default; an acceptance environment follows `main`, another instance a `sha-` tag, or a release tag once releases are published), the source repository (`knowii-oss/knowii` by default), the folder of the legal texts. The script holds no value of a server.
18. Each run asks the registry for the digest of the followed tag (`docker buildx imagetools inspect`, or a pull of the tag when the buildx plugin is not there or gives no answer). When it changed, the script notes the image that runs, pulls the new one by its digest, and reads its commit from the label `org.opencontainers.image.revision` that `image.yml` writes: 40 hexadecimal characters, or the image is refused. It downloads the archive of that commit from the source repository of its settings, never from an address that the image names, and takes two things from it: the Compose file and the folder of the legal texts (`KNOWII_LEGAL_DIR`, empty by default). Each must be a plain file or a folder of plain files. It never runs a downloaded file.
19. The Compose file of the server is the one that runs, and only a person changes it: what the containers may do on a server is the decision of its operator. The script compares it with the Compose file of the commit, and writes one line at each run while the two differ, until the operator updates the file. It never uses or runs the downloaded file, and keeps it only in its state folder, to compare. The values of a server stay in `.env` and in an optional override file, which the script never writes.
20. Then it copies the legal texts into the volume, starts the new image by its digest (`KNOWII_IMAGE`), waits until every service is healthy (`up --wait`), and runs `php artisan app:health`. It records the new image as deployed only after that check passed. When a step fails, it puts the legal texts and the image of before back, starts them and checks them again, and exits with a code of its own. It records the digest that failed and does not try it again: each later run names it and says how to clear the record. The next digest of the tag is tried. A record written before the first change lets the next run roll back a run that stopped before its end (a reboot, a stop of Docker, the time limit of the unit). When a roll back fails, or the image that runs is one that failed, the script stops at each run until a person acts.
21. One run at a time (a lock in the state folder of the unit, a folder of the user with the mode 700). After a success, the script removes the images that this instance pulled itself, except the one that runs and the one before it. It never removes an image that it did not pull, or that a container uses.
22. The first start of an instance is by hand (`documentation/runbooks/deploy-and-roll-back-acceptance.md`): the script starts only a project that already runs. An nginx site template (`deploy/server/nginx-site.conf.template`) gives the proxy of point 7 for one instance: the host name, the certificate, the two ports, the live connections, the limits of the body of `SELF_HOSTING.md`, and the address of the visitor from a file of the operator.

### The logs of the containers (2026-12-20, #1172, ADR 0030)

23. Every service of `compose.production.yaml` writes its log with the `local` driver, at most 3 files of 10 MB, whatever the Docker settings of the server. No option of the `local` or `json-file` driver limits the age of a log, and a log goes with its container. So the script of point 17 recreates every container of the project, the database too, with the same image and the same volumes, once the oldest one is older than `LOG_DAILY_DAYS` minus 1 days, at a set hour of the day (`KNOWII_RENEW_HOUR`), or at any hour once it is older than `LOG_DAILY_DAYS` days minus 12 hours. It reads `LOG_DAILY_DAYS` from the `.env` of the project: the number that the privacy policy shows (14 by default). No log line stays longer than that. The renewal comes before the question to the registry, so a registry that does not answer never delays it. The application stops for up to a minute or two: the `app` service builds its caches and checks the migrations before it is healthy, and the other services wait for it. `postgres` gets 60 seconds to stop cleanly. An operator who turns the renewal off (`KNOWII_RENEW_CONTAINERS=false`) holds the days another way.
24. **The backups** (2026-12-31, #1182) are the work of another script of the server, `deploy/server/knowii-backup.sh`: [ADR 0105](0105-a-server-has-encrypted-snapshots-from-a-script-outside-of-the-application.md).

## Consequences

1. A migration runs on a database that the previous version still uses during a roll back. A migration must therefore stay compatible with the previous version (add before you remove, in two releases), as `documentation/conventions/rules.md` already asks for destructive changes.
2. The JavaScript files change at container start. Their names carry the hash of the build, not of the values of the environment: if `REVERB_HOST` changes while the tag stays the same, a browser that kept the old file for a year (`immutable`) keeps the old value. Change the value and the tag together, or wait for a new build.
3. The `VITE_*` values in a `.env` do not work in production: the entrypoint reads the server values.
4. Scaling the web service needs another way to run the migrations (a one-shot service or `migrate --isolated`).
5. FrankenPHP is an extra dependency on the image side. The Sail image and `docker-compose.yml` do not change.
6. A merge to `main` reaches an instance that follows `main` within some minutes, without a person. A new image whose migrations need a new value of `.env` fails its check and the image of before runs again: set the value, then clear the record of the digest.
7. A change of `compose.production.yaml` reaches a server only when its operator updates the file; until then, the log of each run says that the files differ. A new image that needs the new file fails its check, and the image of before runs again. A value of one server never goes in that file.
8. A roll back keeps the migrations of the failed image (consequence 1). When the code of before cannot read them, the operator fixes forward or restores the database from its backup (the runbook).
9. A new image recreates the application services, not `postgres`. So the renewal of point 23 comes about once every `LOG_DAILY_DAYS` minus 1 days, and the application stops for up to a minute or two at that hour.

## Alternatives considered

1. PHP-FPM and nginx in one image with Supervisor: two servers and a process manager to maintain, and logs to merge, for no gain over one binary.
2. FrankenPHP in worker mode: faster, but the code is not reviewed for state that survives a request.
3. A one-shot `migrate` service: clean, but a sixth service. The fixed port of `app` already prevents the race.
4. Build the image on the server: slow, and it needs Node.js and Composer there. The server pulls a tested image instead.
5. Redis for cache, sessions and queue: not used by the application (ADR 0008 and `SELF_HOSTING.md`).
6. A workflow that connects to the server to deploy (a key over a private network, a webhook on the server, a runner on the server): each one needs a way in to the server and a secret of the server in GitHub. The server that pulls needs neither.
7. The `journald` log driver with an age limit in `journald.conf`: the limit holds for the whole journal of the host, every other service of the server too, and it needs a file of the system configuration. The recreation of the containers keeps the rule inside the project.
8. A size limit only: a quiet container never fills it, so a log line could stay for months.
9. Read the source repository from the label `org.opencontainers.image.source` of the image: the source is a setting of the server instead, so the image decides only which commit is read.
10. The script installs the Compose file of each commit: the repository would then decide what the containers may do on each server. The operator keeps that decision, and the script only says when the files differ.
