# Running GasFlow on a server

For whoever looks after the server. Everything runs in Docker from
`compose.prod.yaml`; `make` has a command for each task.

## What you need

- A Linux server with Docker Engine, Compose v2, `git` and `make`; ports 80 and
  443 open. 4 GB of memory is enough to start: idle services
  use under 1 GB, the build of the frontend more.
- A domain whose DNS points to the server. The HTTPS certificate is then
  fetched and renewed by itself.
- An SMTP account for email.
- An S3-compatible bucket at another company or place, for the copy of the
  backups. Create the bucket first, with a key that may read, write and delete.
- The owner's own signing key, made once and never on the server:
  `make license-keygen a="--id=k2027"`, then commit the public key it adds to
  `resources/licensing/public-keys.json`. A server does not trust the
  development key (`kdev-...`): without an own key no license works.
- A license file for the server's domain, signed with that key
  (`make license a="--key-id=k2027 --edition=hosted_saas --domain=gas.example.com --days=365 --output=..."`).

## First start

```bash
git clone <repository> gasflow && cd gasflow
make prod-env d=gas.example.com   # .env with random passwords
nano .env                         # MAIL_*, BACKUP_OFFSITE, BACKUP_S3_KEY, BACKUP_S3_SECRET
make prod-up                      # build, migrate, start
make prod-license f=license.json
make prod-admin e=you@example.com n="Your name"   # needs MAIL_*: the link to choose a password comes by email
make prod-artisan a="audit:geoip-update"          # places of IP addresses; then monthly by itself
```

`BACKUP_OFFSITE` looks like `s3:https://<endpoint>/<bucket>`.

**Write down `BACKUP_PASSPHRASE`, `BACKUP_OFFSITE`, `BACKUP_S3_KEY` and
`BACKUP_S3_SECRET` from `.env` in a password manager.** With the server gone they
are all that is needed to get everything back, and without the passphrase no
backup opens.

## A new version

```bash
git pull && make prod-up
```

It builds first, backs up, and only then stops the app to migrate. People see
"offline" for about half a minute. When the backup fails, also when the place
elsewhere cannot be reached, nothing is stopped or changed.

The license ends one day: the platform's first page warns a month ahead. Sign a
new one and install it on the page **License** (platform administrator), or with
`make prod-license f=license.json`. Once it has ended, and after the days of
grace, GasFlow only shows and changes nothing.

## Backups

Every night at 02:30 (Bangladesh time): the database, the uploaded photos, the
license and `.env`, encrypted, in `BACKUP_DIR` on the server and copied to
`BACKUP_OFFSITE`. Both keep 30 days (`BACKUP_KEEP_DAYS`). Every Sunday at 04:00
the latest is restored into a database of its own, looked at, and dropped.
What is in Redis (sign-ins, waiting jobs) is not in a backup.

```bash
make prod-ps                  # "backup" is unhealthy when the last good one is over 26 hours old
make prod-logs s=backup       # what happened at night
make backup                   # one now
make backup-list from=offsite
make backup-check             # prove that the latest can be restored
```

Nobody is told when a backup fails: look at `make prod-ps` every week.

## Putting a backup back

```bash
make prod-restore                            # the latest on this server
make prod-restore from=offsite id=354bd8c8   # another one, from make backup-list
```

The app stops, and everybody signs in again afterwards. What was written after
the backup is not in it: the data as it was stays in a database
`gasflow_before_<time>`. Drop it once nobody misses anything:

```bash
docker compose -f compose.prod.yaml exec postgres psql -U postgres -c 'DROP DATABASE gasflow_before_20270102_174525'
```

## The server is lost

On a new one, with the four values from the password manager:

```bash
git clone <repository> gasflow && cd gasflow
make prod-env d=gas.example.com
nano .env                             # the four BACKUP_* values
make prod-restore-env from=offsite    # the .env of the old server
make prod-restore from=offsite
```

Then point the domain to the new server.

## Secrets

Only `postgres`, `migrate` and `backup` get the passwords of the database owner;
the app, its workers and the web server do not. `.env` is readable by its owner
only. Never change `APP_KEY`: two-factor secrets and gateway passwords open only
with it.
