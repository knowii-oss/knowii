# Self-hosting Knowii

Knowii is free and open source (AGPL). You can install it on your own server. This guide explains how to install, configure, run, and update a Knowii instance.

## What you need

| Component                     | Version                      | Notes                                                                          |
| ----------------------------- | ---------------------------- | ------------------------------------------------------------------------------ |
| Linux server with root access | Ubuntu 24.04 LTS recommended | Other distributions work, but the commands in this guide are for Ubuntu.       |
| PHP (CLI and FPM)             | 8.5                          | The required version is in `composer.json`. See the extensions below.          |
| Composer                      | 2                            |                                                                                |
| Node.js and npm               | Node.js 26, npm 11           | Only to build the front-end assets. The Node.js version is in `.nvmrc`.        |
| PostgreSQL                    | 18                           | The development version is in `docker-compose.yml`.                            |
| Web server                    | nginx (or equivalent)        | Serves the application and proxies the WebSocket server, both over HTTPS.      |
| Email provider                | Any                          | Resend by default. Any Laravel mailer works (SMTP, Postmark, Amazon SES, ...). |

You do not need Redis: sessions, the cache, and the job queue use the database.

The required PHP extensions are: `ctype`, `curl`, `dom`, `exif` (the orientation of an uploaded photo), `fileinfo`, `gd` with WebP (the uploaded images), `iconv`, `intl`, `mbstring`, `openssl`, `pcntl` (used by the queue worker for job timeouts), `pdo_pgsql`, `sodium`, `tokenizer`, `xml`, and `zip`. To list what Composer requires, run `composer check-platform-reqs --no-dev`.

On Ubuntu, the PHP 8.5 packages are in the `ondrej/php` PPA:

```bash
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.5-cli php8.5-fpm php8.5-curl php8.5-gd php8.5-intl php8.5-mbstring php8.5-pgsql php8.5-xml php8.5-zip
```

## 1. Get the code

Clone the repository and check out the release that you want to run:

```bash
git clone https://github.com/knowii-oss/knowii.git
cd knowii
git checkout <release tag>
```

## 2. Configure DNS and TLS

Knowii serves the application on your domain, and the WebSocket server on the `ws` sub-domain. Create these DNS records:

- An `A` record for `<YOUR_DOMAIN>` that points to the IP address of your server
- An `A` record for `www.<YOUR_DOMAIN>` that points to the same IP address
- An `A` record for `ws.<YOUR_DOMAIN>` that points to the same IP address

Get a TLS certificate that is valid for `<YOUR_DOMAIN>`, `www.<YOUR_DOMAIN>`, and `ws.<YOUR_DOMAIN>` (or for `*.<YOUR_DOMAIN>`). Let's Encrypt certificates are free. If Cloudflare is in front of your server, you can also use a Cloudflare Origin certificate.

## 3. Create the database

Use a dedicated database and database user. In this example, the database is `knowii` and the user is `knowiipro`.

As the `postgres` user, create the user and the database:

```sql
CREATE USER knowiipro WITH PASSWORD '<a strong password>';
CREATE DATABASE knowii OWNER knowiipro;
```

Then connect to the new database (`psql knowii`) and give the user the `public` schema:

```sql
ALTER SCHEMA public OWNER TO knowiipro;
```

## 4. Configure the environment

