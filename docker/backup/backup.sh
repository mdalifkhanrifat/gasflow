#!/bin/sh
# Backup of a GasFlow installation (Phase 11E): the database, the uploaded files,
# the license and .env, encrypted with BACKUP_PASSPHRASE by restic.
#
#   backup schedule                          every night, and a check every Sunday
#   backup run                               one now: on this server, then elsewhere
#   backup first                             one now if there is none yet
#   backup check                             restore the latest beside the live data, look, drop it
#   backup list [local|offsite]
#   backup restore [local|offsite] [id]      put a backup back (make prod-restore stops the app first)
#   backup env [local|offsite] [id]          print the .env of a backup, for a new server
set -eu
umask 077

LOCAL=/backups/restic
OFFSITE=${BACKUP_OFFSITE:-}
KEEP=${BACKUP_KEEP_DAYS:-30}d
FILES=/source/storage
export RESTIC_PASSWORD="${BACKUP_PASSPHRASE:?set BACKUP_PASSPHRASE in .env}"
export RESTIC_FROM_PASSWORD="$RESTIC_PASSWORD"
export RESTIC_CACHE_DIR=/tmp/restic-cache
export PGOPTIONS='-c client_min_messages=warning'

say() { echo "backup: $*" >&2; }
fail() { say "FAILED: $*"; exit 1; }

repository() {
    case "${1:-local}" in
        local) echo "$LOCAL" ;;
        offsite) echo "${OFFSITE:?BACKUP_OFFSITE is not set in .env}" ;;
        *) fail "choose local or offsite, not $1" ;;
    esac
}

sql() { psql -v ON_ERROR_STOP=1 -qAt "$@"; }

keep() {
    restic -r "$1" forget --quiet --host gasflow --group-by host --keep-within "$KEEP" --prune
    restic -r "$1" check --quiet
}

run() {
    if [ "$(sql -c "SELECT to_regclass('migrations') IS NULL")" = t ]; then
        say "nothing to back up yet: the database is new"
        return
    fi
    rm -rf /work && mkdir /work
    trap 'rm -rf /work' EXIT
    # Not compressed here: restic does it, and then keeps only what changed.
    pg_dump -Fc --compress=0 -f /work/database.dump
    cp /source/env /work/env

    [ -f "$LOCAL/config" ] || restic -r "$LOCAL" init --quiet
    # Only this script writes there, one at a time, so a lock is of a run that was killed.
    restic -r "$LOCAL" unlock --remove-all --quiet
    restic -r "$LOCAL" backup --quiet --host gasflow --exclude "$FILES/geoip" /work "$FILES"
    keep "$LOCAL"
    say "saved on this server"

    if [ -n "$OFFSITE" ]; then
        # restic itself tries for a quarter of an hour; 10 means: reached, no backups there yet.
        code=0
        timeout 60 restic -r "$OFFSITE" cat config >/dev/null 2>/tmp/offsite || code=$?
        case $code in
            0) ;;
            10) restic -r "$OFFSITE" init --quiet --from-repo "$LOCAL" --copy-chunker-params ;;
            *) fail "cannot reach BACKUP_OFFSITE: $(grep . /tmp/offsite | tail -n 3 | tr '\n' ' ')" ;;
        esac
        restic -r "$OFFSITE" unlock --remove-all --quiet
        restic -r "$OFFSITE" copy --quiet --from-repo "$LOCAL" --host gasflow
        keep "$OFFSITE"
        say "copied elsewhere"
    else
        say "WARNING: no copy elsewhere, BACKUP_OFFSITE is not set; a lost server loses the backups too"
    fi
    date > /backups/last-success
}

# At the end of a first start; afterwards the night has its turn.
first() { [ -f /backups/last-success ] || run; }

# A database from the dump, as docker/postgres/init makes one. All or nothing.
load() {
    sql -d postgres -v db="$1" <<'SQL'
DROP DATABASE IF EXISTS :"db" WITH (FORCE);
CREATE DATABASE :"db" OWNER gasflow_owner ENCODING 'UTF8' TEMPLATE template0;
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE :"db" TO gasflow_app, gasflow_maintenance;
ALTER DATABASE :"db" SET timezone TO 'UTC';
SQL
    pg_restore --exit-on-error -d "$1" /restore/work/database.dump
}

look() {
    sql -d "$1" -c "SELECT format('%s buildings, %s customers, %s bills, %s payments; last change %s',
        (SELECT count(*) FROM buildings), (SELECT count(*) FROM customers), (SELECT count(*) FROM invoices),
        (SELECT count(*) FROM payments), (SELECT max(changed_at) FROM data_change_logs))" >&2
    [ "$(sql -d "$1" -c 'SELECT COALESCE(sum(debit) = sum(credit), true) FROM financial_journal_lines')" = t ] \
        || fail "the ledger in the backup is not balanced"
}

fetch() {
    rm -rf /restore
    trap 'rm -rf /restore' EXIT
    restic -r "$1" restore "$2" --quiet --host gasflow --target /restore
}

check() {
    fetch "$(repository "${OFFSITE:+offsite}")" latest
    load gasflow_backup_check
    look gasflow_backup_check
    sql -d postgres -c 'DROP DATABASE gasflow_backup_check'
    date > /backups/last-check
    say "the latest backup can be restored"
}

restore() {
    fetch "$(repository "${1:-local}")" "${2:-latest}"
    # Two-factor secrets and gateway passwords open only with the key they were written with.
    [ "$(grep '^APP_KEY=' /restore/work/env)" = "$(grep '^APP_KEY=' /source/env)" ] \
        || fail "APP_KEY in .env is not the one of this backup; take its .env first (make prod-restore-env)"
    load "${PGDATABASE}_restoring"
    look "${PGDATABASE}_restoring"
    # The data there was stays beside it under its time, until somebody drops it.
    old="${PGDATABASE}_before_$(date +%Y%m%d_%H%M%S)"
    sql -d postgres -v db="$PGDATABASE" -v new="${PGDATABASE}_restoring" -v old="$old" <<'SQL'
SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :'db' \g /dev/null
BEGIN;
ALTER DATABASE :"db" RENAME TO :"old";
ALTER DATABASE :"new" RENAME TO :"db";
COMMIT;
SQL
    cp -a "/restore$FILES/." "$FILES/"
    chown -R 82:82 "$FILES" # www-data of the app image
    say "restored; the data before is in the database $old"
}

case "${1:-}" in
    schedule)
        {
            echo "30 2 * * * backup run >/proc/1/fd/1 2>&1"
            echo "0 4 * * 0 backup check >/proc/1/fd/1 2>&1"
        } > /etc/crontabs/root
        exec crond -f -l 8
        ;;
    run | first | check | restore)
        command=$1; shift
        exec 9>/backups/.lock
        # One at a time: a restore waits for the nightly backup.
        flock -n 9 || { say "waiting for another backup or restore to end"; flock 9; }
        "$command" "$@"
        ;;
    list) restic -r "$(repository "${2:-local}")" snapshots --host gasflow --compact ;;
    env) restic -r "$(repository "${2:-local}")" dump --quiet --host gasflow "${3:-latest}" /work/env ;;
    *) sed -n '2,11s/^# \{0,1\}//p' "$0"; exit 1 ;;
esac
