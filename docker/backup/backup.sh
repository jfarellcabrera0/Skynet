#!/usr/bin/env bash
# Nightly backups for the life log (memory is append-only, so a dead disk is
# the only way to lose it): a consistent MySQL dump, and Skynet's vault with
# its local git history. Written to /backups (BACKUP_DIR on the host; point it
# at another disk). Dailies older than BACKUP_KEEP_DAYS are rotated out; the
# one from the 1st of each month is kept for good.
#
#   backup.sh          run every night at BACKUP_HOUR (container TZ)
#   backup.sh --now    run once and exit
set -euo pipefail

OUT=/backups
HOUR="${BACKUP_HOUR:-4}"
KEEP="${BACKUP_KEEP_DAYS:-30}"

run() {
    local stamp db vault
    stamp="$(date +%F)"
    db="$OUT/skynet-db-$stamp.sql.gz"
    vault="$OUT/skynet-vault-$stamp.tar.gz"

    echo "[$(date -Is)] dumping database"
    mysqldump -h "${DB_HOST:-mysql}" -u root -p"$MYSQL_ROOT_PASSWORD" \
        --single-transaction --routines --triggers --events --set-gtid-purged=OFF \
        "${DB_DATABASE:-skynet}" | gzip > "$db.tmp"
    mv "$db.tmp" "$db"

    if [ -d /vault ] && [ -n "$(ls -A /vault 2>/dev/null)" ]; then
        echo "[$(date -Is)] archiving Skynet's vault"
        tar -czf "$vault.tmp" -C /vault .
        mv "$vault.tmp" "$vault"
    fi

    # Rotate dailies, keeping the 1st of every month.
    find "$OUT" -maxdepth 1 -type f -name 'skynet-*-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].*' \
        ! -name 'skynet-*-01.*' -mtime +"$KEEP" -print -delete

    echo "[$(date -Is)] done: $(ls -1 "$OUT" | wc -l) files in $OUT"
}

if [ "${1:-}" = "--now" ]; then
    run
    exit 0
fi

while true; do
    now="$(date +%s)"
    next="$(date -d "today ${HOUR}:00" +%s)"
    if [ "$next" -le "$now" ]; then
        next="$(date -d "tomorrow ${HOUR}:00" +%s)"
    fi
    echo "[$(date -Is)] next backup at $(date -d "@$next" -Is)"
    sleep $((next - now))
    run || echo "[$(date -Is)] backup FAILED"
done