Copy `.env.example` to `.env`, then change the values below. The other values in `.env.example` are correct for most instances. The values that describe your instance (its address, its operator, its contact address, its footer) are in ["Instance values"](#instance-values) at the end of this step: two of them are required in production.

| Key                                                                 | Value                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| ------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `APP_TIMEZONE`                                                      | Keep `UTC`, the default: the dates of the database are in UTC, and the moments of the events and of the notification emails read them so. Each member has a time zone of their own in the profile                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| `APP_ENV`                                                           | `production`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `APP_DEBUG`                                                         | `false`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `APP_KEY`                                                           | Generated by `php artisan key:generate` (step 5)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `TRUSTED_HOSTS`                                                     | Optional: other host names that the application answers for, comma-separated, for example `www.<YOUR_DOMAIN>`. The host of `APP_URL` and the loopback names (`localhost`, `127.0.0.1`, `[::1]`) are always accepted. Another host name gets the answer `400`. A name matches as a whole: a sub-domain is another name. An entry is a name only: no scheme, no port and no dot at the end. A second name is served on the same port as `APP_URL`. The simple way for a `www` name is a redirect to the main name in the web server (step 7). To serve the application under both names, the second name goes here and in `SANCTUM_STATEFUL_DOMAINS` (below the table). A load balancer or a monitor that calls the application by an address needs that address in the list (an IPv6 address in brackets, for example `[2001:db8::1]`) |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`   | The database from step 3                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| `MAIL_MAILER`, `MAIL_FROM_ADDRESS`                                  | Your email provider and sender address. For Resend, also set `RESEND_KEY`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `MAIL_QUEUE`                                                        | `mail`: the queue of the notification mail, read by its own worker (step 6). `default` puts it on the first worker, for a host that runs one worker only: the rate limit and the hold still apply. Use one of these two names: no worker of this guide reads another queue                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `MAIL_RATE_LIMIT_PER_SECOND`                                        | `5`: notification mail sent per second, for all mail workers together. Resend allows 10 requests a second per team: the half leaves room for the sign-in links and the other account mail. `0`: no limit (your own SMTP server, `log`)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `MAIL_MONTHLY_QUOTA`                                                | Optional: the mail that the plan of your mail provider allows each month. If other products send with the same account of your mail provider, set this value lower than the limit of your plan. Empty: the monthly limit that Resend gives (with `MAIL_MAILER=resend`), else no alert and no hold. See "Mail volume" below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `MAIL_NOTIFICATION_HOLD_PERCENT`                                    | `95`: notification mail stops at this share of the monthly quota, so that the sign-in links keep a reserve (kept between `1` and `100`; `100`: no reserve)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `MAIL_ALERT_TO`                                                     | Optional: the addresses that get the alert of the mail budget and of the [backups](#backup), separated by commas (an operator or a role address, never a member). Empty: the warning in the log is the alert                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `MAIL_INVITATIONS_PER_COMMUNITY_PER_DAY`                            | `1000`: a community sends at most this many invitation mails a day (the last 24 hours). Every invitation mail counts: a single invitation, a row of an import from a file, a send again. A whole number of at least 1 (an empty or a wrong value gives 1000). See "Mail volume" below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `MAIL_INVITATIONS_PER_ACCOUNT_PER_DAY`                              | `1000`: an account sends at most this many invitation mails a day, in all its communities together (the account of the manager who sends). The same count and values as the line above                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `MAIL_INVITATIONS_PER_INSTANCE_PER_DAY`                             | `1000`: the whole instance sends at most this many invitation mails a day, in all its communities and accounts together (#1713). The same count and values as the lines above. See "Mail volume" below for a plan with a daily quota                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `MAIL_ILLEGAL_REPORTS_PER_ACCOUNT_PER_DAY`                          | `10`: one account causes at most this many mails "Against the law" to `LEGAL_CONTACT_EMAIL` in any 24 hours, over all its communities (#1394). A report over that number is stored and reaches the team of its community, without the mail. A whole number of at least 1 (an empty or a wrong value gives 10)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `MAIL_ILLEGAL_REPORTS_PER_INSTANCE_PER_DAY`                         | `100`: the whole instance sends at most this many mails "Against the law" to `LEGAL_CONTACT_EMAIL` in any 24 hours, for all its accounts and communities together. A report over that number is stored and reaches the team of its community, without the mail, and the log gets one warning with the community and the case ("Mail of a report against the law not sent: daily cap of the instance"). A whole number of at least 1 (an empty or a wrong value gives 100)                                                                                                                                                                                                                                                                                                                                                             |
| `RESEND_WEBHOOK_SECRET`                                             | Optional: the signing secret of the webhook of Resend (`whsec_...`), for the reports of bounces and complaints (#1478). Empty: the webhook route answers 404. A value that is not `whsec_` and base64 also turns the route off, with a warning in the log once a day. See "Bounces and complaints" below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| `MAIL_PROVIDER_REMOVALS_PER_HOUR`, `MAIL_PROVIDER_REMOVALS_PER_DAY` | `1` and `3`: before a sign-in link, a password reset, an address check or the confirmation of a new address to an address that Resend lists after a bounce or a complaint, the platform asks Resend to take the address off its list, at most this many times per address in an hour and in 24 hours ("Try this address again" counts too). Above the cap the email still goes, and Resend skips it                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `LEGAL_POSTAL_ADDRESS`                                              | Optional: the postal address of the operator, for the footer of the notification emails (#1478): "<operator>, <postal address>". Empty: the footer shows the operator only                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `LEGAL_OPERATOR_ACCOUNT`                                            | Optional: the email address of your own account on this instance (#1394). A member cannot report the content of the owner of a community to its team: the answer tells them to write to `LEGAL_CONTACT_EMAIL`. When this account owns that community, the answer adds "The owner of this community also runs this platform. Your email goes to them." Empty: no account is yours; a value that is not an email address is left out, with a warning in the log. A report with the reason "Against the law" also goes to `LEGAL_CONTACT_EMAIL`, without the name of the member who sent it                                                                                                                                                                                                                                              |
| `SESSION_DOMAIN`                                                    | Empty (or leave the key out): the cookies belong to the one host of the instance. See ["The cookies belong to one host"](#the-cookies-belong-to-one-host) below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| `SESSION_COOKIE`                                                    | `__Host-knowii_session`: in production the name starts with `__Host-`. See ["The cookies belong to one host"](#the-cookies-belong-to-one-host) below                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `SESSION_PATH`                                                      | `/` (the default): a `__Host-` cookie needs it                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `SESSION_SECURE_COOKIE`                                             | `true`: a `__Host-` cookie needs it                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `SESSION_ENCRYPT`                                                   | `true` (the default): the session is encrypted by default, with `APP_KEY`; an empty value keeps it on. `false`, `0`, `off` or `no` (in any case) turn it off and keep the values of the session in clear in the table `sessions`. A change of this value ends every open session                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `AUTH_PASSWORD_TIMEOUT`                                             | `900` (the default): for how many seconds a confirmation of the password holds. After it, the settings of two-factor authentication ask for the password again. An empty value, `0` and a value that is no number of seconds keep the 900 seconds                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| `PASSWORD_REFUSE_LEAKED`                                            | `true` (the default): a new password (the sign-up link page, the change, the reset) has at least 12 characters and is refused when the public service of leaked passwords (Have I Been Pwned, `api.pwnedpasswords.com`) knows it. Only the first 5 characters of the SHA-1 hash of the password leave the server, never the password or an address; when the service does not answer within 3 seconds, the password is accepted and the log gets one warning line. An empty value keeps it on; `false`, `0`, `off` or `no`: the 12 characters only, and no outside call. An instance without access to the internet sets it to `false`. A shorter password of before still signs in ([ADR 0078](documentation/adr/0078-a-sensitive-action-asks-for-a-proof-and-a-new-password-has-12-characters.md))                                  |
| `INERTIA_ENCRYPT_HISTORY`                                           | `true` (the default): after the sign-out, the page data of a member cannot be read from the history of the browser, on https. The browser encrypts the pages that it keeps in the history of a tab, and forgets the key when the session ends, so "Back" then asks the server. This protection needs https: a browser encrypts only on https (and on `localhost`, `127.0.0.1` and `[::1]`), so on plain http for another host name Knowii does not ask for the encryption, the links work, and the history of a tab keeps its pages. Behind a reverse proxy Knowii must see https (`TRUSTED_PROXIES`, below), else the protection is off, with no message. A tab that makes no request keeps what it shows until its next navigation. An empty value keeps it on; `false`, `0`, `off` or `no` (in any case) turn it off everywhere    |
| `REVERB_APP_ID`, `REVERB_APP_SECRET`                                | Unique random values                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `REVERB_APP_KEY`                                                    | A unique value, for example `knowii-<your instance name>`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| `REVERB_HOST`                                                       | `ws.<YOUR_DOMAIN>`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `REVERB_PORT`                                                       | `443`: the port that the browser connects to, so the port of your proxy                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `REVERB_SCHEME`                                                     | `https`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT`                          | `127.0.0.1` and `4201`: the WebSocket server listens locally, and nginx forwards `ws.<YOUR_DOMAIN>` to it                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| `REVERB_ALLOWED_ORIGINS`                                            | `<YOUR_DOMAIN>`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| `REVERB_APP_MAX_MESSAGE_SIZE`                                       | `10000`: the largest message of a client, in bytes. A typing signal is under 200 bytes, and the server sends identifiers only. Each connection sends at most 30 messages a second: the connection ends at the limit, and the page connects again (`config/reverb.php`)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `REVERB_APP_MAX_CONNECTIONS`                                        | Optional: at most this many open connections for the whole instance (each open page of a signed-in member is one). The server counts every connection that holds at least one channel, whoever opened it: to limit the connections of one client, set a limit per address at the proxy (for example `limit_conn` of nginx on `/app/`). Empty: no limit                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `EMAILOCTOPUS_API_KEY`                                              | Optional: the key of the EmailOctopus account of the newsletter form (and of the old waitlist list). Leave empty to hide the form.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `EMAILOCTOPUS_WAITLIST_LIST_ID`                                     | Optional: the list of the old waitlist, which takes no new address (#1574). Only `mailing-lists:prune` reads it, to delete its contacts at the end of their retention period. Leave empty on a new instance.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| `EMAILOCTOPUS_NEWSLETTER_LIST_ID`                                   | Optional: the newsletter form in the footer of the home page, `/` (#938). Leave empty to hide the form. It also needs `EMAILOCTOPUS_API_KEY` and the Turnstile keys. Use a list for this instance only: `mailing-lists:prune` deletes its unconfirmed and unsubscribed contacts (ADR 0030).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| `EMAILOCTOPUS_NEWSLETTER_CONTACT_STATUS`                            | `pending` (the visitor confirms the address by email, recommended) or `subscribed`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`                        | Cloudflare Turnstile keys (bot check). Required by the newsletter form: without them, the form is hidden. The sign-up form uses them when they are set.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `PLAUSIBLE_DOMAIN`, `PLAUSIBLE_PROXY_URL`                           | Optional: Plausible statistics (cookieless) through a proxy that receives `/api/v1/event` (for example a Cloudflare Worker). The pages send their page views there themselves and load no script of another host. A page view holds the origin and the path of the page, and of the query only the campaign keys (`utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term`, `ref`, `source`). The statistics never see the address of a page that holds a link token or a signature. Empty: no page view is sent. If you turn it on, list your provider in your privacy policy                                                                                                                                                                                                                                           |
| `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`               | Optional: sign in with an OpenID Connect provider (#1385). The three values turn it on: leave one empty and there is no button and no route. See "Sign in with an OpenID Connect provider" below.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| `OIDC_ENTITLEMENTS_URL`                                             | Optional: turns on the entitlements of the provider (#1386). The address of the read of one person, `https`, with `{subject}` once in the path. Without it the feature does not exist. See "Entitlements of the provider feed the access groups" below.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `OIDC_ENTITLEMENT_COMMUNITIES`                                      | Optional: the slugs of the communities (separated by commas) whose owner and admins may give an access group by an entitlement key. Empty means none.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `OIDC_ENTITLEMENTS_SCOPE`                                           | Optional: the scope of the client credentials grant that reads the entitlements (default `entitlements:read:subjects`).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `OIDC_ENTITLEMENTS_RESOURCE`                                        | Optional: the audience or resource parameter of that token request, when the provider needs one.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `OIDC_ENTITLEMENTS_SIGN_IN_SCOPE`                                   | Optional: the scope that the sign-in also asks when the feature is on (default `entitlements:read`): the provider links the client to the person only then.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| `OIDC_FRESH_SIGN_IN_SECONDS`                                        | Optional: an account without a password confirms the deletion of the account (#1521) and its other sensitive changes (a new API token, a change of the address, the connected accounts, "Sign out of other browsers", [ADR 0078](documentation/adr/0078-a-sensitive-action-asks-for-a-proof-and-a-new-password-has-12-characters.md)) with a new sign-in at the provider, or with a new sign-in link when it has no provider account. The sign-in must be at most this many seconds old, and the change must follow within this many seconds after it (default `300`, kept between `60` and `900`).                                                                                                                                                                                                                                   |
| `OIDC_SCOPES`                                                       | Optional: the scopes (default `openid profile email`, `offline_access` is never asked). The text of the button (`OIDC_LABEL`) is in "Instance values".                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `ROBOTS_ALLOW_INDEXING`                                             | `true` lets search engines index the public pages (default in production). `false` on a test or private instance: `robots.txt` refuses every crawler and every page sends `noindex`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `SECURITY_TXT_EXPIRES`, `SECURITY_TXT_POLICY`                       | Optional: the date after which the file is stale (ISO 8601; empty: 180 days after the current day), and the page of your security policy (`https`; empty: the security page of the application when `storage/app/legal/security.md` exists, else no `Policy` line)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `SECURITY_TXT_ENCRYPTION`, `SECURITY_TXT_ACKNOWLEDGMENTS`           | Optional (`https`): your public key for encrypted reports, and the page that thanks the reporters. `SECURITY_TXT_PREFERRED_LANGUAGES`: the languages of a report that you read (default `en`)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `COMMUNITY_RESERVED_NAMES_OWNERS`                                   | Optional: the administrators of the instance: the email addresses of their accounts (verified accounts), separated by commas. They can use a reserved community name, and they give plans to the communities ([Plans](#plans)). The names (`COMMUNITY_RESERVED_NAMES`) are in "Instance values".                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `COMMUNITY_MAX_OWNED`                                               | Optional: the most shared communities that one account owns (default `10`; only `0` means no limit, and an empty or wrong value gives `10`, ADR 0077). Personal communities do not count, and the accounts of `COMMUNITY_RESERVED_NAMES_OWNERS` have no limit. An account at the limit cannot become the owner of another one.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `COMMUNITY_STORAGE_GB`, `PERSONAL_STORAGE_GB`                       | Optional: how many gigabytes the files of one community take at most, and the files of all the personal communities of one account together (default: empty, no limit). A number above 0, for example `10` or `0.5`. See [Storage of a community](#storage-of-a-community)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| `PLANS_FILE`                                                        | Optional: the path of the file of your [plans](#plans) (default: empty, `storage/app/instance/plans.json`). A path that names no file stops the start. With Docker it is a path in the container, in a volume that every service has                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| `COURSE_MATERIALS_MAX_MB`                                           | Optional: the maximum size of a file that course managers attach to courses and lessons, in megabytes (default `50`). The files are in `storage/app/course-materials`, which the web server never serves: members download them through the application, which checks their access (ADR 0037). Raise `upload_max_filesize` and `post_max_size` of PHP and `client_max_body_size` of nginx to the same size, and include the folder in your backups                                                                                                                                                                                                                                                                                                                                                                                    |
| `REPLAYS_SENT_BY`                                                   | Optional: `web-server` when nginx sends the stored films of replays, with the locations `/_films/` and `/_places/` of step 7. Not set: PHP sends them, in short parts. The production image needs nothing. See ["Films of replays"](#films-of-replays)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| `LOG_STACK`, `LOG_DAILY_DAYS`                                       | `daily` and `14`: one log file per day in `storage/logs`, deleted after 14 days (the period of the privacy policy). With `stderr`, rotate the logs of your process manager the same way                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |

Mail volume (#1477, [ADR 0054](documentation/adr/0054-email-delivery-the-mail-queue-the-budget-bounces-and-the-one-click-stop.md)): the mail provider limits how much the platform sends.

1. Resend accepts 10 requests a second per team, for all its API keys together. The free plan allows 3 000 emails a month and 100 a day; the paid plans have a higher monthly quota and no daily one. Over a quota, Resend refuses every email, the sign-in links included.
2. The quota is per team at the provider, not per instance. If other products send with the same account of your mail provider, set `MAIL_MONTHLY_QUOTA` lower than the limit of your plan.
3. `mail:check-budget` runs every hour (step 6). It counts the emails of the month: the number of Resend when it can read the usage of the team, else the count of this instance (every email sent, whatever the mailer). At 80% of the quota it writes a warning in the log and sends one alert to `MAIL_ALERT_TO`. At `MAIL_NOTIFICATION_HOLD_PERCENT` it holds the notification emails until the next month, and sends a second alert. The sign-in links and the other account emails keep going. A refusal of Resend for its monthly or its daily quota holds the notification emails too, until the next month or the next day (00:00 UTC). Raise the quota and the next check ends the hold. When Resend cannot be read (a timeout, for example), the check keeps a hold that is set and tries again at the next hour.
4. To read the usage, the API key of `RESEND_KEY` needs the right to read it. Without that right, the check uses the count of this instance and writes a warning in the log every hour (its `error_type` is `restricted_api_key`).
5. Without a quota (no `MAIL_MONTHLY_QUOTA` and a mailer that is not Resend, for example `smtp` or `log`), there is no alert and no hold. The rate limit works with every mailer.
6. An account, a community and the whole instance send at most 1000 invitation mails a day (`MAIL_INVITATIONS_PER_ACCOUNT_PER_DAY`, `MAIL_INVITATIONS_PER_COMMUNITY_PER_DAY`, `MAIL_INVITATIONS_PER_INSTANCE_PER_DAY`), whatever the quota. On a plan of the mail provider with a daily quota (the free plan of Resend: 100 a day), set the instance cap well below it, so that the sign-in links keep room. Past a cap, an invitation is refused with the time from when it works again, and an import from a file is refused as a whole. While the notification emails are held, a single invitation is refused with the end of the hold. An import from a file also checks the mail left this month before the hold: with `MAIL_MONTHLY_QUOTA`, else with the limit and the use of Resend that the last `mail:check-budget` read.
7. An address gets 10 account mails of each kind a day (the sign-in link, the sign-up mail, the reset mail, the mail of a change of the address). After the 10th, one more mail of that kind goes to that address at most once every 3 hours, so a member waits at most 3 hours for a link, and an address gets at most about 18 mails of a kind a day. The form gives the same answer either way ([ADR 0071](documentation/adr/0071-the-two-factor-code-is-the-last-check-and-a-closed-second-step-sends-a-mail.md)).

Bounces and complaints (#1478, [ADR 0054](documentation/adr/0054-email-delivery-the-mail-queue-the-budget-bounces-and-the-one-click-stop.md)): Resend reports the emails that did not arrive and the spam reports to a webhook. Without it, the platform never learns that an address is dead.

1. In the dashboard of Resend, add a webhook with the address `https://<YOUR_DOMAIN>/webhooks/resend` and subscribe it to these four events only: `email.bounced`, `email.complained`, `email.suppressed`, `email.delivered`. Copy its signing secret (`whsec_...`) to `RESEND_WEBHOOK_SECRET`. The webhook gets the reports of every product of the team; a report about a mail that this instance did not log counts only when it comes from `MAIL_FROM_ADDRESS`.
2. The route checks the signature and the time of each call: the clock of the server must be right (NTP). A call more than 5 minutes off is refused.
3. A wrong secret gives 401 to every call. Resend retries a failed call for about a day, then disables the webhook and sends an email to the team: check the secret when that email comes.
4. A hard bounce, a spam report, the list of Resend, or 3 temporary failures in a row stop the notification emails to the address. The sign-in link, the password reset and the address check still go: before each one, the platform asks Resend to take the address off its list (within `MAIL_PROVIDER_REMOVALS_PER_HOUR` and `MAIL_PROVIDER_REMOVALS_PER_DAY`). This needs an API key of `RESEND_KEY` with full access: a key that can only send cannot change the list, and the email is then skipped by Resend (a warning in the log). The member sees the state on the notification settings page and can choose "Try this address again" or change the address.
5. A report on an invitation email is shown on the invitation to the managers; it never stops the emails of an account.
6. To read the state of an address: the table `email_suppressions` (the account, the address, the reason and the date) and the suppression list in the dashboard of Resend. To change the address of a member who cannot receive email, check the identity of the person first.
7. The stop links of the notification emails are signed with `APP_KEY`. When you change `APP_KEY`, keep the old key in `APP_PREVIOUS_KEYS`, so that the links of the emails that members already have keep working.
8. Without `RESEND_WEBHOOK_SECRET` (for example with `smtp` or `log`), nothing reports bounces: no address is ever stopped. The stop links and their headers work with every mailer.

Sign in with an OpenID Connect provider (#1385, [ADR 0045](documentation/adr/0045-openid-connect-sign-in.md)): members can sign in with an account of any OpenID Connect provider (an external account service), next to the password and the sign-in link. Knowii has no list of providers: you set one. What the provider must implement, from the sign-in to the change calls, is in [the contract of an external account service](documentation/architecture/external-account-service.md).

1. At the provider, register Knowii as a confidential client (authorization code flow with PKCE). The redirect address is `<APP_URL>/auth/oidc/callback`, exactly, for example `https://community.example.com/auth/oidc/callback`.
2. Set `OIDC_ISSUER` (the address of the provider, `https`, without a trailing path that the provider does not publish: Knowii reads `<issuer>/.well-known/openid-configuration`), `OIDC_CLIENT_ID` and `OIDC_CLIENT_SECRET`. Set `OIDC_LABEL` to the name of the account at the provider: with `Example account` the button shows "Continue with Example account".
3. The provider must send these claims in the ID token: `sub` (the stable identifier of the account), `email` and `email_verified` (the boolean `true`), and optionally `name`. The default scopes `openid profile email` ask for them. The ID token must be signed with `EdDSA`, `RS256` or `ES256`. Knowii refuses any other algorithm, `none` included.
4. Knowii reads the discovery document and the keys of the provider and keeps them for one hour. The server must reach the provider over `https`, and the provider must resolve to a public address.
5. The first sign-in of a person links the provider account to the account of the platform that has the same email address, when the provider says that the address is verified. If that account never verified its address, the sign-in takes it over: the address becomes verified, the password is removed, and the sessions and the API tokens of the account are closed. After that the link uses the identifier of the provider account, not the address. A person with no account gets one, with a verified address and no password.
6. Accounts with two-factor authentication still enter their code. The password, the sign-in link and the registration stay available. `/login?provider=1` goes to the provider at once.
7. An account without a password deletes itself after a new sign-in at the provider ([ADR 0052](documentation/adr/0052-account-deletion-after-a-new-sign-in.md)): Knowii asks for it with `max_age=0` and `prompt=login`, and accepts it only when the ID token holds `auth_time` and that time is at most `OIDC_FRESH_SIGN_IN_SECONDS` old. For the deletion of an account without a password, the provider must support `max_age` and send `auth_time`. Otherwise the member gets a refusal that asks them to write to you. The same new sign-in confirms the other sensitive changes of such an account (a new API token, a change of its address, the connected accounts, "Sign out of other browsers", [ADR 0078](documentation/adr/0078-a-sensitive-action-asks-for-a-proof-and-a-new-password-has-12-characters.md)); an account without a password and without a provider account confirms them with a new sign-in link. With a provider that does not send `auth_time`, or ignores `max_age=0`, an account that signs in only with the provider cannot make these changes: the person chooses a password with "Forgot your password?" on the sign-in page, then confirms with it; the page says so when it happens.
8. Without the three values, the feature is off: no button, no route (404), nothing else changes. In the local environment only, an `http://localhost` issuer is accepted, to test with a provider on your machine.

Entitlements of the provider feed the access groups (#1386, [ADR 0047](documentation/adr/0047-entitlement-rules-feed-access-groups.md)): what a person owns at the provider (a plan, a course) can open the spaces of a community, as it happens, without any manual step. It works only with the sign-in above, and only for the communities that you list. The read, the answer and the signed change call are described in [the contract of an external account service](documentation/architecture/external-account-service.md).

1. At the provider, the client of Knowii needs the client credentials grant with the scope of the read of a subject (`OIDC_ENTITLEMENTS_SCOPE`, default `entitlements:read:subjects`), and a change address: `<APP_URL>/webhooks/oidc/entitlements`, exactly. The provider signs each call with the key of its `jwks_uri` (header `typ: entitlements-event+jwt`, `Content-Type: application/jwt`).
2. Set `OIDC_ENTITLEMENTS_URL` to the address of the read of one person, `https`, with `{subject}` once in the path (for example `https://accounts.example.com/v1/subjects/{subject}/entitlements`). Set `OIDC_ENTITLEMENTS_RESOURCE` if the provider needs an audience in the token request. The sign-in then also asks the scope `OIDC_ENTITLEMENTS_SIGN_IN_SCOPE` (default `entitlements:read`): the provider links a client to a person only with it.
3. List the communities that may use rules in `OIDC_ENTITLEMENT_COMMUNITIES`, by slug, separated by commas. Empty means none: an entitlement says what a person bought, so another community of a shared instance must not learn it. The owner and the admins of a listed community then give an access group by one or more keys ("Rules" in the access groups of the settings, or `PUT /communities/{community}/access-groups/{group}/rules`). Knowii never interprets a key.
4. Knowii reads the keys of a person at the sign-in through the provider, when the person joins a community that has rules, when the provider calls the change address, and once a night for every connected account (`entitlements:sync`, 02:30, a read a second at most). It stores the keys and the date of the check, nothing else, and no refresh token. A read that fails (network, timeout, 5xx) changes nothing and is tried again later. A refusal of the client by the provider (401, 403) changes nothing and is logged once an hour: check the registration of the client.
5. Run the queue worker (step 6): the reads and the sync of a rule change are queued jobs.
6. Removing a community from `OIDC_ENTITLEMENT_COMMUNITIES`, or the address, ends the rules at the next nightly run: the memberships that rules gave are removed (the ones added by hand stay), and without the address the stored keys are deleted too.
7. Without `OIDC_ENTITLEMENTS_URL` the feature does not exist: no route (404), no job, no screen.

Crawlers (#104, #1487): two switches work together. `ROBOTS_ALLOW_INDEXING` is the switch of the instance: `false` and nothing is indexed, whatever the communities decide. Each community has its own setting, "Search engines may index the public spaces" (off by default, changed by its owner and admins on the settings page or with `PATCH /v1/communities/{community}/indexing`). A page is indexed only when both are on, the reader is not signed in, and the page is the public community page or a page of a public space; the decision is in the `X-Robots-Tag` header and the meta tag of each page. `/robots.txt` is built from `config/robots.php`. It refuses a list of AI crawlers everywhere and keeps every crawler out of the member areas and the API. Pages of signed-in members and the API always send `X-Robots-Tag: noindex, nofollow`. `robots.txt` is only a request: if Cloudflare is in front of your instance, also turn on its "Block AI bots" setting (Security, Bots), which refuses them at the edge. On a test or private instance, set `ROBOTS_ALLOW_INDEXING=false`.

Retention (ADR 0030): `config/retention.php` holds the retention periods of the data that Knowii keeps only for a time, and the scheduled tasks of step 6 apply them. The privacy policy reads the same numbers, so it always tells what your instance does. If you change a `RETENTION_*` value, the policy changes with it. Logs (`LOG_DAILY_DAYS`), sessions (`SESSION_LIFETIME`) and your backups follow your server configuration: keep them equal to the periods of your privacy policy. With Docker, the logs of the containers keep `LOG_DAILY_DAYS` days as ["Logs"](#logs) in the Docker section says.

| Key                                                                                | Value                                                                                                                                                                                                                                           |
| ---------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `RETENTION_EXPIRED_INVITATIONS_DAYS`                                               | Days an expired invitation stays before `retention:prune` deletes it (default `30`)                                                                                                                                                             |
| `RETENTION_INVITATION_IMPORT_PREVIEWS_HOURS`                                       | Hours an import of invitations from a file that nobody sent stays before `retention:prune` deletes it (default `24`). A sent import stays as long as an invitation (#1390)                                                                      |
| `RETENTION_EXPIRED_API_TOKENS_DAYS`                                                | Days an expired API token stays before `retention:prune` deletes it (default `30`)                                                                                                                                                              |
| `RETENTION_FAILED_JOBS_DAYS`                                                       | Days a failed background job keeps its data (default `7`)                                                                                                                                                                                       |
| `RETENTION_UNUSED_UPLOADS_DAYS`                                                    | Days an uploaded image that no content uses stays (default `7`)                                                                                                                                                                                 |
| `RETENTION_WAITLIST_MONTHS`                                                        | Months a waitlist contact stays in EmailOctopus after the signup (default `12`)                                                                                                                                                                 |
| `RETENTION_INACTIVE_CONTACTS_DAYS`                                                 | Days an unconfirmed or unsubscribed EmailOctopus contact stays after its last change (default `30`)                                                                                                                                             |
| `RETENTION_NOTIFICATIONS_READ_DAYS`                                                | Days a notification stays after the member read it (default `60`)                                                                                                                                                                               |
| `RETENTION_NOTIFICATIONS_UNREAD_DAYS`                                              | Days a notification stays when the member never read it, counted from its creation (default `90`)                                                                                                                                               |
| `RETENTION_EVENT_ANSWERS_DAYS`                                                     | Days the answer of a member to an event (Yes, Replay only or No) stays after the end of the event (default `90`)                                                                                                                                |
| `RETENTION_RECORDING_PARTS_DAYS`                                                   | Days the raw files of the recording of a live room (the voices and the pictures of people) stay after its end (default `30`). The notice that people read before they say yes shows this number: another number asks them again                 |
| `RETENTION_INVITE_LINK_USES_DAYS`                                                  | Days the record of a join through an invite link (the link, the member, the date) stays after the join (default `365`)                                                                                                                          |
| `RETENTION_ENDED_GRANTS_DAYS`                                                      | Days a reason for an access group that ended (who had the group, why, who gave it and who took it away) stays after its end (default `365`)                                                                                                     |
| `RETENTION_REPORTS_DAYS`                                                           | Days a closed report case (decided, or closed without a decision) stays with its reports after its close, for a contest or a legal claim (default `190`: the six months of a contest and a margin). A case that the operator holds stays longer |
| `RETENTION_EXPORTS_DAYS`                                                           | Days an export file (`php artisan communities:export` or `users:export`) stays before `retention:prune` deletes it (default `7`)                                                                                                                |
| `RETENTION_PENDING_EMAIL_DAYS`                                                     | Days a new email address waits for its confirmation before it no longer counts and `retention:prune` removes it (default `7`)                                                                                                                   |
| `RETENTION_MAIL_DELIVERIES_DAYS`                                                   | Days a row of the delivery log of the emails (the kind, the state, the date and the id of the mail provider, no text) stays (default `30`, at least `8`: the weekly limit of the notification emails reads this log)                            |
| `RETENTION_MAIL_WEBHOOK_EVENTS_DAYS`                                               | Days the id of a report of the mail provider stays (default `30`)                                                                                                                                                                               |
| `RETENTION_EMAIL_SOFT_BOUNCES_DAYS`                                                | Days a count of temporary failures of an address that stopped nothing stays after the last failure (default `90`). The stop of the notification emails after a report has no period: it lasts while the address stays                           |
| `RETENTION_BACKUPS_DAILY`, `RETENTION_BACKUPS_WEEKLY`, `RETENTION_BACKUPS_MONTHLY` | The snapshots that stay (default `7`, `4`, `12`; at least `1`), as your privacy policy shows them. `knowii-backup` (["Backup"](#backup)) and `php artisan backup:clean` read them                                                               |

Members upload images for their posts and comments. The files go to `storage/app/public`. The address of an image is `/files/...` on your instance ([ADR 0098](documentation/adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md)), and it stays the same wherever the image is. Run `php artisan storage:link` after the installation: it makes the link `public/files`, and your web server then sends the images alone (the location `/files/` of [step 7](#7-configure-nginx)). Without the link the application sends them, which is about ten times slower. Include the folder in your backups.

The Content Security Policy (`config/secure-headers.php`) lists every origin that the browser may load from or connect to. It never accepts a whole scheme such as `https:`. It allows the Reverb WebSocket origin from the `REVERB_*` values automatically. A form may send its data to the instance only, and to the origin of `OIDC_ISSUER` when it is set (the sign-in provider). These optional values add origins:

| Key               | Value                                                                              |
| ----------------- | ---------------------------------------------------------------------------------- |
| `CSP_IMG_SRC`     | Comma-separated extra origins for images, for example `https://images.example.com` |
| `CSP_MEDIA_SRC`   | Comma-separated extra origins for audio and video files                            |
| `CSP_FRAME_SRC`   | Comma-separated extra origins for embedded frames                                  |
| `CSP_CONNECT_SRC` | Comma-separated extra origins for API calls and WebSockets                         |

Bare schemes (`https:`) and `*` in these values are ignored. In the `local` environment, the policy also allows the Vite dev server (`http://localhost:<VITE_PORT>`, or `VITE_DEV_SERVER_URL`).

### The cookies belong to one host

The session cookie belongs to the one host of the instance (`__Host-` prefix, no domain, [ADR 0068](documentation/adr/0068-the-cookies-belong-to-one-host.md)): `SESSION_COOKIE=__Host-knowii_session`, `SESSION_DOMAIN` empty, `SESSION_SECURE_COOKIE=true` and `SESSION_PATH=/`. The session of a person who is signed in has a second cookie with this name and `_account` at its end (`__Host-knowii_session_account`, [ADR 0102](documentation/adr/0102-a-request-writes-in-the-session-only-what-it-changed.md)): a proxy that looks for the session cookie knows both. The cookie `XSRF-TOKEN` and the cookie of "Remember me" have no domain either. Why: a cookie of a domain goes to every host under that domain, and another host of the domain could set one. A browser accepts a cookie with the `__Host-` prefix only from the host of the page, over https, without a domain and with the path `/`.

In production, the instance answers `503` on every address, the health address too, with a text that names the two values, while `SESSION_DOMAIN` has a value or the name of `SESSION_COOKIE` does not start with `__Host-`. The log gets the same text.

In every environment, the instance also answers `503` with a text that names the two values while the name of `SESSION_COOKIE` starts with `__Host-` or `__Secure-` and `SESSION_SECURE_COOKIE` is not `true`: a browser refuses such a cookie without the flag "secure", and the framework then fails on every request. Set it to `true`; an empty value is refused. A name that starts with `__Host-` also needs an empty `SESSION_DOMAIN` and `SESSION_PATH=/`: else the instance answers `503` with a text that names the value to change. `SESSION_ALLOW_DOMAIN_COOKIE=true` does not turn these checks off.

1. The API allows requests with cookies from its own origin only. A page of another origin calls the API with a token in the `Authorization` header (`Bearer <token>`); the answers of the API name no origin that may send cookies.
2. After a sign-in, the application goes only to an address of its own host names (the host of `APP_URL` and the names of `TRUSTED_HOSTS`).
3. With a second host name (`TRUSTED_HOSTS`), each name has its own cookies: a member who signs in on one name is not signed in on the other. The redirect of step 7 avoids this.
4. One switch for another layout: `SESSION_ALLOW_DOMAIN_COOKIE=true` turns the check of the two values off, for an instance that must share its session with the other hosts of its domain. You then accept that every host under the domain of the cookie receives the session cookie and can set one. Leave it out in every other case.

Do not set `SANCTUM_STATEFUL_DOMAINS` to an empty value. The front-end calls the API with the session cookie, so the API must treat requests from your domain as first-party ("stateful"). If the value is empty, every API call fails with `401 Unauthorized`. Leave the key out (the default includes the host of `APP_URL`), or set it to `<YOUR_DOMAIN>`. When the application serves a second host name (`TRUSTED_HOSTS`), set it to both names, for example `<YOUR_DOMAIN>,www.<YOUR_DOMAIN>`: the default holds the host of `APP_URL` and no second name.

Behind a reverse proxy that is not on the same machine, or that does not use `127.0.0.1`, set `TRUSTED_PROXIES` to the addresses of the proxy (comma-separated, CIDR ranges allowed), or to `*` when only the proxy can reach the application. Laravel then reads the real client address and the scheme from `X-Forwarded-For` and `X-Forwarded-Proto`. It reads the host name and the port from `X-Forwarded-Host` and `X-Forwarded-Port` too, and no other header of the proxy. The default is empty: no proxy is trusted.

The `VITE_*` values are read when you build the front-end (step 5). If you change `APP_NAME` or a `REVERB_*` value later, build the front-end again.

### Legal pages

The legal pages (#904) are the privacy policy, the terms of service, the data processing agreement, the imprint, the content policy and the security page. The code holds no legal text (#1653, [ADR 0055](documentation/adr/0055-instance-values-come-from-configuration.md)). Your instance serves only the files of the folder `storage/app/legal/`, which an update never overwrites. It reads no other folder, and no environment value changes this place.

| File                 | Page                                                                   | Address             |
| -------------------- | ---------------------------------------------------------------------- | ------------------- |
| `policy.md`          | Privacy policy                                                         | `/privacy-policy`   |
| `terms.md`           | Terms of service                                                       | `/terms-of-service` |
| `dpa.md`             | Data processing agreement                                              | `/dpa`              |
| `imprint.md`         | Imprint                                                                | `/imprint`          |
| `content-policy.md`  | Content policy                                                         | `/content-policy`   |
| `security.md`        | Security                                                               | `/security`         |
| `subprocessors.json` | The sub-processors, which the texts show through a placeholder (below) | None                |

A page without its file does not exist on your instance:

1. Its address answers 404. The application looks for the file at each request, so a file that you copy later is served at once, without a restart.
2. The footer links only the pages that exist. The home page has no "Legal" column when none exists.
3. The page that finishes a sign-up and the text under the sign-in button of the provider name only the texts that exist: the terms of service and the privacy policy, one of them, or none. Without both, the box of that page keeps "I am 16 or older".
4. Without `policy.md`, the newsletter form does not say "See the privacy policy.", and the invitation email does not name the privacy policy.
5. Without `dpa.md`, the dialog of a new community shows no line about the agreement. A shared community is still created, and no agreement is recorded for it.
6. Without `security.md`, `security.txt` has no `Policy` line, unless you set `SECURITY_TXT_POLICY`.

The application does not refuse to start without a text: the law that applies to you says which texts you need.

A file starts with a front matter block, then the text in Markdown (raw HTML is escaped):

```markdown
---
title: Privacy policy
updated: 2026-01-15
draft: false
---

# Privacy policy
```

1. `title`: the title of the page. Without it, the page uses its name.
2. `updated`: the date of the text, written `YYYY-MM-DD`. The page shows it. For `dpa.md` it is also the version of the agreement that a new shared community records: without a valid date, the acceptance is recorded without a version.
3. `draft`: `true` shows a draft notice on the page. Keep it while the text is not final.

The application replaces these placeholders. A placeholder that it does not know stays visible on the page.

| Placeholder                   | Shows                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `{{operator}}`                | Who runs the instance: `LEGAL_OPERATOR`                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| `{{contact}}`                 | Your public contact address: `LEGAL_CONTACT_EMAIL`                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `{{site}}`                    | The host of `APP_URL`, for example `community.example.com`                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `{{retention.<period>}}`      | A period of `config/retention.php` (ADR 0030), so the text never drifts from what the application does: `session`, `sign_in_link`, `sign_up_link`, `password_reset_link`, `invitation`, `expired_invitations`, `api_token_default`, `expired_api_tokens`, `failed_jobs`, `unused_uploads`, `notifications_read`, `notifications_unread`, `pending_email`, `logs`, `waitlist`, `inactive_contacts`, `backups_daily`, `backups_weekly`, `backups_monthly`, `backups_longest` |
| `{{subprocessors}}`           | A table of every entry of `subprocessors.json`: for the privacy policy                                                                                                                                                                                                                                                                                                                                                                                                     |
| `{{subprocessors.community}}` | A table of the entries that receive the data of a community: for the data processing agreement                                                                                                                                                                                                                                                                                                                                                                             |
| `{{cookies.session}}`         | The name of the session cookie of a visitor (`SESSION_COOKIE`)                                                                                                                                                                                                                                                                                                                                                                                                             |
| `{{cookies.account}}`         | The name of the session cookie of a person who is signed in: the one of a visitor, with `_account` at its end                                                                                                                                                                                                                                                                                                                                                              |
| `{{sign_in_provider}}`        | The label of the sign-in provider (`OIDC_LABEL`), or "none on this site"                                                                                                                                                                                                                                                                                                                                                                                                   |

A block shows its words only on an instance that has the feature ([Features](#features)): `{{#feature programs}}the programs that you started, {{/feature}}`. It can be a part of a line, or hold whole lines. The words also stay while the instance still stores personal data of the feature, because the data stays when you switch the feature off. A block never holds another block, and a block with an unknown name stays visible on the page.

`subprocessors.json` is a JSON list of objects, one for each third-party service that receives personal data from your instance:

```json
[
  {
    "name": "Example Hosting Ltd",
    "country": "Ireland",
    "purpose": "Hosting of the servers: application, database, uploaded files",
    "safeguard": "European Union",
    "scope": ["platform", "community"]
  }
]
```

1. `name`, `country`, `purpose` and `safeguard` (the transfer safeguard) are the four columns of the table.
2. `scope` says whose data the service receives: `community` for the data of the communities (the data processing agreement lists it), `platform` for the data of the accounts and of the public forms (only the privacy policy lists it), or both. An entry without a scope is in both tables.
3. `feature` is only for a service that an optional feature uses, for example `"feature": "AI summaries"`: the table then says that only the communities whose owner turns the feature on use it.
4. Without the file, the tables are empty. A file that is not a JSON list gives empty tables and a warning in the log. An entry that is not an object is left out.
5. A feature that you turn on can send personal data to one more service, for example the email provider, the statistics, the bot check or the newsletter list: add it to your file.

The repository has neutral templates in `resources/legal-templates/`: the six texts and `subprocessors.example.json`. The application never serves them. They are a start for your own texts, and not legal advice. They are written for an operator in the European Union (GDPR, Digital Services Act), and their delays (14 days, 30 days, 48 hours, one month) are promises: change what is not true for you. Each one is a draft (`draft: true`) without a date, names you through `{{operator}}`, `{{contact}}` and `{{site}}`, and marks what only you know with `[TODO: what to write]`. To use them: copy them to `storage/app/legal/`, rename `subprocessors.example.json` to `subprocessors.json` and list your own services in it, replace every mark, check each sentence against what your instance does, add the `updated` line, and set `draft: false`. The commands are in ["Update your instance"](#8-update-your-instance) for a host-based instance and in ["Update"](#update) of the Docker section.

Reports of content (#1394, ADR 0081) give each operator the tools of articles 16 and 17 of the Digital Services Act: the notice, its confirmation, the decision of a person and the statement of reasons. The templates and the code suppose a micro or small enterprise, which articles 19 and 15(2) of the Digital Services Act exempt from the internal complaint system, the suspensions for misuse and the yearly transparency report: an operator that is not small has these duties for its communities that people join without a person deciding on each of them, and the platform does not cover them all.

While a complaint or a request of an authority about a decision is open, hold its case: `php artisan moderation-cases:hold <cuid of the case>`. The case then stays whole until you release it with `php artisan moderation-cases:hold <cuid of the case> --release`: `retention:prune` keeps it with its reports and its copy, a report that its reporter withdraws stays with it, and the text of a report stays when its reporter deletes their account. The release deletes the withdrawn reports, the case when it is open and no report is left, and the texts of the reporters whose account is gone. The log lines name the case only.

The folder `deploy/knowii.net/legal/` holds the texts of the instance that the project hosts. They describe that instance and its operator: never serve them on another one.

### Instance values

These values describe your instance: who runs it, how to reach you, and what its pages name. The code holds none of them (#1653, [ADR 0055](documentation/adr/0055-instance-values-come-from-configuration.md)). An optional value that is empty hides what it feeds. A value that is empty or blank is not set.

| Value                                                                                                                                                                                                                                                                                                                                                                                | Required                         | Default outside production                        | Effect when empty                                                                                                                                                                                                                                                                                                                             |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------- | ------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `APP_NAME`: the name of your instance, in the title of the pages, in the emails and in the structured data                                                                                                                                                                                                                                                                           | No                               | `Knowii`                                          | Never leave it empty: the pages have no title. If you change it, build the front-end again                                                                                                                                                                                                                                                    |
| `APP_URL`: the exact public address, `https://<YOUR_DOMAIN>`: the scheme, the host, and the port when it is not the default one. The application answers only for that host name and builds every link from it. An instance in a sub-folder of a host (a path after the host) is not supported                                                                                       | Yes                              | `http://localhost`                                | With a wrong host name (`http://localhost` is one), every visitor gets the answer `400`, and the log says which name was refused. Empty or without a scheme, outside the local environment: the answer `503` on every address, the health address `/up` too, with a text that says so                                                         |
| `LEGAL_OPERATOR`: who runs the instance, for example `Example Ltd (Ireland)`. The invitation email names it (GDPR art. 14), and the page Help (`/help`) shows it                                                                                                                                                                                                                     | Yes: production refuses to start | `Example Operator`                                | Production: the refusal below. `Example Operator` is refused too                                                                                                                                                                                                                                                                              |
| `LEGAL_CONTACT_EMAIL`: your public contact address (an email address). The contact page (`/contact`), the page Help (`/help`), the footer and the texts of the account deletion show it                                                                                                                                                                                              | Yes: production refuses to start | `contact@example.com`                             | Production: the refusal below. `contact@example.com` and a value that is not an email address are refused too                                                                                                                                                                                                                                 |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`: the sender of every email                                                                                                                                                                                                                                                                                                                     | Yes, to send email               | `contact@example.com` and the value of `APP_NAME` | Not set: the sender is `hello@example.com` and `Example`, and your mail provider refuses the emails                                                                                                                                                                                                                                           |
| `INSTANCE_PUBLISHER_NAME`: the publisher of the site. The footer shows `© <year> <name>.`, and the structured data names it as an organisation                                                                                                                                                                                                                                       | No                               | Empty                                             | No `©` text in the footer, and no publisher in the structured data                                                                                                                                                                                                                                                                            |
| `INSTANCE_PUBLISHER_URL`: the site of the publisher (`https`), for the structured data                                                                                                                                                                                                                                                                                               | No                               | Empty                                             | The publisher has no address in the structured data                                                                                                                                                                                                                                                                                           |
| `INSTANCE_FOOTER_NOTE`: a short text after the `©` text of the footer, for example `Made in Ireland.`                                                                                                                                                                                                                                                                                | No                               | Empty                                             | Not shown                                                                                                                                                                                                                                                                                                                                     |
| `INSTANCE_FOOTER_LINKS`: more links of the footer, on every page; the home page has them in the column "Community", and the page Help (`/help`) shows them too. Entries `Label=https://address`, separated by commas, for example `Blog=https://blog.example.com,Forum=https://forum.example.com`                                                                                    | No                               | Empty                                             | No extra link: only "Help" and "Contact us"                                                                                                                                                                                                                                                                                                   |
| `INSTANCE_SOCIAL_LINKS`: the icon links of the footer of the home page, `/`, and links in words on the page Help (`/help`), also `sameAs` of the publisher in the structured data. Entries `key=https://address`, separated by commas, for example `github=https://github.com/example,linkedin=https://social.example.com/example`                                                   | No                               | Empty                                             | No icon, and no `sameAs`                                                                                                                                                                                                                                                                                                                      |
| `SECURITY_TXT_CONTACTS`: where a person reports a security problem, served in `/.well-known/security.txt` (RFC 9116). `mailto:`, `https://` or `tel:` addresses, separated by commas, in the order of preference. Name your own contact: never the one of another instance                                                                                                           | No                               | Empty                                             | The instance has no `security.txt` (404)                                                                                                                                                                                                                                                                                                      |
| `OIDC_LABEL`: the text of the sign-in button of the provider, `Continue with <label>`                                                                                                                                                                                                                                                                                                | No                               | Empty                                             | The host name of the issuer                                                                                                                                                                                                                                                                                                                   |
| `SESSION_COOKIE`: the name of the session cookie, which the privacy policy shows. `__Host-knowii_session` in production (["The cookies belong to one host"](#the-cookies-belong-to-one-host))                                                                                                                                                                                        | No                               | `knowii_session`                                  | Not set: a name built from `APP_NAME`                                                                                                                                                                                                                                                                                                         |
| `COMMUNITY_RESERVED_NAMES`: community names that only your administrators can use (your brand, your products), separated by commas. They add to the built-in list of `config/communities.php` (Support, Official, Admin, the names of the platform). For everyone else a reserved name is "taken" (ADR 0036). `COMMUNITY_RESERVED_NAMES_OWNERS` names the accounts that can use them | No                               | Empty                                             | Only the built-in names are reserved                                                                                                                                                                                                                                                                                                          |
| The legal texts: the files of `storage/app/legal/` (the privacy policy, the terms of service, the data processing agreement, the imprint, the content policy, the security page, and the sub-processors). See ["Legal pages"](#legal-pages) above                                                                                                                                    | No                               | None: the instance has no legal page              | Each page without its file answers 404, and what names it is hidden: its link in the footer, the terms and the privacy policy in the sign-up texts, the privacy policy in the newsletter form and in the invitation email, the agreement in the dialog of a new community (no agreement is recorded), and the `Policy` line of `security.txt` |

The refusal: in production (`APP_ENV=production`, which the Docker image sets unless your `.env` gives another value, so an acceptance instance needs the two values too), an instance without `LEGAL_OPERATOR` or `LEGAL_CONTACT_EMAIL` does not start.

1. Every address answers `503` with this text, the health address `/up` too: `This instance is not configured. Set LEGAL_OPERATOR and LEGAL_CONTACT_EMAIL in the environment. See SELF_HOSTING.md, section "Instance values".` The text names only the values that are missing, and the log holds it at the level `critical`.
2. The queue worker (`queue:work`, `queue:listen`), the scheduler (`schedule:work`, `schedule:run`) and Reverb (`reverb:start`) print the same text and exit with 1.
3. Every other artisan command runs, so that you can still install and repair: `key:generate`, `migrate`, `optimize`, `app:health`, `about`, the export commands.
4. After you set the values, run `php artisan optimize` again (it caches the configuration), then restart the processes of step 6.

In an entry of `INSTANCE_FOOTER_LINKS` or `INSTANCE_SOCIAL_LINKS`, an address cannot hold a comma: write `%2C` for it. An entry that a comma cuts in two is left out as a whole. The keys of `INSTANCE_SOCIAL_LINKS` are the names of the social link properties of a profile, without the prefix `social_link_` (`SOCIAL_MEDIA_LINK_PROPERTIES` in `app/Constants.php`), for example `website`, `newsletter`, `linkedin`, `youtube` and `github`. An entry with an empty label, an unknown key or an address that is not `https://`, and an entry that is in the list twice (the same label for a footer link), is left out, with a warning in the log (one a day for each wrong entry). An address with letters outside ASCII in its host is written in its ASCII form (`xn--...`).

`SEED_ADMIN_EMAIL` is for development only: the address of the first user that the database seeder creates (default `admin@example.com`). Never run the seeder on a production instance.

### Features

An instance has every feature of its version. Switch off what you do not want (#1908, [ADR 0087](documentation/adr/0087-one-class-answers-which-features-an-instance-has.md)): name it in `FEATURES_OFF`, with commas between the names, for example `FEATURES_OFF=programs,payments`. Without a value, nothing is off.

| Name             | What goes when it is off                                                                                                                                                                                                                       | Also off with it | In this version           |
| ---------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------- | ------------------------- |
| `programs`       | The programs of a community: their pages, their editor, their entry in the menu, the program beside a lesson, "Continue" on the home, the step in "Getting started", their part of the API. The spaces, the courses and the free previews stay | `cohorts`        | Yes                       |
| `cohorts`        | The cohorts of a program                                                                                                                                                                                                                       | -                | Not yet                   |
| `payments`       | The offers, the purchases and the sales of the communities                                                                                                                                                                                     | -                | Not yet                   |
| `plans`          | The [plans](#plans) that a community can have on this instance: every community has everything that is on. What is stored counts again when the plans are back                                                                                 | -                | Yes, with a file of plans |
| `community_list` | The list of the communities that everybody can join                                                                                                                                                                                            | -                | Not yet                   |
| `rooms`          | The live rooms of events: the part of the API that opens a room and gives a place in it, "live room" as the place of an event, and the room in the reminder and in the calendar file                                                           | -                | Yes, with a media server  |
| `recordings`     | The films of the replays that your server stores: a recording of a live room, or a film of another tool. The replays that exist stay readable                                                                                                  | -                | Not yet                   |
| `custom_domain`  | An own domain for a community                                                                                                                                                                                                                  | -                | Not yet                   |
| `branding`       | An own logo and own colors for a community                                                                                                                                                                                                     | -                | Not yet                   |

1. The addresses of a feature that is off answer 404, as an address that does not exist, for a visitor too. No menu, page, email or notification names the feature.
2. Nothing is deleted. The data stays in the exports of a person and of a community. When the feature is on again, everything is as before. While programs are off, a person has no page to take back a program that they started: they can leave the community, or ask you.
3. A switch never changes who reads a space. The lessons of a program stay in their spaces.
4. An API token keeps the permissions of a feature that is off. Its page says "Off on this instance", and its owner can take them away. Nobody can add them. The two permissions of the administrators of the instance (`instance:read`, `instance:write`) show "Your account cannot use this now".
5. A name of a feature that is "Not yet" in your version is accepted: the feature is then off from the release that brings it.
6. An unknown name stops the start: `php artisan optimize` fails with a text that names it, for example `FEATURES_OFF holds an unknown feature: "paymets".`, and the instance does not answer until the name is right. With Docker, the container does not start.
7. A change needs `php artisan optimize` and a restart of the processes of step 6, or `docker compose up -d` with Docker, as every other value.
8. Your legal texts can hold words for one feature only: see [Legal pages](#legal-pages), `{{#feature programs}}`. When a switch changes the words of a text, change its `updated` date too.
9. `GET /api/v1/features` gives the list of the features that exist, also to a visitor. `plans` is never in it: only the managers of a community read about plans. `php artisan plans:show` says whether your instance has them.

### Storage of a community

Knowii counts what the files of each community take (#1909, [ADR 0089](documentation/adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)): the images of posts, comments, chats, pages and events with their smaller versions, the files of the courses, and the images of the saved articles. Text, profile pictures and export files do not count. The owner and the admins see the use and the largest files on the page "Storage" of the community settings.

Without a setting there is no limit, and nobody reads about one. Two settings give your instance a limit:

1. `COMMUNITY_STORAGE_GB`: for each community that is not personal.
2. `PERSONAL_STORAGE_GB`: for each account. All its personal communities count together.

1 GB is 1024 MB. A value that is not a number above 0 stops the start with a text that names the setting. A change needs `php artisan optimize` and a restart of the processes of step 6, or `docker compose up -d` with Docker, as every other value.

What a limit does:

1. A new file that finds no room is refused. Everything else goes on: people write, comment, learn and join, and a saved article keeps its text without its images.
2. Nothing is deleted, hidden or closed, also when the files take more than a new limit.
3. The owner and the admins get a notification and an email when the storage is nearly full (80 %) and when it is full (less room than the largest image, 10 MB, or less than a tenth of a small limit). For the personal communities, the account gets them. The same message comes again only after the use was under 70 %.
4. The room of a course file or a saved article is back at once. The room of an image is back when `uploads:prune` deletes it.

`storage:compare` checks each night that the numbers and the files are the same (see step 6).

### Plans

An instance can offer plans to its communities: which features the managers can use, and how much ([ADR 0090](documentation/adr/0090-plans-are-configuration-and-open-tools-for-the-managers.md)). Without a file there are no plans: each community has every feature that is on, and nobody reads a word about a plan. A plan never decides who reads something, and a personal community has no plan of its own: it has the features of the first plan, and the storage of `PERSONAL_STORAGE_GB`.

Two things are not in this version: nobody can buy a plan, and the end of a plan takes nothing away (#1911).

#### The way to your first file

People already use your instance: do these steps in this order.

1. **Every service runs this version, or a later one.** An older version holds only some of the limits, or none. When [a new image can go back by itself](#update-by-itself-optional), the image that it goes back to is this version too.
2. **Write the file under another name and check it**, as the next two parts say. Do not run their last command, `mv`, before step 5: each start of a service reads the file in its place, also a start that an update makes. `plans:check` names the communities that reach a number of their plan, or are over it. Write to their owners before you go on. They keep what they have, and get nothing new of it.
3. **Exempt your own communities**, and each one to which you promised everything: the line `exempt` of the file. Check the file again after that.
4. **Change your terms and your privacy policy before the file is in its place.** From the first start with it, the managers read your plans and their prices on the page "Plan". Say in your terms that there are plans, that a plan can limit a community, that a new community is open when your first plan has no `private`, and what a plan costs. A privacy policy of your own needs the sentences between `{{#feature plans}}` and `{{/feature}}` of the template: who gave a plan, and the messages about the members. Change the date of both texts. If your terms promise a message some days before a change, send it and wait these days: Knowii has no command that writes to every account.
5. **Put the same file in its place for every service** (now the command `mv`), **and start them all again** ([below](#turn-it-on-and-after-each-change-of-the-file)). With Docker, all services read one volume. With several servers, copy the file to each one.
6. **Then give the plans by hand** ([below](#give-a-plan-by-hand)). Each one works at once, and it takes nothing away: the largest plan counts.
7. **To go back to an older version, take the file out first**, with every service on this version: [point 5 below](#turn-it-on-and-after-each-change-of-the-file) says how. `plans` in `FEATURES_OFF` is not enough: an older version reads the same file and holds other limits. A version from before the messages about the members (point 6 there) cannot read what they left. With this version still in place, and no plans any more, take it out of the database:

   ```sql
   delete from notification_email_choices where "group" = 'member_places';
   delete from mail_deliveries where kind = 'member_places';
   delete from notifications where kind = 'member_places';
   delete from member_alerts;
   ```

#### Write the file

Start from `deploy/plans.example.json` of the repository. It is an example: no instance has its names or numbers by default. The place of your file is `storage/app/instance/plans.json`, or the one that `PLANS_FILE` names. Name it in `PLANS_FILE` as soon as you have plans: then a file that is gone stops the start, and does not switch the plans off without a word. JSON keeps only the last one of two equal keys, so write each key once.

| In the file | What you write                                                                                                                                                                                                                                                                                                                                                                                                 |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `plans`     | From small to large. **The first one is the plan of every community that has nothing else**, and it has no price. Each plan has at least what the one before it has                                                                                                                                                                                                                                            |
| `key`       | Small letters, digits, `-` and `_`, at most 64. A community keeps the key of its plan, so do not change it later. `all` is no key: it means everything                                                                                                                                                                                                                                                         |
| `features`  | The names of [Features](#features) that a plan can hold: `programs`, `cohorts`, `payments`, `rooms`, `recordings`, `custom_domain`, `branding`. A feature that is off on your instance, or "Not yet" in your version, stays off for everybody                                                                                                                                                                  |
| `private`   | `true`: a community can be private, or joined by invitation only. `false`: nobody can change it to one of these, and a community that is private or by invitation already stays so. **With `false` in the first plan, each new shared community is open to everybody with an account.** The form of a new community says so, and a client of the API has to send `visibility: public` and `join_policy: open`. |
| `limits`    | `members` (with the owner), `team` (admins and moderators, without the owner), `spaces` (at most 200) and `storage_gb`. A line that you leave out is no limit. `COMMUNITY_STORAGE_GB` holds for every community, so no plan can have more, and a plan without `storage_gb` has this number                                                                                                                     |
| `prices`    | `currency`, and the price of a month and of a year in cents, without tax. Nobody can buy a plan in this version. A plan without prices is one that you give by hand                                                                                                                                                                                                                                            |
| `packs`     | More spaces or more gigabytes for a price. This version checks them and does not use them                                                                                                                                                                                                                                                                                                                      |
| `exempt`    | The communities that have everything, for example your own: `{ "community": "<cuid>", "reason": "Run by the team of this site", "until": null }`. `php artisan plans:show <short name>` prints the cuid, also before you have plans. Write the reason for its managers: the page "Plan" shows it. `until` is the last day, as `"2027-06-30"`, or `null`                                                        |

With `false` in the first plan, more of your communities take in people without a person who decides on each of them. The end of [Legal pages](#legal-pages) says which duties an operator that is not small has for these.

#### Check it, then put it in its place

**Write a new file under another name, check it, and move it after that.** The start of each process reads the file in its place, whoever starts it: a wrong file there stops the instance at the next restart of the server.

```bash
mkdir -p storage/app/instance
cp <your file> storage/app/instance/plans-new.json
php artisan plans:check storage/app/instance/plans-new.json
mv storage/app/instance/plans-new.json storage/app/instance/plans.json
```

With Docker, `storage/app` is the volume `storage`, and the image holds no example: take the example from the repository, at the tag of your image. From the folder of the Compose file:

```bash
docker compose -f compose.production.yaml exec -T app sh -c 'mkdir -p storage/app/instance && cat > storage/app/instance/plans-new.json' < plans.json
docker compose -f compose.production.yaml exec app php artisan plans:check storage/app/instance/plans-new.json
docker compose -f compose.production.yaml exec app mv storage/app/instance/plans-new.json storage/app/instance/plans.json
```

`plans:check` prints every mistake with its place, and it changes nothing. It also says what the communities of a plan would lose: a feature, the rule `private` or a part of a limit. **What you take out of a plan is gone at once**, for the communities that have the plan and for the ones that keep it from before. No email tells them, and the days that the end of a plan gives do not count here. So write to their owners first.

Then it names the communities, by their short name and their cuid:

1. Before your first plans, it says how many shared communities are exempt, how many keep everything, and how many get each plan. It names the ones that reach a number of their plan with this file, or are over it: `writers-club (<cuid>): 14 of 10 spaces, 2.4 GB of 2 GB`. They keep what they have, and get nothing new of it. A community that has all the storage of `COMMUNITY_STORAGE_GB` today already is not named: nothing closes for it. The list also names a community that had a plan before you switched the plans off, and that uses something which its plan does not give.
2. When you have plans, it names only the communities for which the new file closes something that is open today.
3. It counts the personal communities that lose their live rooms, and never names one, because the short name can hold the name of a person.

It prints 50 names. `--all` prints every name.

#### Turn it on, and after each change of the file

The configuration holds the plans, so each process needs a restart. On a server without Docker:

```bash
php artisan optimize
php artisan plans:settle
php artisan queue:restart
php artisan reverb:restart
sudo systemctl reload php8.5-fpm
```

With Docker, `up -d` alone does not see a file that changed:

```bash
docker compose -f compose.production.yaml up -d --force-recreate --wait
```

When [the server fetches a new image by itself](#update-by-itself-optional), write `KNOWII_IMAGE="$(cat <state>/deployed)"` before this command, as after [each other change of the settings](documentation/runbooks/deploy-and-roll-back-acceptance.md): without it, Compose can start an older image, with the file of plans in its place.

1. `plans:settle` gives each community the plan of its reasons. The image runs it at each start, after the migrations, and the scheduler each night.
2. A file with a mistake stops the start, with the text of `plans:check`. So does a `PLANS_FILE` that names no file. Without Docker, `php artisan optimize` stops with this text, and nothing runs until the file is right: correct it, or move it away, and run `optimize` again. With Docker, no container runs then, so `exec` does not work. Move the file away and start again:

   ```bash
   docker compose -f compose.production.yaml run --rm --no-deps -T --entrypoint sh app -c 'mv storage/app/instance/plans.json storage/app/instance/plans-wrong.json'
   ```

3. A file without a plan that a community got by hand, or that is kept for it, is refused by `plans:settle`, which changes nothing then. With Docker this stops the start. Without Docker your list of commands goes on: stop there, because these communities have everything until the plan is back. `php artisan app:health` warns. Put the plan back: without `prices` it is not for sale. In this version a plan that a community got cannot leave the file, because the community keeps it also after its end.
4. With your first plans, each community that is private, joined by invitation, or has a program or a coming event in a live room keeps everything that it had. Until the end of a plan is built (#1911), what is kept has no last day. This happens one time, when the community gets its first plan. Later, a community can use more than the first plan has. It keeps what exists. If it needs more, give it a plan or an exemption by hand.
5. To stop, put `plans` in `FEATURES_OFF`, or take the file away and empty `PLANS_FILE`. Then run the commands above. Every community has everything that is on, and nothing is deleted. The start reads a file in its place also while `FEATURES_OFF` names the plans.
6. The owner and the admins of a community get a notification and an email when it has 80 % of the members of its plan, with a place left, and when it is full. Each of the two comes one time for one number, also when people leave and others come. A new number is a new start. A person who becomes an admin later reads the numbers on the page "Plan". They can turn the email off in their notification settings: "Places for members". The numbers of the team and of the spaces have no message: the people who reach them read it there.

#### Give a plan by hand

```bash
php artisan plans:show                       # the communities that have more than the first plan
php artisan plans:show <short name>          # what one community can use, how much it uses, and its history
php artisan plans:give <short name> <plan> --reason="A friend of the site" --until=2027-06-30 --as=<address>
php artisan plans:end <id> --reason="The help is over" --as=<address>    # plans:show <short name> prints the id
```

1. `<plan>` is a key of your file, or `all` for an exemption: everything that a plan can hold.
2. `--until` is the last day, in UTC. It counts in full. Without it, the plan has no last day.
3. `--as` names the administrator who does it: an account of `COMMUNITY_RESERVED_NAMES_OWNERS`, with a verified address. Without it, the record names nobody.
4. **The owner gets an email with the reason**, for a plan that you give and for one that you end. So write the reason for them. The command says when no email goes: the address is not verified or refuses emails, or your mail budget is used up. Nothing sends this email later. No email goes when a last day passes: the first email named it. They never read who did it: it says "the team of" your site.
5. The largest plan counts. A plan that you give again takes the place of the first one, so nothing is lost on the way.
6. The API gives and ends a plan too, and reads the plans that you gave (`/api/v1/instance/communities/{community}/plan-grants`), for an account of `COMMUNITY_RESERVED_NAMES_OWNERS` with a verified address, with the session or with a token that has `instance:read` and `instance:write`. The page "API tokens" offers these two to such an account only. For everybody else the address does not exist.
7. When a plan ends, the community keeps what it could do. So a plan that you gave to the wrong community cannot be taken back at once: `plans:end` ends it, and what it gave stays as "of before" for this community.
8. The record stays until the community is deleted: the plan, the dates, the reasons and the account. The block `{{#feature plans}}` of the template of the privacy policy says it. Add it to your own text, and change its `updated` date.
9. The owner and the admins of a community read the page "Plan" in its settings: the plan, the reason and the last day, how much they use, the names, the limits and the prices of all your plans, and each plan that you gave, that you ended or that reached its last day. You are "the team of this site" there. Nobody can pay on this page: the owner gets a button that opens an email to `LEGAL_CONTACT_EMAIL`. A moderator, a member and a visitor read nothing about plans.

### Films of replays

The film of a replay is a file on your server (#1937, [ADR 0096](documentation/adr/0096-a-replay-is-one-film-with-its-transcript-from-any-source.md)): `storage/app/replays/films/`, in one folder for each community. The folder is private, and the application checks who asks before each part of a film. No page of this version makes or uploads a film yet: a replay is a link until then, and you can prepare your server now.

1. **Who sends the bytes.** With `REPLAYS_SENT_BY=web-server`, the web server sends the film after the application checked the person, so a long film holds no PHP process. The image of ["Docker"](#docker) always does it, and you set nothing. With nginx and PHP-FPM, use the locations `/_films/` and `/_places/` of step 7 and set the value. Without the value, PHP sends the films itself, mostly in parts of 2 MB: this is right for a computer of a developer. In production, `php artisan app:health` asks for the value once a film is stored (`media`).
2. **How much space.** One hour of film takes 0.3 to 0.7 GB. Your backups grow with the films. The server keeps 15 GB free: under that number no new film is made or accepted, and `php artisan app:health` warns (`media`). Only a [recording](#recordings-of-live-rooms) that runs goes on below it.
3. **The storage of a community** counts its films. A film that exists already is never refused: a full community keeps it, and its managers are told.
4. **A deleted film is gone for good.** It goes with its replay, its event, its space or its community. It stays in your backups until they expire.

## 5. Install and build

Run these commands from the root of the repository:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan key:generate   # first installation only
php artisan storage:link   # the images of the members (step 4)
php artisan migrate --force
php artisan optimize
```

## 6. Run the processes

Knowii needs six processes, in addition to PHP-FPM:

- The web server (nginx with PHP-FPM), which serves the `public/` folder
- The queue worker, which processes jobs. Knowii sends its real-time (WebSocket) events through the queue: without a worker, users get no live updates, and no notification is written. The worker reads three queues, in this order: `broadcasts` (live updates), `notifications` (who is told about replies and mentions, and the clean-up when access changes) and `default` (the rest). Keep the three names in the `--queue` option (ADR 0042).
- The worker of the notification mail, which reads only the queue `mail` (ADR 0054). A send to a slow mail server never holds up the live updates. Without it, notification emails wait in the queue, and `php artisan app:health` fails after 10 minutes. A notification email that waits for more than 2 hours is not sent late: the worker fails it (`failed_jobs`), and the notification stays in the app. On a host that runs one worker only, set `MAIL_QUEUE=default` instead (step 4).
- The worker of the captures, which reads only the queue `captures` (ADR 0018). It fetches the pages that members add as resources, with their cover, their icon and the images of an article. A long list of captures never delays the live updates, the notifications or the account mails (the sign-in link, the sign-up mail, the reset mail, the mail of a change of address, which stay on `default`). One capture has at most 80 seconds and is not tried again when it runs out of time. Without this worker, resources stay "pending". On a host that runs one worker only, add `captures` at the end of the `--queue` option of the first worker instead.
- The WebSocket server (Laravel Reverb)
- The scheduler, which runs the scheduled tasks of `routes/console.php` (see the list below). Without it, unused uploaded images are never deleted.

Keep the three queue workers, Reverb and the scheduler running with a process manager. This is an example for Supervisor (`/etc/supervisor/conf.d/knowii.conf`). Change the path and the user:

```ini
[program:knowii-queue]
command=php /var/www/knowii/artisan queue:work --queue=broadcasts,notifications,default --sleep=1 --tries=3
user=www-data
autostart=true
autorestart=true
stopwaitsecs=60

[program:knowii-queue-mail]
command=php /var/www/knowii/artisan queue:work --queue=mail --sleep=3 --tries=3
user=www-data
autostart=true
autorestart=true
stopwaitsecs=60

[program:knowii-queue-captures]
command=php /var/www/knowii/artisan queue:work --queue=captures --sleep=3 --tries=3
user=www-data
autostart=true
autorestart=true
stopwaitsecs=90

[program:knowii-reverb]
command=php /var/www/knowii/artisan reverb:start
user=www-data
autostart=true
autorestart=true

[program:knowii-scheduler]
command=php /var/www/knowii/artisan schedule:work
user=www-data
autostart=true
autorestart=true
```

Reverb opens one file descriptor per connection. To let it accept many connections, set `minfds=10000` in the `[supervisord]` section of `/etc/supervisor/supervisord.conf`, then restart Supervisor.

The `knowii-scheduler` program (`schedule:work`) runs the scheduler every minute. If your host has no process manager, use a cron entry for the `www-data` user instead (`crontab -u www-data -e`), never both:

```
* * * * * cd /var/www/knowii && php artisan schedule:run >> /dev/null 2>&1
```

The scheduled tasks:

1. `uploads:prune`, every day at 03:30: deletes the uploaded images that no post or comment used for 7 days (the member removed them from the text, cancelled the post, or deleted it). The 7 days protect a post that a member keeps open for days before saving it (#1273). Run `php artisan uploads:prune --dry-run` to see the list first.
2. `retention:prune`, every day at 03:40: deletes the invitations 30 days after they expire, the API tokens 30 days after their expiry date, the failed background jobs after 7 days, the notifications 60 days after they were read (90 days after they were written when never read), a new email address that waited 7 days for its confirmation, the films of replays that a person went out of 7 days ago and that could not be made again (`rooms:settle` does it each minute too), the lines of [the list of removals](#what-stays-deleted-after-a-restore) that no backup needs any more (`RETENTION_BACKUPS_*`), the expired password reset tokens, and the expired sessions and cache entries when they are stored in the database (#1306). Run `php artisan retention:prune --dry-run` to see the counts first.
3. `mailing-lists:prune`, every day at 03:50: deletes the waitlist contacts 12 months after the signup, and the unconfirmed or unsubscribed contacts of the waitlist and the newsletter 30 days after their last change (EmailOctopus API). It does nothing while `EMAILOCTOPUS_API_KEY` is empty.
4. `entitlements:sync`, every day at 02:30 (#1386): queues a read of the entitlements for every connected account of the sign-in provider, one a second, and clears the access group memberships that rules gave in a community that is not listed in `OIDC_ENTITLEMENT_COMMUNITIES` any more (or everywhere, and deletes the stored keys, when `OIDC_ENTITLEMENTS_URL` is empty). The ids of the change calls of the provider are kept 24 hours in the cache and forgotten with it.
5. `mail:check-budget`, every hour (#1477): compares the emails of the month with the quota, sends the alert at 80% to `MAIL_ALERT_TO`, and holds or releases the notification emails (see "Mail volume" in step 4). It does nothing without a quota. Run `php artisan mail:check-budget` to see the numbers.
6. `events:remind`, every minute (#1482): the reminders of the events, 24 hours and 1 hour before the start, for the members who said Yes. Each reminder goes once; a run that comes late skips a reminder whose moment passed (a 24-hour reminder inside the last hour, any reminder of an event that started). It needs the worker of the queue `notifications`, which writes the lines.
7. `notifications:mail`, every minute (#1393): the notification emails. A member who did not see a reply, a mention or a direct message gets one email about it, at the moment that the member chose in the settings (by default, 10 minutes after the first one of the day, then at 17:00 or 08:00). It needs the worker of the queue `mail`. Without this task, no notification email goes, and the notifications stay in the application. An account gets 6 of these emails in 7 days at most: check that the plan of your mail provider has room for them (see "Mail volume" in step 4).
8. `access:settle`, every minute (#1452): ends the access of a member whose end passed, and opens the access whose start came. An access ends at most about a minute after its time. When the scheduler stopped for some time, the first run does the work of the runs that did not come. `php artisan app:health` names a scheduler that did not run for 5 minutes.
9. `access:compare`, every day at 02:50 (#1452): compares the access of each member with its reasons. It repairs a difference and writes an error in the log. There is no difference when everything works.
10. `access:remind`, every 5 minutes (#1452): the reminder before the end of an access, in the application and by email, at 08:00 in the time zone of the member. Each reminder goes once for each end, and none goes for an end that passed. The email needs the worker of the queue `mail`.
11. `plans:settle`, every day at 00:10 (#1910): ends the plans whose last day is over, and gives each community the plan of its reasons ([Plans](#plans)). Without plans it does nothing.
12. `storage:compare`, every day at 04:10 (#1909): compares the files of the communities with their rows in the database, and logs how many files are missing, have no row or have another size, with the first 10 paths of each. It leaves out what is younger than one day and the deleted files that wait, and it changes nothing. Run `php artisan storage:compare` to see the numbers. With [another disk](#another-disk-for-the-files), it also names the files without a row there, and it exits with 1 when a disk is away: it was not compared.
13. `search:build`, every hour (#123): writes the words of the names that the lists of members search, and the words of the posts, the lessons, the pages and the comments, for the ones that do not have them (after an update). It works in small parts, and a run that stops goes on at the next hour. Until it is done, at most about an hour after the update, a search of the members finds a name only as it is written, with its accents. The first run after the update takes some seconds on a usual instance, and some minutes for 200,000 texts. A run with nothing to do takes some seconds at most. Run `php artisan search:build` to do it at once.
14. `storage:settle`, every minute (#1943): deletes the files of deleted content that are still there, because a disk was away or refused, because there were many, or because the server stopped in the middle of a delete. It also deletes what an upload left that a stop of the server cut off, an hour after it began: an upload that still runs keeps its file, however long it takes. It asks again an hour after a file went, for an upload that ended late. It also deletes what is stored of a web page that no community shares any more: its title, its cover and its icon. It leaves a file alone that something still names. It also deletes the unfinished files of an export that was stopped, for example by a restart of the server. `app:health` names the files that wait for longer than a day, or that the disk refused four times.
15. `ownership:settle`, every 5 minutes (#1910): tells the owner of a community that a question about a new owner ended without an answer after its 7 days.
16. `backups:watch`, every day at 07:00 (#1182): tells `MAIL_ALERT_TO` when the last run of [`knowii-backup`](#backup) failed or its newest snapshot is too old. It does nothing on an instance without this script.

The periods come from `config/retention.php` (see step 4).

**With Docker, use [`knowii-backup`](#backup) and not the two commands below.** Without Docker, schedule two commands every day for automatic backups, both or none (the `spatie/laravel-backup` package is installed; see `config/backup.php`):

1. `php artisan backup:run` writes an archive to `storage/app/<APP_NAME>`: the whole database, the files of the members and the `.env` file with your secrets. It leaves out the raw files of the [recordings](#recordings-of-live-rooms) and the exports (`storage/app/exports`). It needs a `pg_dump` of the version of your database or a newer one.
2. `php artisan backup:clean` deletes the old archives. **Without it, every archive stays, with the data that people deleted since.** It keeps them as long as `RETENTION_BACKUPS_*` say, as your privacy policy does, and always the newest one. Over 5 GB, it deletes the oldest ones first.

With cron, as the user of PHP-FPM (`crontab -u www-data -e`):

```
0 1 * * * cd /var/www/knowii && php artisan backup:run >> /dev/null 2>&1
0 2 * * * cd /var/www/knowii && php artisan backup:clean >> /dev/null 2>&1
```

Each archive takes about the size of your files, on the same disk: look at the free space (`df -h`), and copy the archives to another machine. Only the user of PHP-FPM and root can open their folder. Set `BACKUP_ARCHIVE_PASSWORD` in `.env` to encrypt them, and keep this password at another place too. Whoever has an archive without a password reads everything in it.

## 7. Configure nginx

This example uses PHP-FPM 8.5 on Ubuntu. Change the domain, the paths, and the certificate files.

```nginx
# Every other host name: the default server of port 443 closes the connection (it needs no certificate)
server {
    listen 443 ssl default_server;
    listen [::]:443 ssl default_server;
    ssl_reject_handshake on;
    return 444;
}

# Application
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name <YOUR_DOMAIN> www.<YOUR_DOMAIN>;
    root /var/www/knowii/public;
    index index.php;

    ssl_certificate     /etc/ssl/<YOUR_DOMAIN>/fullchain.pem;
    ssl_certificate_key /etc/ssl/<YOUR_DOMAIN>/privkey.pem;

    client_max_body_size 10m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Only the front page of the application runs as a program
    location = /index.php {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        include fastcgi_params;
        # The headers of a page are longer than the 4 KB that nginx keeps room for by itself
        fastcgi_buffer_size 16k;
        fastcgi_buffers 8 16k;
    }

    location ~* \.php(/|$) {
        return 404;
    }

    # The images of the members: a browser keeps an image for 30 days, a proxy for one day. The application answers for an image that
    # is not in the public folder
    location /files/ {
        add_header Cache-Control "public, max-age=2592000, s-maxage=86400";
        try_files $uri /index.php?$query_string;
    }

    # The stored films of replays: only an answer of the application opens this address, never a browser
    location /_films/ {
        internal;
        alias /var/www/knowii/storage/app/replays/films/;
        add_header X-Content-Type-Options nosniff;
    }

    # The films on another disk (storage/places), and no other file of it. The application saw the film a moment ago: when nginx does
    # not find it, the disk went away. A person who opens this address gets the 404 of a page that does not exist
    location ^~ /_places/ {
        location ~ ^/_places/(?<place>[a-z0-9]+)/(?<film>films/[a-z0-9]+/[A-Za-z0-9]+\.mp4)$ {
            internal;
            alias /var/www/knowii/storage/places/$place/$film;
            disable_symlinks on from=/var/www/knowii/storage/places/$place;
            add_header X-Content-Type-Options nosniff;
            error_page 403 404 500 = @disk_away;
        }
        return 404;
    }

    location @disk_away {
        if ($upstream_http_x_accel_redirect = "") {
            return 404;
        }
        add_header Retry-After 300 always;
        return 503;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}

# WebSockets (Laravel Reverb)
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name ws.<YOUR_DOMAIN>;

    ssl_certificate     /etc/ssl/<YOUR_DOMAIN>/fullchain.pem;
    ssl_certificate_key /etc/ssl/<YOUR_DOMAIN>/privkey.pem;

    location / {
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Scheme $scheme;
        proxy_set_header SERVER_PORT $server_port;
        proxy_set_header REMOTE_ADDR $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "Upgrade";
        proxy_pass http://127.0.0.1:4201;
    }
}

# Redirect HTTP to HTTPS
server {
    listen 80;
    listen [::]:80;
    server_name <YOUR_DOMAIN> www.<YOUR_DOMAIN> ws.<YOUR_DOMAIN>;
    return 301 https://$host$request_uri;
}
```

The first block is the default server of port 443: it closes the connection for a host name that is not in a `server_name` (`ssl_reject_handshake` needs nginx 1.19.4 or newer). nginx then sends only your host names to the application, which answers only for the host of `APP_URL`, the names of `TRUSTED_HOSTS` and the loopback names (step 4). Only one `server` block per port can be the default server: when another file of the server already has one, `nginx -t` says so.

The example serves `www.<YOUR_DOMAIN>` too. The simple way for a `www` name is a redirect to the main name in the web server: take the name out of the `server_name` of the application and redirect it to `<YOUR_DOMAIN>` in a `server` block of its own. To serve the application under both names, put the second name in `TRUSTED_HOSTS` and in `SANCTUM_STATEFUL_DOMAINS` in `.env` (`TRUSTED_HOSTS=www.<YOUR_DOMAIN>` and `SANCTUM_STATEFUL_DOMAINS=<YOUR_DOMAIN>,www.<YOUR_DOMAIN>`: the default of that value holds the host of `APP_URL` and no second name). Without one of the two ways, the application answers `400` for that name. A second name is served on the same port as `APP_URL`: a link that the application builds uses the host of `APP_URL`, or the name of `TRUSTED_HOSTS` that the request came by, with the port of `APP_URL` when it is not the default one. `ws.<YOUR_DOMAIN>` needs no entry: nginx sends it to Reverb.

The access log of a web server can hold whole addresses, with their query. The address of the page "Search" and of the page "Members" holds what the person typed, and so do the addresses of the API behind them. Keep that log no longer than `LOG_DAILY_DAYS`, or write none (`access_log off;`).

The `www-data` user (or the user of PHP-FPM) must be able to write to `storage/` and `bootstrap/cache/`.

### Limits of requests and of the body

Knowii limits the requests itself ([ADR 0073](documentation/adr/0073-every-api-route-has-a-limit-of-requests.md)): every route of the API has 600 reads and 120 writes a minute per account, and 60 requests a minute per IP address without an account; the pages that visitors read have 120 a minute per IP address. Some routes have a lower limit of their own. Over a limit, the answer is `429` with `Retry-After`.

The codes of two-factor authentication count per account, on the web and on the API together: 5 wrong codes a minute and 10 an hour. The 10th wrong code of an hour closes the second step of the sign-in of the account until the end of that hour. 20 wrong codes in a day also close it, for one hour the first time. Each next lock in a row lasts twice as long as the one before (2 hours, 4, 8, 16), at most 24 hours; after 24 hours without a lock, the next one is a first lock again. A change or a reset of the password ends the lock and its series at once. Each lock sends one mail to the member, which says whether the second step of the sign-in or the set-up of two-factor authentication was closed ([ADR 0076](documentation/adr/0076-each-lock-of-the-second-step-in-a-row-lasts-twice-as-long.md)). These numbers are not configuration values.

A request body is limited to 1 MB (`413`), except a form with files (`multipart/form-data`) on the four upload routes, which check their files themselves; a body in chunks without a length gets `411`. Knowii checks the length of a body before it reads it, but PHP reads a form body before Knowii starts: the proxy must limit the body too. Give it two values: 1 MB for every path, and the size of the largest upload (`post_max_size` of PHP, 55 MB in `docker/production/php.ini`) for the upload routes only. With nginx, in the `server` block of the application:

```nginx
# Every path: 1 MB
client_max_body_size 1m;

# The upload routes: the image of a post or a page, the avatar, the file of a course and the file of invitations
location ~ ^/api/v1/(user/avatar|communities/[^/]+/(uploads|invitation-imports|spaces/[^/]+/materials))$ {
    client_max_body_size 55m;
    # Behind a container: the same lines as the location of the application (proxy_pass)
    # With PHP-FPM: send the request to index.php here, not through try_files (the PHP location has the 1 MB limit)
    # include fastcgi_params;
    # fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
    # fastcgi_pass unix:/run/php/php8.5-fpm.sock;
}
```

The proxy answers `413` itself over its limit. The production image of Knowii limits the body of every path to 60 MB (`docker/production/Caddyfile`), a little above `post_max_size`.

The limits per IP address read the address that the proxy gives in `X-Forwarded-For` (`TRUSTED_PROXIES`). The examples of this guide replace that header with the address of the client: keep that line in your proxy, else a client chooses its address and every visitor behind a CDN shares one count.

## 8. Update your instance

Read the release notes (`CHANGELOG.md`) before you update. They tell you about new or changed environment values.

From the release that takes the values of one instance from configuration (#1653, ADR 0055): set `LEGAL_OPERATOR` and `LEGAL_CONTACT_EMAIL` in `.env` before you update. Without them the new release answers `503` on every address and its workers do not start. See ["Instance values"](#instance-values) in step 4. The footer and the structured data name nobody until you set the `INSTANCE_*` values. Set them before the first command below: between the checkout and `php artisan optimize`, the instance answers `503` in any case, because the stored configuration is the one of the old release.

From the release in which the application answers only for its own host names: when people reach your instance by a second host name (for example `www.<YOUR_DOMAIN>`), set `TRUSTED_HOSTS` in `.env` before you update. Without it the new release answers `400` for that name. The host of `APP_URL` needs no entry, but `APP_URL` must be the exact public address with its scheme (`https://<YOUR_DOMAIN>`): with another host name in it the new release answers `400` to every visitor, and without a host in it `503` on every address. A load balancer or a monitor that calls the application by an address needs that address in `TRUSTED_HOSTS`. An instance that copied the proxy example of an older version of this guide takes over the new lines of the example: the proxy gives the forwarded values itself (["The proxy"](#the-proxy)). See `TRUSTED_HOSTS` in step 4 and the nginx example of step 7.

From the release in which the cookies belong to one host ([ADR 0068](documentation/adr/0068-the-cookies-belong-to-one-host.md)): before you update, set `SESSION_COOKIE=__Host-knowii_session` and empty `SESSION_DOMAIN` in `.env` (`SESSION_SECURE_COOKIE=true` and `SESSION_PATH=/` stay). Without the two values the new release answers `503` on every address in production. The new name of the cookie ends every open session once: the members sign in again. A client of the API on another origin that sent cookies now sends a token. See ["The cookies belong to one host"](#the-cookies-belong-to-one-host) in step 4.

From the release that reads the legal texts only from `storage/app/legal/` (#1653, ADR 0055): copy your texts to that folder before you update. The new release serves no text of the repository, so a legal page without a file there answers 404 (["Legal pages"](#legal-pages) in step 4). The release that you run now already reads `storage/app/legal/<file>.md` before its own file, so with the copy first no page answers 404 at any moment. It ignores `subprocessors.json`, which only the new release reads. Do what applies to you, from the root of the repository:

From the release in which the session of a signed-in person has a cookie of its own ([ADR 0102](documentation/adr/0102-a-request-writes-in-the-session-only-what-it-changed.md)): add the row of `{{cookies.account}}` ("Keeps you signed in") to your privacy policy, write "Keeps what the pages remember while you are signed out" in the row of `{{cookies.session}}`, and change its `updated` date. `resources/legal-templates/policy.md` has both rows. Nobody has to sign in again.

1. The instance that the project hosts, once, before the update:

   ```bash
   git fetch --tags
   mkdir -p storage/app/legal && git archive <new release tag> deploy/knowii.net/legal | tar -x --strip-components=3 -C storage/app/legal
   ```

   Then, for every later update, this line comes in its deploy script directly after the line that gets the new code (`git checkout` or `git pull`), so that a change of a text in the repository reaches the site with the same deploy. Before that line, the folder would still hold the texts of the release before:

   ```bash
   mkdir -p storage/app/legal && cp deploy/knowii.net/legal/*.md deploy/knowii.net/legal/subprocessors.json storage/app/legal/
   ```

2. Every other instance, before the update: each legal page that you want is a file in `storage/app/legal/`, with your own `subprocessors.json`. If you served the texts of the repository until now, they described another instance: write your own. To start from the templates:

   ```bash
   git fetch --tags
   mkdir -p storage/app/legal && git archive <new release tag> resources/legal-templates | tar -x --strip-components=2 -C storage/app/legal
   mv storage/app/legal/subprocessors.example.json storage/app/legal/subprocessors.json
   ```

   Then replace every `[TODO: ...]` mark, list your own services in `subprocessors.json`, add the `updated` line, and set `draft: false` in each file. A file that you already have in `storage/app/legal/` with the same name is replaced by the template: save it first. The release that you run serves a file of this folder as soon as it is there, with its draft notice, and a release from before this change shows `{{operator}}`, `{{contact}}` and `{{site}}` as they are written: prepare the texts in another folder and copy them when they are ready, or do it after the update. No command removes a text: to retire a page, delete its file in `storage/app/legal/`.

3. With Docker: see ["Update"](#update) in the Docker section.

Then run the commands below.

To update to a new release, run these commands from the root of the repository:

```bash
git fetch --tags
git checkout <new release tag>
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build
php artisan config:clear     # the migrations read the configuration of the new release
php artisan migrate --force
php artisan optimize
php artisan plans:settle     # only with a file of plans: without one it does nothing
php artisan removals:apply   # does something after a restore only
php artisan queue:restart    # the workers restart with the new code
php artisan reverb:restart   # the WebSocket server restarts with the new code
sudo systemctl reload php8.5-fpm
```

From the release that adds the queue `mail` (#1477, ADR 0054), run the second queue worker of step 6 (`knowii-queue-mail`), or set `MAIL_QUEUE=default`. With Docker, `up -d` starts the new service `queue-mail`.

From the release that adds the queue `captures` (ADR 0018), run the third queue worker of step 6 (`knowii-queue-captures`), or add `captures` to the `--queue` option of the first worker. With Docker, `up -d` starts the new service `queue-captures`. The captures that wait on `default` from before the update are still run by the first worker.

Some releases need one more step after the migration. The release that adds smaller sizes for uploaded images ([ADR 0040](documentation/adr/0040-stored-sizes-of-uploaded-images.md)) needs this, in this order:

```bash
php artisan migrate --force
php artisan uploads:build-sizes     # builds the smaller versions of the images that exist
php artisan content:render-again    # renders the stored HTML again, so old content gets srcset and galleries
```

Both commands accept `--dry-run`, and you can run them again: they only do what is left to do. A file that is missing is reported and skipped, never deleted.

The release in which an image in a text is an uploaded image or an image of an http(s) address ([ADR 0013](documentation/adr/0013-markdown-rendered-on-the-server.md), point 6) needs `php artisan content:render-again` after the update, so that the stored HTML follows the rule too. The release in which a text of a member has no heading of level 1 (point 7 of the same ADR) needs it too, and so does the release in which the box of a task has a name for a screen reader (point 9).

The release that counts the storage of the communities (#1909, [ADR 0089](documentation/adr/0089-the-storage-of-a-community-is-the-sum-of-its-stored-files.md)) needs this after the migration:

```bash
php artisan uploads:measure         # reads what the files that exist take
```

It accepts `--dry-run`, and you can run it again: it only does what is left to do. A file that is missing is reported and skipped. Until it ran, an old image counts without its smaller versions, and the images of an old saved article do not count.

The release in which an image keeps one address (#1945, [ADR 0098](documentation/adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md)) needs this, and the location `/files/` of [step 7](#7-configure-nginx):

```bash
php artisan storage:link        # makes the link public/files
php artisan migrate --force     # changes the addresses in the stored texts: about 20 seconds for 200,000 posts
php artisan files:addresses     # after the restart of the workers: a text that an old worker wrote in between
```

With Docker, the image makes the link and runs the migration by itself. `files:addresses` accepts `--dry-run`, and you can run it again. The addresses of before (`/storage/...`) lead to the new ones for good. Without Docker, remove the link of before once the new release runs: `rm public/storage`. With it, the web server still sends the images at the address of before, and nothing is wrong. To go back to the release before after you removed it, run `php artisan storage:link` with that release: it makes the link again.

To go back to the release before it, change the addresses back first, with the new release still in place:

```bash
php artisan files:addresses --back
```

It stops, and changes nothing, when an image is on another disk than `public`: the release before finds no image there. Run it just before the change of the release, because the new release writes the new address in each new text. When you update again later, run `php artisan files:addresses` after the migration.

### The places of the files

From the release in which each community has a place for its files (#1943, [ADR 0100](documentation/adr/0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md)), three settings are gone: `UPLOADS_DISK`, `COURSE_MATERIALS_DISK` and `UPLOADS_PUBLIC_URL`. So is the disk `s3` of `config/filesystems.php`. **An instance with the values of the examples (`public`, `local` and an empty one) does nothing: its files stay where they are.**

On any other instance, the migration stops, says what it found, and changes nothing in this step. Your files are where they were. Without Docker, and with changes of your own in `config/filesystems.php`, git refuses the new release: keep a copy of your file outside the folder, run `git checkout -- config/filesystems.php`, and put your disks back in step 3. **Update with your `.env` as it is, and change it after the message:** an older instance needs the value of `UPLOADS_DISK` once more, to write into each row where its image is. Then do these steps in this order.

**With Docker**, the new image does not start, and `knowii-update.sh` goes back to the image of before. Stop its timer until the end of the steps. The commands run in a container of their own, from the folder of the Compose file. The first line reads the message of the new image: it runs the migrations and nothing else, and you can run it again after each step. `<state>/failed` holds the digest of the image. The second line is for the commands of the steps, the third one for the SQL:

```bash
KNOWII_IMAGE=<the new image> docker compose -f compose.production.yaml run --rm --no-deps app true
docker compose -f compose.production.yaml run --rm --no-deps --entrypoint bash app -c '<command>'
docker compose -f compose.production.yaml exec postgres sh -c 'psql --username="$POSTGRES_USER" --dbname="$POSTGRES_DB"'
```

1. **Stop everything that writes a file**, until step 6. Without Docker: `php artisan down`, and stop the workers of [step 6](#6-run-the-processes). The code of the new release is in place already: until the end of the steps, images on a disk of your own do not open, and no upload works. With Docker: `docker compose -f compose.production.yaml stop app queue queue-mail queue-captures reverb scheduler`.
2. **A setting with a value of its own.** Take the line out of `.env`. The new files go to the folders of the instance from now on: images to `storage/app/public`, files of courses to `storage/app/course-materials`, films to `storage/app/replays`. Look at the space there first. The origin of `UPLOADS_PUBLIC_URL` goes to `CSP_IMG_SRC`, and to `CSP_MEDIA_SRC` when audio or video comes from there.
3. **Files on a disk that you added to `config/filesystems.php`.** They stay there. Take the `config/filesystems.php` of the new release, put your disk back into the list `disks`, and write its name in the list `places` with the kinds that it holds: `images` and `pictures`, or `course_files` and `films`. A place never holds both groups. The application then sends these files. With Docker, this file is inside the image: mount your own one at `/app/config/filesystems.php` in each service, and take the one of the release again at each update.

   ```php
   'places' => [
       ...FilePlaces::OF_TODAY,
       'archive' => ['images', 'pictures'],
   ],
   ```

   One disk that has images and files of courses becomes two. Make a second disk in `disks`, for example `archive2`, with a folder of its own beside the first one. Move the folder `course-materials` there (`mv` on one volume needs no space), add `'archive2' => ['course_files', 'films']` to `places`, and change the rows:

   ```sql
   UPDATE course_materials SET disk = 'archive2' WHERE disk = 'archive';
   ```

   Files of courses can also stay at a storage service: Laravel has a disk `s3` of its own that reads the same `AWS_*` values, so keep these values and the package, and add `'s3' => ['course_files']` to `places`. Write this disk into `disks` with `'stream_reads' => true`: without it, the application reads each whole file into its memory before it sends it. Images from there go to the server: copy them to `storage/app/public` with the tool of the service, then do step 5 with `s3` in place of `local`.

4. **Files of courses on the disk `public`.** Their place is `local`:

   ```bash
   cp -a storage/app/public/course-materials storage/app/
   diff -rq storage/app/public/course-materials storage/app/course-materials
   ```

   A line `Only in storage/app/public` names a file that the copy did not take. Go on when there is none.

   ```sql
   UPDATE course_materials SET disk = 'local' WHERE disk = 'public';
   ```

   A file of a course has one place, the private one. So delete the folder of before now, and not later:

   ```bash
   rm -r storage/app/public/course-materials
   ```

5. **Images on the disk `local`.** Their place is `public`. A folder that is not there is a message of `cp` and nothing more. Run the commands as root or as the user of PHP: the files belong to this user, and the application deletes them later.

   ```bash
   cp -a storage/app/{uploads,avatars,resources,community-resources} storage/app/public/
   chmod -R a+rX storage/app/public
   for folder in uploads avatars resources community-resources; do diff -rq storage/app/$folder storage/app/public/$folder; done
   ```

   ```sql
   UPDATE uploads SET disk = 'public' WHERE disk = 'local';
   UPDATE users SET avatar_disk = 'public' WHERE avatar_disk = 'local';
   UPDATE resources SET cover_image_disk = 'public' WHERE cover_image_disk = 'local';
   UPDATE resources SET favicon_disk = 'public' WHERE favicon_disk = 'local';
   UPDATE community_resources SET captured_images_disk = 'public' WHERE captured_images_disk = 'local';
   ```

6. **Start the new release.** Without Docker: `php artisan config:clear`, `php artisan migrate --force`, `php artisan optimize`, then `php artisan up` and the workers. With Docker: `up -d --wait` with the new image, or delete `<state>/failed` and start the timer again. When the migration stops again, do the steps that it names now, also the copies.
7. **Look, then delete the copies of step 5.** Open an image, the picture of a person and a file of a course. `php artisan storage:compare` says if each image of a text or an article, each file of a course and each film has its file; it leaves out the last 24 hours, the pictures of people and the covers of web pages. Only then delete what you copied. From now on nothing looks there, and a file that a member deletes would stay:

   ```bash
   rm -r storage/app/{uploads,avatars,resources,community-resources}           # after step 5
   ```

An instance from before [ADR 0098](documentation/adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md) has the new addresses in its texts when this step stops. Go forward with these steps, not back to the release before.

### Security fixes

1. A security fix comes in a new release. Only the newest release gets fixes.
2. Each fix has a security advisory: https://github.com/knowii-oss/knowii/security/advisories. It says which versions are concerned and what to do.
3. To get a message for each advisory: on the page of the repository, press "Watch", choose "Custom", and select "Security alerts".
4. If you find a security problem, read [`SECURITY.md`](SECURITY.md). Do not open a public issue.
5. Name the security contact of your instance with `SECURITY_TXT_CONTACTS`: the application serves it in `/.well-known/security.txt`. A report about your instance (its server, its configuration) goes to you. A report about the code goes to this project, as `SECURITY.md` says.

## Docker

Instead of steps 1 to 8, you can run Knowii with Docker. The repository has a production image (`Dockerfile`) and one Compose project (`compose.production.yaml`) with these services: `app` (the web server, FrankenPHP), `queue` (the queue worker), `queue-mail` (the worker of the notification mail), `queue-captures` (the worker of the captures of resources), `reverb` (WebSockets), `scheduler` (the scheduled tasks) and `postgres` (PostgreSQL 18). The application services use the same image with another command. You need Docker with the Compose plugin, a reverse proxy that ends the TLS (see below), and nothing else: no PHP, Composer or Node.js on the server. The image never runs development tools. See [ADR 0046](documentation/adr/0046-production-image-and-compose.md).

### Get the image

GitHub Actions builds the image and, when the repository variable `PUBLISH_IMAGE` is `true`, pushes it to the container registry of the repository: `ghcr.io/knowii-oss/knowii:main` (the latest `main`), `ghcr.io/knowii-oss/knowii:sha-<short>` (one commit). Pin a `sha-` tag in production. To build it yourself instead, run `docker build -t knowii:local .` and set `KNOWII_IMAGE=knowii:local`.

### First start

1. Copy `compose.production.yaml` and `.env.production.example` to a folder of the server. Name the second one `.env`.
2. Edit `.env`: replace every `CHANGE_ME`, and set `COMPOSE_PROJECT_NAME` (mandatory: one name per environment, so that two environments never share volumes), `APP_URL`, `REVERB_HOST` and `REVERB_ALLOWED_ORIGINS` to your domain. `SESSION_DOMAIN` stays empty (["The cookies belong to one host"](#the-cookies-belong-to-one-host)). Generate `APP_KEY` with `docker run --rm --entrypoint php ghcr.io/knowii-oss/knowii:main artisan key:generate --show`. `ROBOTS_ALLOW_INDEXING=false` is the safe default: set it to `true` only on the public instance. Step 4 explains the other values, the `OIDC_*` ones too: register `https://<your domain>/auth/oidc/callback` at the provider.
3. Start the stack: `docker compose -f compose.production.yaml up -d`. The `app` service runs the migrations, then the other application services start. `docker compose -f compose.production.yaml ps` shows `healthy` for every service after about a minute.
4. Put the reverse proxy in front (next section). The app listens on `127.0.0.1:3400` and Reverb on `127.0.0.1:3401` (`KNOWII_APP_PORT` and `KNOWII_REVERB_PORT` change them). No other port is published, and the database has none.

The two required values: `LEGAL_OPERATOR` and `LEGAL_CONTACT_EMAIL` are empty in `.env.production.example`. Set them in step 2, and before an update from a release that did not need them ([Instance values](#instance-values) in step 4). Without them `/up` answers `503`, the `app` service never becomes healthy, `up -d --wait` fails, and the other services do not start, because they wait for `app`. `docker compose -f compose.production.yaml logs app` shows which value is missing.

### The proxy

One host name serves the app and Reverb. The proxy sends `/app/` and `/apps/` (the WebSocket connection and the Reverb API) to Reverb, and everything else to the app. In `.env`, `REVERB_HOST` is that host name, `REVERB_PORT=443` and `REVERB_SCHEME=https`: the browser connects to the proxy, not to the container. When the proxy listens on another port, write that port in `REVERB_PORT` (for example `8443`): the browser uses it from the next start of the containers. A browser that was here before can keep the old port until the next version of the image or a reload without its cache, because it stores the files of the application. Set `TRUSTED_PROXIES=*` when the proxy runs on the same server (the ports are published on `127.0.0.1`, so only the proxy reaches them). The application answers only for the host of `APP_URL`, the names of `TRUSTED_HOSTS` and the loopback names (the health check of the `app` service calls `127.0.0.1`): a second host name of the proxy goes in `TRUSTED_HOSTS` and in `SANCTUM_STATEFUL_DOMAINS` (step 4), and the default server of step 7 goes in front of the `server` block below. An nginx example (change the domain and the certificate files):

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name app.example.com;

    ssl_certificate     /etc/ssl/app.example.com/fullchain.pem;
    ssl_certificate_key /etc/ssl/app.example.com/privkey.pem;

    # Same as upload_max_filesize and post_max_size of docker/production/php.ini (50 MB of course materials by default)
    client_max_body_size 55m;

    # The headers of a page are longer than the 4 KB that nginx keeps for them by default
    proxy_buffer_size 16k;
    proxy_buffers 8 16k;

    # WebSockets (Reverb)
    location ~ ^/apps?/ {
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_read_timeout 3600s;
        proxy_pass http://127.0.0.1:3401;
    }

    # The application
    location / {
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Host $http_host;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Prefix "";
        proxy_pass http://127.0.0.1:3400;
    }
}
```

`deploy/server/nginx-site.conf.template` is this example as a file with placeholders, with the limits of the body of ["Limits of requests and of the body"](#limits-of-requests-and-of-the-body) and an include for the address of the visitor. The proxy gives `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port`, `X-Forwarded-Proto` and `X-Forwarded-Prefix` itself, so a value of a visitor is not passed on. When another proxy or a CDN stands in front of this one, `$remote_addr` is the address of that proxy: set the address of the visitor first with the `real_ip` module of nginx, for the address ranges of that proxy only.

### Update

Change `KNOWII_IMAGE` in `.env` to the new tag (or keep `main`), then:

```bash
docker compose -f compose.production.yaml pull
docker compose -f compose.production.yaml up -d --wait
docker compose -f compose.production.yaml exec -T app php artisan app:health
```

From the image that reads the legal texts only from `storage/app/legal/` (#1653, ADR 0055): copy your texts into the volume before `pull`, else your legal pages answer 404 after the update (["Legal pages"](#legal-pages) in step 4). `storage/app` is the volume `storage`, and the image holds no `deploy/` folder. From the folder of the Compose file, with your texts (the `.md` files and `subprocessors.json`) in a folder of the server:

```bash
tar -c -C <folder of your texts> . | docker compose -f compose.production.yaml run --rm --no-deps -T --entrypoint sh app -c 'mkdir -p /app/storage/app/legal && tar -x -C /app/storage/app/legal'
```

The image that runs now already reads these files before its own, so no page answers 404 at any moment. The Compose file, the image and the entrypoint need no change. Use the same command later to replace a text: the application serves the new file at the next request. To start from the templates, take the files of `resources/legal-templates/` from the repository at the tag of your image, and prepare them as ["Update your instance"](#8-update-your-instance) says.

The `app` service runs the migrations when it starts, and the other services restart on the new image after it is healthy. Read the release notes (`CHANGELOG.md`) first: some releases need the extra commands of step 8, which you run as shown below. To go back, set the previous tag and run `up -d --wait` again: the migrations of the newer version stay in the database, so only go back to a version that tolerates them. The images in the texts need `php artisan files:addresses --back` before you go back to an image from before [ADR 0098](documentation/adr/0098-a-file-has-one-address-and-its-row-says-where-it-is.md) (step 8).

### Update by itself (optional)

The server can fetch each new image by itself, with nothing that connects to it from outside. `deploy/server/` holds a script, a systemd service and a timer, a file of settings, and an nginx site template. Every 5 minutes, the timer asks the registry whether the tag that you follow (`KNOWII_FOLLOW_TAG`: `main`, or a `sha-` tag) points at a new image. When it does, the script pulls the image by its digest, reads its commit, and downloads the files of that commit from the source repository of its settings (`KNOWII_SOURCE_REPOSITORY`, `knowii-oss/knowii` by default). It copies your legal texts of that commit, starts the new image, waits until every service is healthy, and runs `php artisan app:health`. Only then does it record the new image as deployed. When a step fails, or a run stopped before its end, it puts the legal texts and the image of before back, and does not try that image again. It removes the old images that it pulled itself, and keeps the one that runs and the one before.

1. Your values stay in `.env` and, if you need one, in an override file that you name in `KNOWII_COMPOSE_OVERRIDE_FILE`. The script never writes them.
2. The script never changes the Compose file of your server: you do it. It compares your file with the Compose file of the commit of the image that runs, and writes a line at each run while the two differ. The runbook says how to read the difference and update the file.
3. `KNOWII_LEGAL_DIR` names a folder of the repository with the legal texts of your instance. Leave it empty when your texts are not in the repository: the script then copies none, and you copy them as the section above says.
4. The first start is by hand. The script starts only a project that already runs.

Install it, read its log, stop it and roll back by hand: [the runbook "Deploy and roll back acceptance"](documentation/runbooks/deploy-and-roll-back-acceptance.md). The steps work for any instance.

### Logs

Every service of `compose.production.yaml` writes its log with the `local` driver of Docker, at most 3 files of 10 MB a container, whatever the Docker settings of your server. No option of the `local` or `json-file` driver limits the age of a log, and the log of a container goes with the container. The privacy policy shows `LOG_DAILY_DAYS` of `.env` (14 by default) as the days of the logs ([ADR 0030](documentation/adr/0030-retention-periods-enforced-by-scheduled-tasks.md)). To keep that promise, recreate the containers before the oldest one is that old:

1. With the timer of "Update by itself", this is on by default (`KNOWII_RENEW_CONTAINERS=true`). The script reads `LOG_DAILY_DAYS` from `.env`. It recreates every container of the project, the database too, when the oldest one is older than `LOG_DAILY_DAYS` minus 1 days, at `KNOWII_RENEW_HOUR` (the time of the server, `04` by default), or at any hour once the oldest one is older than `LOG_DAILY_DAYS` days minus 12 hours. It keeps the image and the volumes. **The application stops for up to a minute or two**: the `app` service builds its caches and checks the migrations before it is healthy, and the other services wait for it. A new image recreates the application services only, not the database, so the renewal still comes.
2. Without the timer, or with `KNOWII_RENEW_CONTAINERS=false`, you must hold the days yourself, for example with `docker compose -f compose.production.yaml up -d --force-recreate --wait` before the oldest container is `LOG_DAILY_DAYS` days old.

`docker compose -f compose.production.yaml logs -f app` reads the log of a service.

### Health checks

`/up` answers without touching the database: Docker and the proxy use it. `php artisan app:health` is the deep check: it tests the database, the migrations, the cache, the queue connection, the mail worker (`mail-queue`, with the `database` queue only: it fails when a job of the mail queue waits for more than 10 minutes and the worker ended no job of that queue in the same time, so a long backlog behind the rate limit is not a failure) and Reverb, prints one line per check and exits with 1 when one fails. With [live rooms](#live-rooms), it also tests the media server: a problem there is a line `WARN` and leaves the exit code alone, because the application works without it (`--only=rooms` exits with 1). Without live rooms there is no such line, and `--only=rooms` says that they are not set. The line `storage` warns in the same way about [another disk](#another-disk-for-the-files) that is away, wrong or nearly full, about deleted files that do not go, and about folders of `storage/app/public` that are not of Knowii. An instance with nothing to say about them has no such line. The line `backups` warns when the last run of [`knowii-backup`](#backup) failed, or when its newest snapshot is older than 26 hours. The line `media` warns in the same way, about what your instance has: the disk of the [films](#films-of-replays), when it stores one, and the [recorder](#recordings-of-live-rooms), when it is set. An instance with neither has no such line. With [plans](#plans), the line `plans` warns when the file has no plan that a community needs, or when `plans:settle` did not end for 26 hours. The line `removals` warns when something that was deleted came back with a backup, and says what you have to do ([What stays deleted after a restore](#what-stays-deleted-after-a-restore)). `--json` prints one JSON object with the same results. It runs only on the command line, so it shows no detail to the internet.

### Live rooms

Optional. The voices and the pictures of a live room go through a media server ([LiveKit](https://github.com/livekit/livekit)) that runs beside the application ([ADR 0092](documentation/adr/0092-a-live-room-is-the-place-of-an-event.md)). Without this section, your instance has no more containers, ports or routes than before.

**This version has the live rooms on the page of an event.** With the settings below, "Here, in a live room" is the first choice of the form, and the people join on the page of the event, with a browser and nothing to install. Leave the [recorder](#recordings-of-live-rooms) off in this version. A chat in the room comes in a later version. To prepare your server without the rooms, keep `rooms` in `FEATURES_OFF`: nobody gets the choice. The health check asks the media server once you take it out.

The steps are for an instance that runs with `compose.production.yaml`.

#### Look at your server first

1. **Memory and processors.** The media server takes about 20 MB while nobody is there, and at most 1 GB of memory and 2 processors. `free -h` must show 1 GB `available`, and `nproc` 4 processors or more: the application needs its own part. For about 12 people at the same time, this is an estimate, not a measure.
2. **Disk.** The image takes about 100 MB, and the log at most 30 MB. The media server stores nothing else. `df -h /var/lib/docker` shows the free space.
3. **The public IPv4 address is on the server itself.** `ip -4 -oneline address` must list it. Some providers give the server a private address and send the public one to it from outside: then the start stops with `bind: cannot assign requested address`. **This version does not support such a server.** Use one with its public address on the machine.
4. **Port 443 for UDP is free.** `sudo ss -lunp 'sport = :443'` must list nothing. A proxy that speaks HTTP/3 has this port already: Caddy does it by default, and nginx does it with `listen 443 quic`. The start then stops with `failed to bind port <address>:443/udp` and `address already in use`. You have two choices:
   1. Turn HTTP/3 off in the proxy. The pages then use HTTP/2, and nobody loses anything. Caddy: `{ servers { protocols h1 h2 } }` at the top of the `Caddyfile`. nginx: take the `quic` lines out.
   2. Keep HTTP/3, and give the relay another port, for example `ROOMS_RELAY_PORT=3478`. The people whose network lets only port 443 out cannot join a live room then. Everybody else can.

A network that lets only TCP on port 443 out cannot take part in both cases, because the proxy has that port.

#### Turn it on

1. **A name.** Make a DNS record of type A for the media server, for example `rooms.<YOUR_DOMAIN>`, with the public IPv4 address of the server. It must point to the server itself: a content network (CDN) does not carry the voices and the pictures, so with Cloudflare the record is "DNS only".
2. **The ports.** Let these in, in the firewall of the server and in the one of your provider:

   | Port     | For                                                                       |
   | -------- | ------------------------------------------------------------------------- |
   | 443 TCP  | The proxy, as for the pages                                               |
   | 7882 UDP | The voices and the pictures                                               |
   | 7881 TCP | The same, for a network that lets no UDP out                              |
   | 443 UDP  | The relay, for a network that lets only port 443 out (`ROOMS_RELAY_PORT`) |

   The relay passes the voices and the pictures of the people in a room. On this server it reaches only the port that carries them (`ROOMS_UDP_PORT`), and it sends nothing to a private address. **Does your server have more than one public IPv4 address?** Then write the other ones in `ROOMS_RELAY_DENY` (step 4).

3. **A folder of its own** for the media project, beside the folder of the application, never the same one:

   ```bash
   mkdir <media folder> && cd <media folder>
   base=https://raw.githubusercontent.com/knowii-oss/knowii/<commit>
   curl -fsSL -o compose.media.yaml "$base/compose.media.yaml"
   curl -fsSL -o .env "$base/.env.media.example"
   chmod 600 .env
   openssl rand -hex 32
   ```

   The last command prints a secret. `<commit>` is the commit of the image that you run. This command prints it, in the folder of the application:

   ```bash
   docker inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$(docker compose -f compose.production.yaml ps -q app)"
   ```

4. **The values of the media project**, in `<media folder>/.env`:

   | Value                                                     | What to write                                                                                           |
   | --------------------------------------------------------- | ------------------------------------------------------------------------------------------------------- |
   | `KNOWII_PROJECT`                                          | The `COMPOSE_PROJECT_NAME` of the application. The media project gets the name `<KNOWII_PROJECT>-media` |
   | `ROOMS_API_KEY`                                           | A name for the application, for example `knowii`: 3 to 64 letters, digits, `-` and `_`                  |
   | `ROOMS_API_SECRET`                                        | The secret of step 3: 32 characters or more                                                             |
   | `ROOMS_NODE_IP`                                           | The public IPv4 address of the server                                                                   |
   | `ROOMS_RELAY_DENY`                                        | Optional: the other public IPv4 addresses of the server, for example `203.0.113.5/32,203.0.113.6/32`    |
   | `KNOWII_ROOMS_PORT`                                       | Optional: the port on `127.0.0.1` for the proxy (`3402`)                                                |
   | `ROOMS_UDP_PORT`, `ROOMS_TCP_PORT` and `ROOMS_RELAY_PORT` | Optional: the public ports (`7882`, `7881`, `443`). Two instances on one server need different ones     |
   | `KNOWII_NETWORK`                                          | Optional: the Docker network of the application, when it is not `<KNOWII_PROJECT>_default`              |

5. **Start it.** The application runs already, because the media server joins its network:

   ```bash
   docker compose -f compose.media.yaml --profile rooms up -d --wait
   ```

6. **The proxy.** In the site of the application, write no access log for the addresses of a live room (`^/api/v1/communities/[^/]+/spaces/[^/]+/events/[^/]+/room(/|$)`), because they name the event and the person: `deploy/server/nginx-site.conf.template` does it with a `location` of its own, so take it over in your own web server. `deploy/server/nginx-rooms-site.conf.template` is the site of the name of step 1. It sends `/rtc` to the media server, answers 404 to everything else, and limits the new connections of one address. It needs a certificate for that name, and it answers on port 443 only: a certificate that is checked over port 80 needs a site of its own there, or a check by DNS. The first line needs `base` of step 3: set it again in a new terminal. This file writes no log, because the address holds a personal key. With another proxy, keep these rules.

   ```bash
   curl -fsSLO "$base/deploy/server/nginx-rooms-site.conf.template"
   sed -e 's#<ROOMS_HOST_NAME>#rooms.example.com#' -e 's#<CERTIFICATE_FILE>#<file>#' -e 's#<CERTIFICATE_KEY_FILE>#<file>#' -e 's#<ROOMS_PORT>#3402#g' nginx-rooms-site.conf.template | sudo tee /etc/nginx/conf.d/rooms.conf >/dev/null
   sudo nginx -t && sudo systemctl reload nginx
   ```

7. **The application.** Set the four values in **its** `.env`, then start it again (`docker compose -f compose.production.yaml up -d --wait` in its folder):

   | Value                                  | What to write                                                                         |
   | -------------------------------------- | ------------------------------------------------------------------------------------- |
   | `ROOMS_URL`                            | `wss://` and the name of step 1, for example `wss://rooms.example.com`                |
   | `ROOMS_API_URL`                        | `http://livekit:7880`: the name of the media server on the network of the application |
   | `ROOMS_API_KEY` and `ROOMS_API_SECRET` | The same as in step 4                                                                 |

   Set the four of them, or none. With only a part of them, or with a wrong value, the application does not start, and its log names the setting.

   Four more values are optional:

   | Value                | What it does                                                                                                                                               |
   | -------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
   | `ROOMS_MAX_PEOPLE`   | How many people one room holds: 2 to 100 (`12`). One place is kept for a person who runs it                                                                |
   | `ROOMS_MAX_CAMERAS`  | How many cameras are on in one session at the same time: 1 to 100 (`12`). The next person reads that the most are on, and still speaks and sees the others |
   | `ROOMS_MAX_MINUTES`  | How long a session can last: 30 to 1440 minutes (`240`). An event with a live room lasts 20 minutes less at most (see below)                               |
   | `ROOMS_MAX_SESSIONS` | How many events with a live room can take place at the same time, in all the communities of the instance: 1 to 20 (`1`)                                    |
   | `ROOMS_MAX_BOOKED`   | How many events with a live room one community can have ahead: 1 to 1000 (`30`)                                                                            |

   **The rooms are booked.** A published event with a live room keeps the rooms from 10 minutes before its start to 10 minutes after its end. When they are taken at that time, the event is not published or moved, and the person reads the next free times. So nobody comes to a room that cannot open. With `ROOMS_MAX_SESSIONS=1`, there are 20 minutes between two events. A session that lasts longer than planned goes on until the rooms are booked for another event. The people in it read this 15 minutes before.

   **When you lower a value**, every event that is published already keeps its time and its places:

   1. `ROOMS_MAX_SESSIONS`: these events all take place, so more sessions than the new number can run then.
   2. `ROOMS_MAX_MINUTES`: a longer event still lasts to its planned end.
   3. `ROOMS_MAX_BOOKED`: a community with more events ahead keeps them, and publishes a new one when it is below the number.
   4. `ROOMS_MAX_PEOPLE`: a "Yes only" event with more Yes answers than the new size keeps a place for each of them, so its room is larger.

   The room of a "Yes only" event can also hold more people than `ROOMS_MAX_PEOPLE` when several of the people who run it come without a Yes: each member who said Yes still gets in.

   Change these values while no room is open: a session that lasts longer than planned can close without its warning.

8. **Check it**, in the folder of the application:

   ```bash
   docker compose -f compose.production.yaml exec -T app php artisan app:health --only=rooms
   ```

   `OK   rooms` says that the application reaches the media server, that both have the same key, secret and time, and that the name of step 1 leads to it. `The live rooms are not set on this instance` says that the settings of step 7 did not reach the application. It cannot see the firewall in front of the server: test the ports as the next part says.

   One media server is for one application. The application ends every room that it does not know.

9. **The other way.** The media server tells the application when somebody comes or goes, at `http://app:8000/webhooks/rooms`, inside the Docker network and with a signature. There is nothing to set: `app` is the name of the service in `compose.production.yaml`, and the application accepts that name for this one address. Without these messages everything still holds, only up to a minute later: the scheduler looks at every open room each minute.

#### When it does not work

The media server writes no log line while it works, because every line would name a person. A wrong value in its `.env` still shows in `docker compose -f compose.media.yaml --profile rooms logs`. For everything else, ask `app:health --only=rooms`. It names the cause:

| It says                                                   | Do this                                                                                                                                     |
| --------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| `no connection to ROOMS_API_URL`                          | `docker compose -f compose.media.yaml --profile rooms ps` must show `healthy`. Compare `KNOWII_PROJECT` with the project of the application |
| `it does not know the key` or `the secret is another one` | Copy `ROOMS_API_KEY` and `ROOMS_API_SECRET` from one `.env` to the other, and start both again                                              |
| `The clocks ... differ`                                   | `timedatectl` on both servers: "System clock synchronized" must say `yes`                                                                   |
| `ROOMS_URL does not lead to the media server`             | The DNS record, the certificate or port 443 TCP of the name: the text says which one                                                        |
| `ROOMS_URL leads to a proxy that does not reach ...`      | The port in the site of the proxy is not `KNOWII_ROOMS_PORT`                                                                                |
| `ROOMS_URL leads to something else` or `to another ...`   | Another site or another instance answers for this name                                                                                      |

**The check is fine, and a person connects without a voice or a picture**: a port is closed. Test the ports from another machine, one by one, while the server listens:

```bash
# On the server
sudo tcpdump -ni any 'udp port 7882 or udp port 443 or tcp port 7881'
# On another machine: each command must show a line on the server
echo test | nc -u -w1 <public address> 7882
echo test | nc -u -w1 <public address> 443
nc -vz -w3 <public address> 7881
```

A port without a line on the server is closed on the way: look at the firewall of your provider. For 7881, the last command must also say that the connection succeeded.

**To read more, raise the log level for a short time:**

```bash
ROOMS_LOG_LEVEL=info docker compose -f compose.media.yaml --profile rooms up -d --wait
docker compose -f compose.media.yaml --profile rooms logs -f livekit
```

This starts the media server again, so do it while no live room is open. **The log then names the rooms, the people by their identifier, and their addresses.** The start command of step 5 goes back to the normal level and deletes that log. The timer below does the same at its next run without an open room.

#### Update it, change it, turn it off

1. **Its version.** `compose.media.yaml` names one tested version. Take `compose.media.yaml` (not the `.env`) again from the commit of a newer release, as in step 3, and start it as in step 5, while no live room is open. `docker compose -f compose.production.yaml exec -T app php artisan rooms:idle` in the folder of the application says if one is. Update the application first, with the `compose.production.yaml` of the same commit: it makes a network that the media project needs, and a newer image alone does not. An update of the application never touches the media server.
2. **By itself.** `knowii-update.sh` can look after the media project too: it starts it again after a change of `compose.media.yaml` or of its `.env`, and before its log is `LOG_DAILY_DAYS` old. It waits while a live room is open, and it goes back to the files of before when the new ones do not start or do not answer the application. When the cause is elsewhere (the certificate, the DNS record, the proxy, or an application that is away), the new files stay: the log says `warning:` with the cause, the exit code is 1, and the next run checks again, so you correct the cause and nothing else. `systemctl status knowii-update@<name>-media.service` shows the last run. It needs a second file of settings and a second timer: [the runbook, "The media services"](documentation/runbooks/deploy-and-roll-back-acceptance.md#the-media-services). Without this timer, run step 5 with `--force-recreate` before the container is `LOG_DAILY_DAYS` days old (["Logs"](#logs)).
3. **The key or the secret.** Change them in both `.env` files, then start the media server (step 5) and the application (step 7) again, while no live room is open.
4. **Turn it off.** Empty the four values in the `.env` of the application and start it again. Stop the timer of the media project if you have one. Then run `docker compose -f compose.media.yaml --profile rooms down` in the media folder, delete the site of the proxy and the DNS record, and close the ports.

### Recordings of live rooms

Optional, and only with [live rooms](#live-rooms). A small program beside the media server, the recorder, stores the people of a live room who said yes ([its page](documentation/architecture/recorder.md)). A second one, the film maker, makes the replay of it when no live room is open ([its page](documentation/architecture/film-maker.md)). **Leave `RECORDER_URL` and `FILMS_URL` empty in this version.** The whole way, from a yes to the replay and out of it again, was not tried on a real server yet, so switch the recorder on with a later version. You can prepare your server with the steps 1, 2, 3 and 5.

1. **Look at the disk.** An hour with ten cameras and a shared screen takes about 3.6 GB for 30 days (`RETENTION_RECORDING_PARTS_DAYS`), also after its film is made: a person can go out of the film as long as these files are there. So ten such hours in a month take 36 GB. `df -h /var/lib/docker` must show 15 GB free or more. The recorder takes at most half a processor and 256 MB of memory, and the film maker one processor and 1 GB. With the media server and the application, a server needs 4 GB of memory at least. An hour of a session takes about 20 to 40 minutes to become a film.
2. **The application first.** `compose.production.yaml` of this version makes the network `<project>_media` and the volumes `<project>_media-work` and `<project>_media-films`, and the media project needs them, with recordings and without. So take the new `compose.production.yaml` and start the application with it before you take the new `compose.media.yaml`: `knowii-update.sh` changes the image, never this file. In the other order, Docker says `network <project>_media declared as external, but could not be found`, and the media server that runs goes on. With `knowii-update.sh`, delete the file `failed` in the state folder of the media project after you repaired the order.
3. **The media project.** Write `MEDIA_SECRET` and `FILMS_SECRET` in `<media folder>/.env`. Each program has its own secret, so run `openssl rand -hex 32` two times. Then start the three services while no live room is open:

   ```bash
   docker compose -f compose.media.yaml --profile rooms --profile recordings --profile films up -d --wait
   ```

   With `knowii-update.sh`, write `KNOWII_COMPOSE_PROFILES=rooms,recordings,films` in the settings of the media project.

4. **The application**, with the later version. Set these in its `.env`, then start it again:

   | Value               | What to write                                                                                  |
   | ------------------- | ---------------------------------------------------------------------------------------------- |
   | `RECORDER_URL`      | `http://recorder:8090`                                                                         |
   | `MEDIA_SECRET`      | The same as in step 3                                                                          |
   | `FILMS_URL`         | `http://films:8091`                                                                            |
   | `FILMS_SECRET`      | The same as in step 3                                                                          |
   | `MEDIA_MIN_FREE_GB` | Optional: a recording that runs ends when the server has less than this free, 1 to 14 GB (`5`) |

   Two numbers protect the disk, because they answer two questions. Under **15 GB** nothing new begins: no film is made or accepted, and the health check warns you. This number is no setting. Under **`MEDIA_MIN_FREE_GB`** a recording that runs ends too. What is between them is for that recording, because a session does not take place again. So the warning always comes before a recording ends.

5. **The firewall of the server.** The media server and the recorder need nothing of the server itself. Refuse the new connections from their network to it. The first command prints the addresses of the network, for example `172.20.0.0/16`, and the two others are for `ufw`:

   ```bash
   docker network inspect --format '{{range .IPAM.Config}}{{.Subnet}} {{end}}' <project>_media
   sudo ufw prepend deny from <addresses>
   sudo ufw status numbered
   ```

   The last one must say `Status: active`, with your rule as the first one. `ufw` keeps it after a restart of the server. When the first command prints two addresses (IPv4 and IPv6), write one rule for each. With another firewall, write the same rule for the incoming connections of the server (`INPUT`). The services go on reaching each other. When you delete the network and make it again, look at its addresses again.

6. **Check it** with `docker compose -f compose.production.yaml exec -T app php artisan app:health --only=media`. `OK   media` says that the recorder and the film maker answer, that they have the same secrets and the same volumes as the application, and that 15 GB are free. Every other line names the cause.
7. **When a replay is not made**, run `docker compose -f compose.media.yaml logs films` in the media folder. A line `failed` or `left out` has the step (`step`), how the program ended (`end`) and its last words (`said`). It names nobody, so you can put it in an issue. `signal: killed` usually means that the memory was full. [The page of the film maker](documentation/architecture/film-maker.md#what-the-log-says) explains the words.

**Never put the volumes `media-work` and `media-films` in a backup.** They hold the voices and the pictures of people for a short time only (`RETENTION_RECORDING_PARTS_DAYS`), and a copy would outlive their deletion. `knowii-backup` and `php artisan backup:run` leave them out by themselves. So after a restore the raw files of the last days are not there. Within some minutes the application sees it: these recordings take no storage any more, and no film can be made of them.

**When a person writes to you** and wants to go out of a replay, for example because they cannot sign in any more, the first command lists the events where they said yes. The others take them out of one event or of all, as "Take me out" does. There is no way back in.

```bash
docker compose -f compose.production.yaml exec app php artisan replays:take-out <email>
docker compose -f compose.production.yaml exec app php artisan replays:take-out <email> --event=<identifier>
docker compose -f compose.production.yaml exec app php artisan replays:take-out <email> --all
```

Somebody without an account can be in a replay through the microphone, the camera or the screen of a member. Ask the people who run the event to take that member out, or to delete the replay. For a person who deleted their account and chose to stay in the replays, only the second is possible.

A recording holds the voices and the pictures of people. Before you set `RECORDER_URL`, read your privacy policy and your terms once more: the templates have the sentences.

**Turn it off:** empty `RECORDER_URL`, `MEDIA_SECRET`, `FILMS_URL` and `FILMS_SECRET` in the `.env` of the application and start it again, then run `docker compose -f compose.media.yaml --profile recordings --profile films rm -sf recorder films` in the media folder.

### Another disk for the files

Optional. A second disk of the same server can take the files of courses and the films of replays (#1943, [ADR 0100](documentation/adr/0100-a-community-has-a-place-for-each-kind-of-file-and-a-move-goes-file-by-file.md)). Images, the database and everything else stay where they are, and no address changes. Read these three facts first:

1. **It is for new communities.** A community that exists keeps its files on the disk of the server. A later version moves a community.
2. **It is a disk of this server**, with a line in `lsblk`. A folder of the disk that you have does not work, and a network folder is not supported.
3. **The films come with the recordings** ([Recordings of live rooms](#recordings-of-live-rooms)), so without them only files of courses arrive there. A community that you make now already has the place of its films.

In the commands, `disk2` is the name of your disk in the instance. You can choose another one: small letters and digits. It never changes after that.

**1. Look at your Compose file.** It needs the lines of this version, and `knowii-update.sh` never changes this file:

```bash
grep -c '/app/storage/places' compose.production.yaml
```

The answer is `2`. With `0`, take the `compose.production.yaml` of the version that you run.

**2. Prepare the disk.** Find it first. Its size says which one it is, and a new disk has nothing under `MOUNTPOINTS`:

```bash
lsblk -o NAME,SIZE,TYPE,FSTYPE,MOUNTPOINTS
```

In these commands it is `/dev/sdb`: write yours. **`mkfs` deletes everything on the disk that you name.**

```bash
sudo mkfs.ext4 /dev/sdb
sudo mkdir -p /srv/knowii-places/disk2
echo "UUID=$(sudo blkid -s UUID -o value /dev/sdb) /srv/knowii-places/disk2 ext4 defaults,nofail,x-systemd.device-timeout=30s,x-systemd.before=docker.service 0 2" | sudo tee -a /etc/fstab
sudo systemctl daemon-reload
sudo mount /srv/knowii-places/disk2
sudo chown 1000:1000 /srv/knowii-places/disk2
findmnt /srv/knowii-places/disk2
```

The last command prints one line with your disk. No line: the disk is not mounted, so do not go on. `mount` says nothing when `/etc/fstab` has the number of another disk: look there for an older line with the same folder. The disk is mounted at the folder `disk2` itself, not at `knowii-places`. `nofail` lets the server start without the disk, `x-systemd.before` lets Docker wait for it, and `1000` is the user of the application in the container.

**3. Tell the instance.** Add these lines to `.env`:

```bash
# The whole path of the folder above the disk
KNOWII_PLACES_DIR=/srv/knowii-places
# Several disks: disk2,disk3, and a line with TYPE for each one
STORAGE_PLACES=disk2
STORAGE_DISK2_TYPE=local
```

Then make the containers again, and check the disk:

```bash
docker compose -f compose.production.yaml config --quiet
docker compose -f compose.production.yaml up -d --wait
docker compose -f compose.production.yaml exec app php artisan storage:check disk2
```

The first command prints nothing when the file is right. The last one writes, reads and deletes a small file and one of 32 MB, and says for example `The place "disk2" is open: 1843 GB, 1741 GB free. It took a file of 32 MB in 0.3 seconds.` Look at the size: it is the one of the new disk, here of 1.8 TB. When something is wrong, it says what, and what to do. Nothing goes to the disk yet.

**4. Send the files of new communities there.** Add these lines to `.env`, and make the containers again:

```bash
STORAGE_COURSE_FILES=disk2
STORAGE_FILMS=disk2
```

```bash
docker compose -f compose.production.yaml up -d --wait
docker compose -f compose.production.yaml exec app php artisan storage:places
```

The list shows `disk2` as `open`, with `new ones (STORAGE_COURSE_FILES), new ones (STORAGE_FILMS)`. The lines under the list about communities that send their files to another place are normal: these are the communities of before. Make a community, add a file to a course in it, and ask for the list again: `disk2` has 1 file.

**5. Restart the server once**, when nobody works, and ask for the list again. `disk2` is still `open`.

**6. The backup.** [`knowii-backup`](#backup) takes this disk with it, and says when it is away. Without Docker, make an archive (below).

**From here, do not go back to a version of Knowii that is older than the one with which you added the disk.** It does not know the disk: people could not open its files, and a delete would leave them there.

#### When the disk is away

The site goes on, and nothing is written into the empty folder. Each added disk holds a small file, `.knowii-place.json`: its mark. Its words are also in the database, so the instance knows when another disk is there, or none. Never delete or copy this file by hand.

| Who                                  | What happens                                                                                              |
| ------------------------------------ | --------------------------------------------------------------------------------------------------------- |
| A person who adds a file to a course | Reads "We cannot store files at the moment. Your text is safe. Try again in a few minutes."               |
| A person who opens a file or a film  | The answer 503, "We cannot open this file at the moment", and never "not found"                           |
| A person who deletes something       | It is gone from the site. Its file goes from the disk by itself when the disk is back                     |
| A person who makes a community       | It works. Its files belong on the disk, so its courses take no file until the disk is back                |
| `app:health`                         | A line `WARN storage` with the reason. It never stops a start or an update. `--only=storage` exits with 1 |
| `storage:compare`, each night        | "Not compared", with exit code 1                                                                          |
| `communities:export`                 | Stops, names the place and says what to do                                                                |

**A disk with an error, or a full one,** refuses new files in the same way. The files on it still open, and on a full disk a delete makes room. A disk with an error can refuse a delete too: the file waits, and it is tried again each hour. The reason is in the log of the application, in a line "A place did not take or give a file".

**Mount the disk again, or take it out.** A container keeps the folders that it saw at its start, and `up` alone does nothing here. So stop the containers first, and start them when the disk is there:

```bash
docker compose -f compose.production.yaml down
sudo mount /srv/knowii-places/disk2
findmnt /srv/knowii-places/disk2
docker compose -f compose.production.yaml up -d --wait
docker compose -f compose.production.yaml exec app php artisan storage:check disk2
```

To take the disk out, `sudo umount /srv/knowii-places/disk2` in place of the second and third command. The site works without it, as in the table. To send new communities to the disk of the server until it is back, empty `STORAGE_COURSE_FILES` and `STORAGE_FILMS`.

**What people deleted while the disk was away** goes by itself when it is back: `storage:settle` looks each minute, and you do nothing. A file that the disk refused can take an hour more. To see the end, run `php artisan storage:settle`: it says `Still to go: 0.`

**When the disk never comes back,** put a new and empty one in its place (the row "A new and empty disk" [below](#the-backup-of-the-disk)). Without an archive, run `storage:check disk2 --take` at the end. The deleted files that waited are done then too. The broken disk still has them: erase it, or destroy it.

**When a disk never gives up a deleted file,** for example because you can only read it now, `app:health` goes on naming the file and has the command that ends this: `php artisan storage:settle --forget='disk2:films/...'`, or `--forget=disk2` for all that this disk refused, and for all that waits when the disk is away. It asks first, and it deletes nothing: people deleted this content, so delete the file by hand, or destroy the disk. A file that the database still names stays in the list: keep it, and do what `app:health` says.

**A new address of the instance (`APP_URL`).** The file on the disk names the address, so that a copy of your instance on another server deletes nothing of the first one. After a change, the disk is only read until you say that it is yours. The list says `only reads`, people open their files, nobody adds one, and deleted files wait:

```bash
docker compose -f compose.production.yaml exec app php artisan storage:check disk2 --take
```

It says first how many of the files of the database are on the disk, and asks.

#### The backup of the disk

With Docker, [`knowii-backup`](#backup) has this disk in each snapshot, and `restore` puts its files back. Without Docker, make an archive: first the dump of the database, then the files. `test` looks for the file of the disk first, so an empty archive never takes the place of a good one:

```bash
test -f /srv/knowii-places/disk2/.knowii-place.json && sudo tar czf knowii-disk2-$(date +%F).tar.gz --exclude=./lost+found -C /srv/knowii-places/disk2 . || echo "No good archive: is disk2 mounted?"
```

The archive has the files of your members: keep it on another machine, and let only you read it (`sudo chmod 600`).

An old archive holds the files that people deleted since. So run a clean-up beside it every day, in the same folder. This one keeps the archives of the last 7 days (`RETENTION_BACKUPS_DAILY`), and deletes nothing while the last day has no good one:

```bash
test -n "$(find . -maxdepth 1 -name 'knowii-disk2-*.tar.gz' -mtime -1 -size +1k)" && find . -maxdepth 1 -name 'knowii-disk2-*.tar.gz' -mtime +6 -delete || echo "Nothing deleted: is there a good archive of today?"
```

`php artisan backup:run` leaves this disk out too. After a restore:

| What came back                          | What to do                                                                                                                                                                                                                                                                                                                                           |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| An older database, and the disk of now  | `storage:places`. When `disk2` is open, nothing. When the database does not know its mark, `storage:check disk2 --take`. `storage:compare` lists the files that people added after the dump: keep them until you are sure that you stay with this database                                                                                           |
| A new and empty disk                    | Stop the containers (`down`). When the old disk is still mounted, `sudo umount /srv/knowii-places/disk2`. Take its line out of `/etc/fstab`, and do step 2 with the new one. When `findmnt` prints its line, unpack the archive with `sudo tar xzpf <archive> -C /srv/knowii-places/disk2`. Then start the containers, and run `storage:check disk2` |
| An archive without `.knowii-place.json` | The same, with `storage:check disk2 --take`                                                                                                                                                                                                                                                                                                          |
| A server with one disk only             | Unpack the archive with its `.knowii-place.json` at `/srv/knowii-places/disk2`. It works, and `app:health` says that the files are on the disk of the server                                                                                                                                                                                         |

Files that people added after the archive are lost: "not found" is the answer for them. The day after, `storage:compare` lists them under "Rows without a file". Ask their owners to add them again.

An archive also brings back files that people deleted after it. The day after, `storage:compare` lists them under "Files without a row at the place disk2": delete them. After an older database, the same list has the files that people added after the dump, so look first.

```bash
sudo rm /srv/knowii-places/disk2/<a path of the list>
```

#### Without Docker

1. Leave out step 1. The folder is `storage/places/disk2` in the folder of the application: mount the disk there, and write this path in `/etc/fstab` and in the commands above, in place of `/srv/knowii-places/disk2`. The option `x-systemd.before=docker.service` goes away. `KNOWII_PLACES_DIR` is for Docker only.
2. The owner is the user of PHP-FPM, for example `sudo chown www-data:www-data storage/places/disk2`.
3. After a change of `.env`: `php artisan config:cache`, then start PHP-FPM and the workers of [step 6](#6-run-the-processes) again.
4. Run the check as the same user: `sudo -u www-data php artisan storage:check disk2`.
5. PHP sees at once that a disk is there again. You stop and start nothing for `mount` and `umount`.
6. With `REPLAYS_SENT_BY=web-server`, nginx sends the films of the disk too: it needs the locations `/_places/` and `@disk_away` of [step 7](#7-configure-nginx). Look if they are in your configuration before you set `STORAGE_FILMS`.

#### Stop using the disk

1. Empty `STORAGE_COURSE_FILES` and `STORAGE_FILMS`, and make the containers again. New communities use the disk of the server.
2. The communities of the disk still add their files there, and this version cannot move them. Keep the disk and the other settings while `storage:places` shows files or communities at `disk2`.
3. When nothing names it, the list says so. A deleted file that still waits counts there, so what people deleted is gone too. The day after, run `storage:compare`: a file that it lists under "Files without a row at the place disk2" is of an upload that broke off. Delete it. Then take its name out of `STORAGE_PLACES`, stop the containers, `sudo umount /srv/knowii-places/disk2`, take its line out of `/etc/fstab`, and start the containers.

### Run an Artisan command

```bash
docker compose -f compose.production.yaml exec app php artisan about
docker compose -f compose.production.yaml exec app php artisan uploads:build-sizes
docker compose -f compose.production.yaml exec app php artisan uploads:measure
docker compose -f compose.production.yaml exec app php artisan communities:export <community-slug>
docker compose -f compose.production.yaml exec app php artisan plans:show
docker compose -f compose.production.yaml exec app php artisan storage:places
```

The export commands write their archive to `storage/app/exports`, in the `storage` volume. Only the user of the application can read it. Copy it to your folder with the path that the command prints:

```bash
docker compose -f compose.production.yaml cp app:/app/storage/app/exports/<archive> .
```

Without Docker, run the export commands as the user of PHP-FPM, for example `sudo -u www-data php artisan communities:export <community-slug>`, and copy the archive with `sudo cp`. They refuse root. The disk of `storage/app` needs file locks (`flock`): a local disk of Linux has them, some network disks do not.

### Backup

`deploy/server/knowii-backup.sh` makes one encrypted snapshot of your instance each night, away from your server, and puts it back when you need it. It uses [restic](https://restic.net) in a container, and nothing of the application: it works while the application is broken. It needs Docker with Compose, `flock` and `curl`.

**What is in a snapshot:** the database, the files of the members with the finished films, the legal texts, [the other disks](#another-disk-for-the-files), your `.env`, your Compose file and the name of the image. **What is never in one:** the exports, the raw files of the [recordings](#recordings-of-live-rooms) (`media-work`), the films that are not ready yet (`media-films`), the caches and the open sessions. After a restore everybody signs in again. Other files that you added to the folder of the project are not in it: keep a copy of them.

#### Set it up

1. **A place for the snapshots,** away from this server: a storage that speaks S3 (Cloudflare R2, for example), or the folder of a NAS or of another disk. For S3, make an empty and private bucket, and a key that reads and writes this bucket only. When the storage is of another company, your privacy policy and your list of services name it.
2. **The script and its settings.** `<commit>` is the commit of the image that you run (`docker inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' <image>`), and `<name>` is a short name of your instance, for example `production`. The snapshots carry this name, so keep it:

   ```bash
   base=https://raw.githubusercontent.com/knowii-oss/knowii/<commit>/deploy/server
   curl -fsSL -o /tmp/knowii-backup "$base/knowii-backup.sh"
   install -m 0755 /tmp/knowii-backup /usr/local/bin/knowii-backup
   for unit in knowii-backup@.service knowii-backup@.timer knowii-backup-test@.service knowii-backup-test@.timer; do
     curl -fsSL -o "/etc/systemd/system/$unit" "$base/$unit"
   done
   install -d -m 0700 /etc/knowii-backup
   curl -fsSL -o /etc/knowii-backup/<name>.env "$base/knowii-backup.env.example"
   chmod 600 /etc/knowii-backup/<name>.env
   ```

3. **Fill in `/etc/knowii-backup/<name>.env`.** Make `RESTIC_PASSWORD` with `openssl rand -hex 32`.
4. **Copy the whole file to your password manager now,** with its name and path, and your `.env` too. **Whoever loses `RESTIC_PASSWORD` loses every snapshot: nobody can open one without it.** The server burns down with its own copy.
5. **Make the repository and the first snapshot, then start the timers:**

   ```bash
   knowii-backup init <name>
   knowii-backup run <name>
   knowii-backup list <name>
   knowii-backup test-restore <name>
   systemctl daemon-reload
   systemctl enable --now knowii-backup@<name>.timer knowii-backup-test@<name>.timer
   ```

6. **A snapshot before each update.** With ["Update by itself"](#update-by-itself-optional), first install `knowii-update.sh` and `knowii-update@.service` again from the same commit, and run `systemctl daemon-reload`: an older script does not know this setting. Then set `KNOWII_BACKUP=<name>` in `/etc/knowii-update/<name>.env`. An update does not begin when its snapshot fails, and the next try is an hour later. When you update by hand, run `knowii-backup run --before-update <name>` first.
7. **A second copy** that your server cannot delete: [below](#a-second-copy-on-another-computer).

#### Archives that you made by hand before

`knowii-backup` neither reads nor deletes the files of the commands that this guide had before: `knowii-db-*.sql.gz`, `knowii-storage-*.tar.gz` and `knowii-disk*-*.tar.gz`. They hold the data that people deleted since. So take these commands out of your cron, and delete the files after the first good `test-restore`, on each computer that has a copy. This command shows and deletes them in the folder where you stand:

```bash
find . -maxdepth 1 \( -name 'knowii-db-*.sql.gz' -o -name 'knowii-storage-*.tar.gz' -o -name 'knowii-disk*-*.tar.gz' \) -print -delete
```

You can wait until the snapshots go back as far as they do. Never keep one for longer than `RETENTION_BACKUPS_*` say: your privacy policy names these periods. The guide of the version that made them has the commands to restore one.

#### Who tells you when it fails

1. `php artisan app:health` has the line `backups`: the last run failed, the newest snapshot is older than 26 hours, the last test of the restore failed, or the check of the storage did not pass. Each of these stays until the same work passes. With `MAIL_ALERT_TO`, the application sends this line to you each morning (`backups:watch`).
2. A server that is off sends nothing. So set `BACKUP_PING_URL` to a service that waits for a sign of life, and tells you when none came for 26 hours. Many have a free plan, and some you can run yourself on another computer. The script calls the address after each whole snapshot, and the address with `/fail` at its end after a run that failed. The service sees the IP address of your server and the time, nothing else.
3. Without such a service, let a second computer run `knowii-backup list <name>` each day: it needs the script, the file of settings and Docker. Its exit code is 1 when the newest snapshot is older than 26 hours.
4. `journalctl -u "knowii-backup*"` has the reason. For a snapshot before an update, it is in `journalctl -u knowii-update@<name>`.

| What happened                                      | What the script does                                                                                                                                                                                                                                                                                                                              |
| -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The storage is away, or the key ended              | The run fails after 2 minutes, or after about 40 minutes when the storage goes away in the middle. The timer tries twice more, half an hour later each time                                                                                                                                                                                       |
| The server was off at night                        | The run comes after the start                                                                                                                                                                                                                                                                                                                     |
| The run was stopped in the middle                  | No half snapshot. The next run cleans up and begins again, and it does not send again what is there. When you stop a run of your own by force (`kill -9`), `knowii-backup clean <name>` deletes the dump that it left. The timers do this by themselves. After a stop during the clean-up it can say for 30 minutes that the repository is locked |
| A setting is missing or wrong                      | The run stops before its work. It still tells `app:health` and `BACKUP_PING_URL`, as long as it can read them                                                                                                                                                                                                                                     |
| The disk of the server is full                     | The run fails before it writes: the dump needs twice the size of the database and 1 GB in `/var/lib/knowii-backup`                                                                                                                                                                                                                                |
| Another disk is not mounted                        | The snapshot has the rest and the tag `partial`, and the run fails with the name of the disk. An update waits too. The last whole snapshots stay, and a restore takes the files of this disk from the newest one of them                                                                                                                          |
| The clock of the server was wrong                  | A snapshot with a time that is still to come never counts as the newest one. After a pause of more than 32 days, the old snapshots stay for one night more                                                                                                                                                                                        |
| A person deletes a file while the snapshot is made | The database of the snapshot can name a file that is not in it. After a restore this file is "not found", and `storage:compare` counts it                                                                                                                                                                                                         |

#### How long a snapshot stays

The script keeps the numbers of `RETENTION_BACKUPS_DAILY`, `RETENTION_BACKUPS_WEEKLY` and `RETENTION_BACKUPS_MONTHLY` of your `.env`, the ones that your privacy policy shows, and no snapshot that is older than the longest of them. Of each day, only the newest snapshot stays. What people deleted is gone from the snapshots after the longest period, also while a disk is away. Only when no new snapshot can be made at all, nothing is deleted: repair that soon. Each Sunday it reads one part of 52 of the stored data again, so a year checks all of it. A part that did not pass is read again the next night.

**When the check does not pass two nights in a row,** a part of the stored data is damaged. Make a new repository: write a new and empty place in `RESTIC_REPOSITORY`, copy the file to your password manager again, and run `knowii-backup init <name>` and `knowii-backup run <name>`. Delete the old one after the longest of the periods above.

#### A second copy on another computer

**The key of your server can delete every snapshot, and so can everybody who gets into your server.** A second computer that fetches a copy once a week protects you from that. It costs nothing, and your server does not know it.

1. At the storage, make a second key for the same bucket that only reads (Cloudflare R2: "Object Read only").
2. On the second computer, install [restic](https://restic.net) 0.14 or newer. Write `/etc/knowii-copy.env` (owner root, `chmod 600`), with a folder on its disk for the copy. Both passwords are the `RESTIC_PASSWORD` of your server:

   ```bash
   RESTIC_FROM_REPOSITORY=<RESTIC_REPOSITORY of your server>
   RESTIC_FROM_PASSWORD=<RESTIC_PASSWORD of your server>
   RESTIC_REPOSITORY=/srv/knowii-copy
   RESTIC_PASSWORD=<RESTIC_PASSWORD of your server>
   AWS_ACCESS_KEY_ID=<the key that only reads>
   AWS_SECRET_ACCESS_KEY=<its secret>
   ```

3. Once, as root: `set -a; . /etc/knowii-copy.env; set +a; restic init --copy-chunker-params`.
4. Each week, at an hour without another backup. This is the file `/etc/cron.d/knowii-copy`, in one line. `7d`, `28d` and `12m` are the days, the weeks (times 7) and the months of `RETENTION_BACKUPS_*`. When `command -v restic` is not in `/usr/bin`, write its whole path:

   ```bash
   0 12 * * 1 root set -a; . /etc/knowii-copy.env; set +a; restic copy --no-lock --host <name> --tag knowii; restic forget --host <name> --tag knowii --group-by '' --keep-within-daily 7d --keep-within-weekly 28d --keep-within-monthly 12m --prune --max-unused 0
   ```

5. Once a month, look at the date of the newest one: `restic snapshots --latest 1`, with the settings of step 3.

When somebody was in your server, delete this line of cron first, before you repair anything. To restore from the copy, bring its folder to the server, and write its path in `RESTIC_REPOSITORY` of `/etc/knowii-backup/<name>.env`. When you stop with the copy, delete its folder.

#### Restore

One command, on the same server or on a new one:

```bash
knowii-backup restore <name>
```

**On a new server,** first install Docker with Compose. Then install the script and your file of settings, with the same `<name>` as before. When you do not know the commit, `main` is good: a newer script reads the older snapshots.

```bash
curl -fsSL -o /tmp/knowii-backup https://raw.githubusercontent.com/knowii-oss/knowii/main/deploy/server/knowii-backup.sh
install -m 0755 /tmp/knowii-backup /usr/local/bin/knowii-backup
install -d -m 0700 /etc/knowii-backup
install -m 0600 /dev/null /etc/knowii-backup/<name>.env
nano /etc/knowii-backup/<name>.env
```

The last command opens the empty file: paste the one of your password manager. The snapshot has the rest, your `.env` and the Compose file too. The script makes the folder of `KNOWII_DIR`.

**When the old server still runs, or can come back,** stop its timers first (`systemctl disable --now knowii-backup@<name>.timer knowii-backup-test@<name>.timer`), or make a new key for the storage and delete the old one. Two servers with one name mix their snapshots, and the next restore could take the wrong ones.

With [another disk](#another-disk-for-the-files), mount it first. When a server updates itself, stop that first (`systemctl stop knowii-update@<name>.timer`): it would put the newest version back. Start it again when you are sure of the version that runs. A restore of many files takes long: start it in `tmux` or `screen`, so that it goes on when your connection ends.

1. The command shows the newest snapshot and asks for the name of the instance before it changes anything. For an older one, `knowii-backup list <name>` has the IDs: `knowii-backup restore <name> <id>`.
2. The database of now gets another name. A file that is not in the snapshot stays. A file that changed since, a legal text for example, gets the content of the snapshot. When the command stops half-way, run it again: it goes on with the same snapshot, and until then no backup and no update runs. It starts the exact image of the snapshot, and says which line of `.env` keeps it. An image that you built yourself is not in a snapshot: build it again first, and run `KNOWII_IMAGE=<image> knowii-backup restore <name>`.
3. It compares the number of rows of each table with the snapshot before the application starts. Then it runs `app:health`, tries the sign-in page, and counts the files that are missing.
4. Then sign in yourself, and open a page with an image. When all is well, delete the database of before with the command that it shows: it holds the data of your members.
5. An `.env` that is there stays. Its `APP_KEY`, or one of its `APP_PREVIOUS_KEYS`, must be the one of the snapshot, else the command stops. So when you change `APP_KEY`, keep the old one in `APP_PREVIOUS_KEYS` for as long as you keep a snapshot of before. **Without the `APP_KEY` of before,** people with two-factor authentication cannot sign in with their code, the invite links cannot be read, and each link in an email that was sent ends.
6. It ends the questions to a new owner that were open that day: the owner can ask again. And it deletes the emails that waited in the queue `mail` or were planned at the moment of the snapshot, and says how many: they went out since, and the notifications themselves stay in the application. The other queues go on.
7. **On a new server, the backups do not run yet.** Point the name of your site at this server, and set up [the proxy](#the-proxy). Install the four units as in step 2 of ["Set it up"](#set-it-up), start both timers as in step 5, and run `knowii-backup run <name>`.
8. With [another disk](#another-disk-for-the-files), look at the table ["After a restore"](#the-backup-of-the-disk). The proxy, its certificate and the `.env` of the media server are not in a snapshot.
9. **Delete the accounts again that people deleted after the snapshot:** see below.

**Never use `docker compose down -v`:** it deletes the volumes of the database and of the files.

#### Accounts that people deleted after the snapshot

They are back after a restore, with their communities and their posts. Delete them again on the same day, before you delete the database of before.

1. **Find them.** `<database of before>` is the name that `restore` shows. The list has the identifier of each account that is in the database of now and not in that one, so it is short or empty:

   ```bash
   accounts() { docker compose -f compose.production.yaml exec -T postgres sh -c "psql -X -At -U \"\$POSTGRES_USER\" -d '$1' -c 'SELECT cuid FROM users'"; }
   before="$(accounts '<database of before>')" && now="$(accounts '<database of now>')" && grep -vxF "$before" <<<"$now"
   ```

   On a new server there is no database of before. When the old server or a copy of its log is left, each deletion is a line `User deleted` with the identifier. Without both, tell your members the day of the snapshot, and ask them to delete such an account again.

2. **Delete each one:**

   ```bash
   docker compose -f compose.production.yaml exec app php artisan tinker --execute='app(App\Contracts\Users\DeletesAccounts::class)->delete(App\Models\User::where("cuid", "<identifier>")->firstOrFail(), ["communities" => []]);'
   ```

   When the answer is "You own another community now", look for the communities of this account in the database of before. The ones that are gone there go with the account: write their identifiers (`cuid`) between `[` and `]`, each in quotes. One that is still there has a new owner since: make that person its owner again before you delete the account (`communities.owner_id`, and without a row in `community_members`).

3. When the log also has the line `Content of the user deleted` with this identifier, the person deleted their posts in the communities of others too: add `, "delete_content" => true` after the list.

Everything else that people deleted after the snapshot is back too. So tell your members the day of the snapshot.

#### Test it each quarter

`knowii-backup test-restore <name>` restores the newest snapshot in a project of its own (`<name>-restore-test`: give no instance this name), compares every row, runs the migrations and counts the missing files, and removes the project. Your instance runs on. The timer does it at the start of each quarter, and a failure tells you as a failed backup does. It needs free space for the whole snapshot: with too little, run it on another computer. It refuses a Compose file that could reach your instance: a volume, a network or a container with a fixed name, a volume that is a folder of the server, or a folder of the server without `:ro`.

Do it once by hand too, on another computer, with the file of your password manager and not with the one of the server: this alone shows that you can restore when the server is gone. Do it when you set up the backups, and after each new major version of PostgreSQL.

**How long it takes.** Measured on 2026-12-31 on a busy computer, with the storage on the same computer. So your line to the storage is not in these numbers: 20 GB need about 30 minutes at 100 Mbit/s, for the first run and for a restore. Each later night sends only what is new. Images and films do not get smaller, so the storage holds about as much as your files.

| Snapshot                                | First run  | A night with nothing new | A night with 1% new files | Before an update | Restore    |
| --------------------------------------- | ---------- | ------------------------ | ------------------------- | ---------------- | ---------- |
| 1.9 GB: 2,650 files, and 2 million rows | 85 seconds | 14 seconds               | 16 seconds                | 13 seconds       | 73 seconds |
| 21 GB: 11,600 files, and the same rows  | 43 minutes | 32 seconds               | 76 seconds                | 33 seconds       | 23 minutes |

#### What stays deleted after a restore

An older database brings back what people deleted since. For some of it Knowii keeps a list outside the database, in `storage/app/removals`: one small file for each, with identifiers, times and choices, and no name or address. It has the accounts that were deleted, the replays that were deleted while their event stayed, the people who went out of a replay, and the answers to people who did not agree to be in one. Each start of the image does the ones again that came back, before the first page answers, in the same way as on that day. A new account with the same address stays.

1. **It needs your newest list,** and not the one of the day of the database. On the same server it is there. On a new server, take the folder out of your newest archive, as above. A person who deleted their account or went out of a replay after that archive is not in the list: tell your members the day of it, and ask them to do it again. The list begins with the version that brought it, and an older image does nothing with it. So start the newest image after a restore. **Take the list of this instance only:** a copy of your instance, for example for tests, has the same identifiers, so its list would delete here what somebody deleted there.
2. **Without Docker:** unpack `storage/app/removals` of your newest archive. Then run these as the user of PHP-FPM, before you start nginx: `php artisan migrate --force`, `php artisan removals:apply`. To look first: `php artisan removals:apply --dry-run` shows what would be deleted or taken out again, and changes nothing.
3. **Look at it** with `docker compose -f compose.production.yaml exec app php artisan app:health --only=removals`. `OK` says that nothing is left. Else the line says what is left and what you do. When a line that is not done takes a person or a replay out, the replay is offline, and nobody can publish it before the line is done.
4. **A community without an owner.** When a deleted account owns a community again that it did not own on its last day, the list cannot say who got it, or whether it was deleted. The account goes, and the community waits for you with the owner "Deleted member", who cannot sign in. The line `removals` has its identifier. Give it to its owner, who is a member of it:

   ```bash
   docker compose -f compose.production.yaml exec app php artisan tinker --execute='$c = App\Models\Community::where("cuid", "<identifier>")->firstOrFail(); $u = App\Models\User::where("email", "<address>")->firstOrFail(); $c->users()->detach($u); $c->update(["owner_id" => $u->id]);'
   ```

   Or delete it, with everything in it:

   ```bash
   docker compose -f compose.production.yaml exec app php artisan tinker --execute='$c = App\Models\Community::where("cuid", "<identifier>")->firstOrFail(); app(App\Contracts\Communities\DeletesCommunities::class)->delete($c->owner, $c);'
   ```

   "Deleted member" goes at the next start, or with `php artisan removals:apply`.

5. **A replay that was made again without a person** is the one of before after a restore. It can be made again only when the raw files of the recording are still there. No backup has them, and they go after 30 days. Without them the replay goes offline, and it is deleted 7 days after the day when the person went out. When that day is over, the start deletes it at once.
6. **Something must come back,** for example because somebody deleted an account by mistake, and you restore for this reason. The start would delete it again, with its communities. So do this before the restore: find the file of this account, and put an empty file with the ending `.keep` beside it. On a new server, restore once, do this, and restore again.

   ```bash
   docker compose -f compose.production.yaml exec app sh -c 'cd storage/app/removals && ls -lt && grep -l "<identifier of the account, or of one of its communities>" *.json'
   docker compose -f compose.production.yaml exec app touch storage/app/removals/account-<identifier>.keep
   ```

7. **The start stops with "the site must not open".** The application cannot read the list, so it does not know what has to stay offline. This happens when somebody copied the files as root. Give them to the user of the application, then start again:

   ```bash
   docker run --rm -v <project>_storage:/data alpine sh -c 'chown -R "$(stat -c %u:%g /data)" /data/removals'
   docker compose -f compose.production.yaml up -d --wait
   ```

   Without Docker: `sudo chown -R www-data:www-data storage/app/removals`. When the files are right and the message stays, the log of the start has the reason.

8. **A file of the list that cannot be read** holds nothing back, and `app:health` has its name. The name says what it is about: for `account-<identifier>.json`, delete this account again when it is there, and the application writes the file again. When it is not there, delete the file.

   ```bash
   docker compose -f compose.production.yaml exec app php artisan tinker --execute='app(App\Contracts\Users\DeletesAccounts::class)->delete(App\Models\User::where("cuid", "<identifier>")->firstOrFail(), ["replays" => "take_out"]);'
   ```

9. Everything else that people deleted after the backup is back: a post, a message, an event, a community. So tell your members the day of the backup.

The files of the list go when no backup can hold what they are about (`RETENTION_BACKUPS_MONTHLY`, 12 months).

### What the image changes compared to the host-based guide

1. The environment lives in the container, not in a `.env` file inside the image. The caches (`config`, `route`, `view`, `event`) are built at every start.
2. The `VITE_*` values are not read: the container takes the Reverb settings and the app name of the browser build from `REVERB_*` and `APP_NAME` at start.
3. PHP uses FrankenPHP in classic mode. The upload limits are in `docker/production/php.ini` (50 MB by default, like `COURSE_MATERIALS_MAX_MB`): raise them together with that value.
4. Logs go to stderr: `docker compose -f compose.production.yaml logs -f app`. Their size and their age: see ["Logs"](#logs).

## Laravel Forge (optional)

If you use [Laravel Forge](https://forge.laravel.com/) to manage your server, use this deployment script:

```bash
cd <path to knowii>

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci
npm run build

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock

if [ -f artisan ]; then
    $FORGE_PHP artisan config:clear
    $FORGE_PHP artisan migrate --force
    $FORGE_PHP artisan optimize
    $FORGE_PHP artisan plans:settle
    $FORGE_PHP artisan removals:apply
    $FORGE_PHP artisan queue:restart
    $FORGE_PHP artisan reverb:restart
fi
```

If you enable Laravel Reverb through Forge with a Cloudflare Origin certificate, Forge can create an nginx configuration for the WebSocket sub-domain that listens on port 80 instead of 443. In that case, edit `/etc/nginx/forge-conf/<YOUR_DOMAIN>/after/reverb.conf`: make it listen on 443 with the certificate of your main site (the file paths are in the main nginx configuration of the site), and proxy to `http://localhost:4201` as in step 7. Reference: [How to make Laravel Reverb work on Laravel Forge](https://tonymasek.com/articles/how-to-make-laravel-reverb-work-on-laravel-forge).
