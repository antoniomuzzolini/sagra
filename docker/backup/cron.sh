#!/bin/sh
# Entry point of the backup service: busybox crond in the foreground runs
# backup.sh on BACKUP_CRON, in the container's TZ (Europe/Rome), and each run
# logs to `docker compose logs backup`.
set -eu

schedule="${BACKUP_CRON:-30 3 * * *}"

mkdir -p /etc/crontabs
echo "$schedule sh /opt/backup/backup.sh >/proc/1/fd/1 2>/proc/1/fd/2" >/etc/crontabs/root

# A first backup right away when there is no recent one: a fresh install, or
# a server that was off at night. A wrong password or a missing backup disk
# then shows up at deploy time, not the next morning.
if [ -z "$(find /backups -maxdepth 1 -type d -name 'sagra-*' -mmin -1440 2>/dev/null)" ]; then
	sh /opt/backup/backup.sh || true
fi

exec crond -f -l 8
