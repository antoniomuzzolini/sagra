#!/bin/sh
# Healthcheck of the backup service. Unhealthy when the last run failed, and
# also when no run happened at all: the newest complete backup must be
# younger than BACKUP_MAX_AGE_HOURS (default 26, a nightly run plus slack).
set -eu

[ ! -e /tmp/backup-failed ] || exit 1

minutes=$((${BACKUP_MAX_AGE_HOURS:-26} * 60))
[ -n "$(find /backups -maxdepth 1 -type d -name 'sagra-*' -mmin "-$minutes")" ]
