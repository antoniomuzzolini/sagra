#!/bin/sh
# Nightly backup of the database and of the uploaded files (roadmap S.3,
# ADR-011). Each run writes one folder, sagra-YYYYMMDD-HHMMSS, holding
# db.dump (pg_dump, custom format), storage.tar.gz and SHA256SUMS. It is built
# under a .partial- name and renamed only once everything is written and read
# back, so a folder named sagra-* is always a complete backup.
#
# Run it now:  docker compose exec backup sh /opt/backup/backup.sh
set -eu

DEST=/backups
SOURCE=/data/storage
# Created by hand on the backup disk (see DEPLOY.md): without it BACKUP_DIR
# is not that disk — an external drive that isn't mounted, a typo — and the
# backup would silently land on the server's own disk.
MARKER="$DEST/.fieste-backups"
FAILED=/tmp/backup-failed
KEEP_DAYS="${BACKUP_KEEP_DAYS:-30}"
work=""

log() { echo "backup: $*"; }

die() {
	log "error: $*"
	exit 1
}

finish() {
	status=$?
	[ -z "$work" ] || rm -rf "$work"
	if [ "$status" -ne 0 ]; then
		touch "$FAILED" 2>/dev/null || true
		log "FAILED"
	fi
}
trap finish EXIT

# Old folders are removed by the date in their name, never by mtime, and
# only after a successful run: a stretch of failures never eats the last
# good backups. Anything not named like this tool's folders is left alone.
rotate() {
	cutoff=$(date -d "@$(($(date +%s) - KEEP_DAYS * 86400))" +%Y%m%d)
	for dir in "$DEST"/sagra-* "$DEST"/.partial-sagra-*; do
		[ -d "$dir" ] || continue
		day=$(basename "$dir" | sed -n 's/^\(\.partial-\)\{0,1\}sagra-\([0-9]\{8\}\)-[0-9]\{6\}$/\2/p')
		[ -n "$day" ] || continue
		if [ "$day" -lt "$cutoff" ]; then
			rm -rf "$dir"
			log "removed $dir"
		fi
	done
}

case "$KEEP_DAYS" in
'' | *[!0-9]* | 0*) die "BACKUP_KEEP_DAYS must be a whole number of days from 1 up, got '$KEEP_DAYS'" ;;
esac

[ -f "$MARKER" ] || die "$MARKER is missing: BACKUP_DIR is not the backup disk (not mounted?). See DEPLOY.md, Backups."

# Personal data (GDPR): readable by the owner only.
umask 077

name="sagra-$(date +%Y%m%d-%H%M%S)"
work="$DEST/.partial-$name"

mkdir "$work" || die "cannot create $work"

pg_dump --format=custom --file="$work/db.dump" || die "pg_dump failed"
# Reading the whole archive back, data included, catches a truncated dump;
# --list would only read its table of contents.
pg_restore --file=/dev/null "$work/db.dump" || die "db.dump does not read back"

tar -C "$SOURCE" -czf "$work/storage.tar.gz" . || die "archiving the uploaded files failed"
tar -tzf "$work/storage.tar.gz" >/dev/null || die "storage.tar.gz does not read back"

# busybox sha256sum ignores write errors (disk full): check what was written.
(cd "$work" && sha256sum db.dump storage.tar.gz >SHA256SUMS && sha256sum -c -s SHA256SUMS) ||
	die "writing SHA256SUMS failed"

sync
mv "$work" "$DEST/$name" || die "cannot rename $work"
work=""
sync

# Let a sync client running as a host user read the backups (see DEPLOY.md).
if [ -n "${BACKUP_UID:-}" ]; then
	chown -R "$BACKUP_UID:${BACKUP_GID:-$BACKUP_UID}" "$DEST/$name" || die "chown to $BACKUP_UID failed"
fi

rm -f "$FAILED"
log "OK $DEST/$name ($(du -sh "$DEST/$name" | cut -f1))"

rotate
